#!/usr/bin/env python3
"""MCP クライアント（OAuth PKCE ログイン + JSON-RPC over HTTP）。

標準ライブラリだけで書く（bench の依存は pytest のみ）。
呼び出し側（tau2 のツール層）からは辞書 in / 辞書 out で使う:

    client = McpClient()                 # 接続先は BENCH_BASE_URL / BENCH_PORT
    if not client.authenticate():        # 会員ログイン → 同意 → 認可コード → トークン
        raise SystemExit(client.last_error)
    client.handshake()                   # initialize → notifications/initialized
    tools = client.list_tools()          # 11 件
    found = client.call_tool("search_products", {"keyword": "BENCH-IN-STOCK"})

移植元は e2e/mcp-orders.spec.ts（会員ログイン → 同意画面の PKCE → /token →
Bearer で /mcp）。会員・OAuth クライアントの固定値は
bench/eccube/fixtures/fixtures.json を正とする。

エラーは例外にしない（呼び出し側が読める値で返す）:

  - ツールのエラー: `/mcp` は `result.isError = true` で返し、中身は
    `content[0].text` の JSON なので、`{"error": "Order not found."}` が
    そのまま返る（例: `prepare_order` の引数不足、他人の注文番号）。
  - 認証（401）・scope 不足（403）・レート制限（429）・JSON-RPC エラー・
    接続不能: `{"error": "<message>", "status": <HTTP status>, "code": <JSON-RPC code>}`
    を返す（接続できないときの `status` は 0）。
  - `list_tools()` は失敗すると `[]`、`authenticate()` は `""` を返し、
    理由を `last_error` に残す（値で返せない失敗があるため）。
"""

from __future__ import annotations

import base64
import hashlib
import html
import http.cookiejar
import json
import os
import re
import secrets
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any, Mapping

FIXTURES_FILE = Path(__file__).resolve().parent / "fixtures" / "fixtures.json"

# 要求する scope。商品参照と注文（参照・確定）を 1 本のトークンで通す。
# 正本は Service/McpToolScopeMap.php。
SCOPES = ("catalog.read", "orders.read", "orders.write")

# 要求する MCP プロトコル版（Service/McpHttpService.php の SUPPORTED_PROTOCOL_VERSIONS）。
PROTOCOL_VERSION = "2025-06-18"

DEFAULT_PORT = "8091"

_LOGIN_EMAIL_RE = re.compile(r"(\[login_email\]|^login_email)$")
_LOGIN_PASS_RE = re.compile(r"(\[login_pass\]|^login_pass)$")
_LOGIN_CSRF_RE = re.compile(r"(_csrf_token|\[_token\])$")

_INPUT_TAG_RE = re.compile(r"<input\b[^>]*>", re.IGNORECASE)
_NAME_RE = re.compile(r'(?<![\w-])name="([^"]*)"')
_VALUE_RE = re.compile(r'(?<![\w-])value="([^"]*)"')
_TYPE_RE = re.compile(r'(?<![\w-])type="([^"]*)"')


class _FlowError(RuntimeError):
    """OAuth 手順のどこで止まったかを表す内部例外（公開 API では値に変換する）。"""

    def __init__(self, message: str, *, step: str, status: int = 0) -> None:
        super().__init__(message)
        self.step = step
        self.status = status


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    """302/303 を追わずに Location を読む（認可コードは Location に載る）。"""

    def redirect_request(self, req, fp, code, msg, headers, newurl):  # noqa: ANN001
        return None


def default_base_url() -> str:
    """接続先。`BENCH_BASE_URL` があればそれを、無ければ `BENCH_PORT`（既定 8091）から作る。"""
    explicit = os.environ.get("BENCH_BASE_URL", "").strip()
    if explicit:
        return explicit.rstrip("/")

    port = os.environ.get("BENCH_PORT", "").strip() or DEFAULT_PORT
    return f"http://localhost:{port}"


def load_fixture() -> dict[str, Any]:
    """フィクスチャ宣言（会員・OAuth クライアント）を読む。"""
    return json.loads(FIXTURES_FILE.read_text(encoding="utf-8"))


def _base64url(raw: bytes) -> str:
    return base64.urlsafe_b64encode(raw).decode("ascii").rstrip("=")


def _pkce_pair() -> tuple[str, str]:
    """(verifier, challenge) — S256。e2e の pkcePair() と同じ作り。"""
    verifier = _base64url(secrets.token_bytes(32))
    challenge = _base64url(hashlib.sha256(verifier.encode("ascii")).digest())
    return verifier, challenge


