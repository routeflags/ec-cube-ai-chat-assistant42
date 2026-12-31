#!/usr/bin/env python3
"""EC-CUBE AI チャットアシスタントの Web チャット API クライアント（S-03）。

標準ライブラリだけで実装する（bench/pyproject.toml に依存を足さない）。

API 仕様（Controller/Api/ChatApiController.php）:
- ``POST /api/ai-chat-assistant/chat``
- リクエスト: ``{"message": str, "session_id": str}``
- 成功: ``{"success": true, "reply": str, "tools_used": [str, ...]}``
- 失敗: ``{"success": false, "error": str}``（HTTP 400 / 403 / 413 / 429 / 500）
- ``session_id`` は UUID v4 のみ受け付けられる。不正形式だとサーバーが
  新しい UUID を発行する（= 履歴が別セッションになる）ため、クライアントが
  UUID v4 を生成して毎回送る。

接続先は環境変数 ``BENCH_BASE_URL``（無ければ
``http://localhost:${BENCH_PORT:-8091}``）。
"""

from __future__ import annotations

import json
import os
import urllib.error
import urllib.request
import uuid
from typing import Any

CHAT_PATH = "/api/ai-chat-assistant/chat"
DEFAULT_TIMEOUT_SECONDS = 180.0

__all__ = ["ChatApiError", "ChatClient", "default_base_url", "new_session_id"]


def default_base_url() -> str:
    """接続先の既定値。BENCH_BASE_URL → BENCH_PORT → 8091 の順で解決する。"""
    explicit = os.environ.get("BENCH_BASE_URL")
    if explicit:
        return explicit.rstrip("/")
    port = os.environ.get("BENCH_PORT", "8091")
    return f"http://localhost:{port}"


def new_session_id() -> str:
    """サーバーの normalizeSessionId が受け付ける UUID v4 を生成する。"""
    return str(uuid.uuid4())


class ChatApiError(RuntimeError):
    """チャット API の失敗を呼び出し側が扱える形にまとめた例外。

    Attributes:
        status: HTTP ステータス。接続失敗など応答が無い場合は ``None``。
        error: サーバーが返した ``error`` フィールド（無ければ例外の要約）。
        body: 応答本文の生テキスト（取得できた場合）。
        payload: 応答を JSON オブジェクトとして読めた場合の dict。
    """

    def __init__(
        self,
        message: str,
        *,
        status: int | None = None,
        error: str | None = None,
        body: str | None = None,
        payload: dict[str, Any] | None = None,
    ) -> None:
        super().__init__(message)
        self.status = status
        self.error = error
        self.body = body
        self.payload = payload


class ChatClient:
    """Web チャット API の最小クライアント。

    LLM 呼び出しを含むため 1 リクエストに数秒〜数十秒かかる。既定タイムアウトは 180 秒。
    """

    def __init__(
        self,
        base_url: str | None = None,
        timeout: float = DEFAULT_TIMEOUT_SECONDS,
    ) -> None:
        self.base_url = (base_url or default_base_url()).rstrip("/")
        self.timeout = timeout
        self.chat_url = self.base_url + CHAT_PATH

    def chat(self, message: str, session_id: str) -> dict[str, Any]:
        """1 メッセージを送り、成功時の応答 dict を返す。

        Returns:
            ``{"success": True, "reply": str, "tools_used": list[str]}``

        Raises:
            ChatApiError: 非 2xx、JSON でない応答、``success`` が真でない応答、
                および接続失敗・タイムアウト。
        """
        body = json.dumps(
            {"message": message, "session_id": session_id},
            ensure_ascii=False,
        ).encode("utf-8")
        request = urllib.request.Request(
            self.chat_url,
            data=body,
            method="POST",
            headers={
                "Content-Type": "application/json",
                "Accept": "application/json",
            },
        )

        try:
            with urllib.request.urlopen(request, timeout=self.timeout) as response:
                raw = response.read().decode("utf-8", errors="replace")
                status = response.status
        except urllib.error.HTTPError as exc:
            try:
                raw = exc.read().decode("utf-8", errors="replace")
            finally:
                exc.close()
            payload = _parse_json_object(raw)
            error = _extract_error(payload) or raw.strip()[:200] or exc.reason
            raise ChatApiError(
                f"chat API returned HTTP {exc.code}: {error}",
                status=exc.code,
                error=str(error),
                body=raw,
                payload=payload,
            ) from exc
        except OSError as exc:
            raise ChatApiError(f"chat API request failed: {exc}") from exc

        payload = _parse_json_object(raw)
        if payload is None:
            raise ChatApiError(
                f"chat API returned non-JSON body (HTTP {status})",
                status=status,
                body=raw,
            )
        if payload.get("success") is not True:
            error = _extract_error(payload) or "success is not true"
            raise ChatApiError(
                f"chat API returned failure (HTTP {status}): {error}",
                status=status,
                error=str(error),
                body=raw,
                payload=payload,
            )
        return payload


def _parse_json_object(raw: str) -> dict[str, Any] | None:
    try:
        parsed = json.loads(raw)
    except (ValueError, TypeError):
        return None
    return parsed if isinstance(parsed, dict) else None


def _extract_error(payload: dict[str, Any] | None) -> str | None:
    if not payload:
        return None
    value = payload.get("error")
    if isinstance(value, str) and value:
        return value
    return None