def _find_input(markup: str, name_pattern: re.Pattern[str]) -> tuple[str, str] | None:
    """HTML の <input> から、名前がパターンに合う最初の 1 つを (name, value) で返す。"""
    for tag in _INPUT_TAG_RE.findall(markup):
        name = _NAME_RE.search(tag)
        if name is None or not name_pattern.search(name.group(1)):
            continue
        value = _VALUE_RE.search(tag)
        return name.group(1), html.unescape(value.group(1)) if value else ""
    return None


def _hidden_inputs(markup: str) -> dict[str, str]:
    """`<input type="hidden">` を name -> value で集める（HTML 実体参照は戻す）。"""
    hidden: dict[str, str] = {}
    for tag in _INPUT_TAG_RE.findall(markup):
        name = _NAME_RE.search(tag)
        kind = _TYPE_RE.search(tag)
        if name is None or kind is None or kind.group(1).lower() != "hidden":
            continue
        value = _VALUE_RE.search(tag)
        hidden[name.group(1)] = html.unescape(value.group(1)) if value else ""
    return hidden


class McpClient:
    """EC-CUBE プラグインの `/mcp`（Streamable HTTP / JSON-RPC）クライアント。

    1 インスタンス = 1 会員のセッション。`token` を渡せば OAuth を飛ばして
    そのトークンで `/mcp` を呼べる（未認証の確認にも使う）。
    """

    def __init__(
        self,
        base_url: str | None = None,
        *,
        token: str | None = None,
        client_id: str | None = None,
        redirect_uri: str | None = None,
        email: str | None = None,
        password: str | None = None,
        timeout: float = 30.0,
    ) -> None:
        fixture = load_fixture()
        self.base_url = (base_url or default_base_url()).rstrip("/")
        self.token = token
        self.client_id = client_id or fixture["oauth_client"]["client_id"]
        self.redirect_uri = redirect_uri or fixture["oauth_client"]["redirect_uri"]
        self.email = email or fixture["customer"]["email"]
        self.password = password or fixture["customer"]["password"]
        self.timeout = timeout
        # 直近の失敗（値で返せなかった理由）。成功した操作で None に戻る。
        self.last_error: dict[str, Any] | None = None
        self._request_id = 0

    # ------------------------------------------------------------------
    #  OAuth（会員ログイン → 同意 → 認可コード → アクセストークン）
    # ------------------------------------------------------------------

    @property
    def mcp_url(self) -> str:
        """`/mcp` の絶対 URL（OAuth の `resource` にも同じ値を使う）。"""
        return f"{self.base_url}/mcp"

    def authenticate(self) -> str:
        """PKCE でアクセストークンを取る。成功ならトークン、失敗なら `""`（理由は `last_error`）。"""
        self.last_error = None
        try:
            token = self._oauth_flow()
        except _FlowError as exc:
            self.last_error = {"error": str(exc), "step": exc.step, "status": exc.status}
            return ""

        self.token = token
        return token

    def _oauth_flow(self) -> str:
        """会員ログイン → 同意画面 → 認可コード → /token。"""
        opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),
            _NoRedirect,
        )

        # 1. 会員ログイン。CSRF トークンはフォームの input から拾う。
        status, _, markup = self._open(opener, "GET", "/mypage/login")
        if status != 200:
            raise _FlowError(f"login page returned HTTP {status}", step="login_form", status=status)

        email_input = _find_input(markup, _LOGIN_EMAIL_RE)
        pass_input = _find_input(markup, _LOGIN_PASS_RE)
        csrf_input = _find_input(markup, _LOGIN_CSRF_RE)
        if email_input is None or pass_input is None or csrf_input is None:
            raise _FlowError(
                "login form is missing email/password/CSRF inputs",
                step="login_form",
                status=status,
            )

        status, _, _ = self._open(
            opener,
            "POST",
            "/mypage/login",
            form={
                email_input[0]: self.email,
                pass_input[0]: self.password,
                csrf_input[0]: csrf_input[1],
            },
        )
        if status not in (302, 303):
            raise _FlowError(f"login POST returned HTTP {status}", step="login", status=status)

        # 2. 同意画面を開く（PKCE S256）。
        verifier, challenge = _pkce_pair()
        state = _base64url(secrets.token_bytes(16))
        query = urllib.parse.urlencode(
            {
                "response_type": "code",
                "client_id": self.client_id,
                "redirect_uri": self.redirect_uri,
                "code_challenge": challenge,
                "code_challenge_method": "S256",
                "scope": " ".join(SCOPES),
                "resource": self.mcp_url,
                "state": state,
            }
        )
        status, _, markup = self._open(opener, "GET", f"/ai-chat-assistant/oauth/authorize?{query}")
        if status != 200:
            raise _FlowError(f"consent page returned HTTP {status}", step="consent_form", status=status)

        hidden = _hidden_inputs(markup)
        csrf = hidden.pop("_token", None)
        if csrf is None:
            raise _FlowError("consent page has no _token input", step="consent_form", status=status)
        if hidden.get("client_id") != self.client_id:
            raise _FlowError(
                f"consent page carries client_id={hidden.get('client_id')!r}, expected {self.client_id!r}",
                step="consent_form",
                status=status,
            )

        # 3. 同意（許可）。認可コードは Location に載る。redirect_uri は外部なので追わない。
        status, headers, _ = self._open(
            opener,
            "POST",
            "/ai-chat-assistant/oauth/authorize",
            form={**hidden, "_token": csrf, "decision": "approve"},
        )
        if status not in (302, 303):
            raise _FlowError(f"consent POST returned HTTP {status}", step="consent", status=status)

        location = headers.get("Location") or ""
        params = urllib.parse.parse_qs(urllib.parse.urlparse(location).query)
        if "error" in params:
            description = (params.get("error_description") or [""])[0]
            raise _FlowError(
                f"authorize failed: {params['error'][0]}" + (f" ({description})" if description else ""),
                step="consent",
                status=status,
            )
        code = (params.get("code") or [""])[0]
        if not code:
            raise _FlowError(f"authorize redirect has no code: {location!r}", step="consent", status=status)
        if (params.get("state") or [""])[0] != state:
            raise _FlowError("authorize redirect state mismatch", step="consent", status=status)

        # 4. 認可コードをトークンに交換する（PKCE の verifier を付ける）。
        status, _, text = self._open(
            opener,
            "POST",
            "/ai-chat-assistant/oauth/token",
            form={
                "grant_type": "authorization_code",
                "code": code,
                "code_verifier": verifier,
                "client_id": self.client_id,
                "redirect_uri": self.redirect_uri,
                "resource": self.mcp_url,
            },
        )
        if status != 200:
            raise _FlowError(
                f"token endpoint returned HTTP {status}: {text[:200]}",
                step="token",
                status=status,
            )
        try:
            payload = json.loads(text)
        except ValueError:
            raise _FlowError(
                f"token endpoint returned non-JSON: {text[:200]}", step="token", status=status
            ) from None

        token = payload.get("access_token") if isinstance(payload, dict) else None
        if not isinstance(token, str) or not token:
            raise _FlowError(
                f"token endpoint returned no access_token: {str(payload)[:200]}",
                step="token",
                status=status,
            )
        return token

    def _open(
        self,
        opener: urllib.request.OpenerDirector,
        method: str,
        path: str,
        *,
        form: Mapping[str, str] | None = None,
    ) -> tuple[int, Any, str]:
        """(HTTP status, ヘッダ, 本文) を返す。4xx/5xx も例外にしない。"""
        url = f"{self.base_url}/{path.lstrip('/')}"
        data = None
        headers = {"Accept": "text/html,application/json;q=0.9"}
        if form is not None:
            data = urllib.parse.urlencode(dict(form)).encode("utf-8")
            headers["Content-Type"] = "application/x-www-form-urlencoded"

        request = urllib.request.Request(url, data=data, headers=headers, method=method)
        try:
            with opener.open(request, timeout=self.timeout) as response:
                return response.status, response.headers, response.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as exc:
            return exc.code, exc.headers, exc.read().decode("utf-8", "replace")
        except OSError as exc:
            raise _FlowError(f"cannot reach {url}: {exc}", step="connect", status=0) from exc

    # ------------------------------------------------------------------
    #  JSON-RPC（POST /mcp）
    # ------------------------------------------------------------------

    def handshake(self) -> dict[str, Any]:
        """`initialize` → `notifications/initialized`。戻り値は `initialize` の応答。"""
        result = self.initialize()
        if "error" not in result:
            self.notify_initialized()
        return result

    def initialize(self) -> dict[str, Any]:
        """`initialize` を送る（`{"result": {protocolVersion, serverInfo, ...}}`）。"""
        return self.request(
            "initialize",
            {
                "protocolVersion": PROTOCOL_VERSION,
                "capabilities": {},
                "clientInfo": {"name": "eccube-bench", "version": "0.1.0"},
            },
        )

    def notify_initialized(self) -> dict[str, Any]:
        """`notifications/initialized`（通知。サーバーは 204 で応答する）。"""
        return self.request("notifications/initialized", None, notification=True)

    def list_tools(self) -> list[dict[str, Any]]:
        """`tools/list` のツール定義。失敗したら `[]`（理由は `last_error`）。"""
        self.last_error = None
        out = self.request("tools/list")
        if "error" in out:
            self.last_error = out
            return []

        result = out.get("result")
        tools = result.get("tools") if isinstance(result, dict) else None
        if not isinstance(tools, list):
            self.last_error = {"error": "tools/list returned no tools array", "status": out.get("status", 0)}
            return []
        return [tool for tool in tools if isinstance(tool, dict)]

    def call_tool(self, name: str, arguments: Mapping[str, Any] | None = None) -> Any:
        """`tools/call` を呼び、ツールの JSON（配列 or 辞書）をそのまま返す。

        ツールがエラーを返した場合（`result.isError = true`）は `{"error": "..."}` の
        辞書がそのまま返る。認証・scope・レート制限・JSON-RPC のエラーは
        `{"error": "...", "status": <HTTP status>, "code": <code>}` になる。
        """
        out = self.request("tools/call", {"name": name, "arguments": dict(arguments or {})})
        if "error" in out:
            return out

        result = out.get("result")
        content = result.get("content") if isinstance(result, dict) else None
        text = None
        if isinstance(content, list) and content and isinstance(content[0], dict):
            text = content[0].get("text")
        if not isinstance(text, str):
            return {
                "error": f"tools/call returned no content[0].text for {name}",
                "status": out.get("status", 0),
            }
        try:
            return json.loads(text)
        except ValueError:
            return {
                "error": f"tools/call returned non-JSON text for {name}: {text[:200]}",
                "status": out.get("status", 0),
            }

    def request(
        self,
        method: str,
        params: Mapping[str, Any] | None = None,
        *,
        notification: bool = False,
    ) -> dict[str, Any]:
        """JSON-RPC を 1 回送る。`{"result": ...}` か `{"error": ..., "status": ...}` を返す。"""
        payload: dict[str, Any] = {"jsonrpc": "2.0", "method": method}
        if not notification:
            self._request_id += 1
            payload["id"] = self._request_id
        if params is not None:
            payload["params"] = dict(params)

        status, body = self._post_mcp(payload)
        if status == 0:
            return {"error": str(body), "status": 0}

        if isinstance(body, dict) and "error" in body:
            error = body["error"]
            message = error.get("message") if isinstance(error, dict) else str(error)
            code = error.get("code") if isinstance(error, dict) else None
            out: dict[str, Any] = {
                "error": message or f"JSON-RPC error (HTTP {status})",
                "status": status,
            }
            if code is not None:
                out["code"] = code
            return out

        if notification or status == 204:
            return {"result": None, "status": status}
        if not isinstance(body, dict) or "result" not in body:
            return {
                "error": f"unexpected response (HTTP {status}): {str(body)[:200]}",
                "status": status,
            }
        return {"result": body["result"], "status": status}

    def _post_mcp(self, payload: Mapping[str, Any]) -> tuple[int, Any]:
        """POST /mcp。戻り値は (HTTP status, JSON 値 or 文言)。例外は投げない。"""
        headers = {
            "Content-Type": "application/json",
            "Accept": "application/json, text/event-stream",
        }
        if self.token:
            headers["Authorization"] = f"Bearer {self.token}"

        request = urllib.request.Request(
            self.mcp_url,
            data=json.dumps(payload).encode("utf-8"),
            headers=headers,
            method="POST",
        )
        try:
            with urllib.request.urlopen(request, timeout=self.timeout) as response:
                status = response.status
                raw = response.read()
        except urllib.error.HTTPError as exc:
            status = exc.code
            raw = exc.read()
        except OSError as exc:
            return 0, f"cannot reach {self.mcp_url}: {exc}"

        if not raw.strip():
            return status, None
        try:
            return status, json.loads(raw.decode("utf-8", "replace"))
        except ValueError:
            return status, raw.decode("utf-8", "replace")[:200]


def main() -> int:
    """`tools/list` の件数と名前を表示する（単体実行用）。"""
    client = McpClient()
    if not client.authenticate():
        print(json.dumps({"base_url": client.base_url, "error": client.last_error}, ensure_ascii=False, indent=2))
        return 1

    client.handshake()
    tools = client.list_tools()
    print(
        json.dumps(
            {
                "base_url": client.base_url,
                "tool_count": len(tools),
                "tools": [tool.get("name") for tool in tools],
                "error": client.last_error,
            },
            ensure_ascii=False,
            indent=2,
        )
    )
    return 0 if tools else 1


if __name__ == "__main__":
    raise SystemExit(main())
