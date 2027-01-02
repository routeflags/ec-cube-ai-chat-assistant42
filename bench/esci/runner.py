"""ESCI ベンチマークのランナー（S1 の基盤 + S2 のスモーク + S3 以降の実行）。

面（surface）を明示的に分ける。混ぜない。

- Track A（ESCI 準拠の候補ランキング）: `random` / `bm25-title` / `bm25-full` /
  `llm-candidates`
- Track B（EC-CUBE エンドツーエンド検索）: `ec-cube-standard` / `mcp+llm` / `chat+llm`

出力（既定 `bench/.esci-data/runs/<run-id>/`、gitignore）:
- `manifest.json`: データ版・ハッシュ・query_ids・候補集合・重み・実行設定
- `records.jsonl`: 1 行 = 1 query_id × surface × model × trial
- `summary.csv` / `summary.md`: 面 × モデル × 条件の集計
- `raw/`: 生ログ（ローカルのみ）

CLI:
```bash
uv run --project bench python -m esci.runner run --surface bm25-title --split train --queries 5
uv run --project bench python -m esci.runner report --run-dir <dir>
```
"""

from __future__ import annotations

import argparse
import itertools
import json
import math
import os
import re
import sys
import threading
import time
from concurrent.futures import FIRST_COMPLETED, Future, ThreadPoolExecutor, wait
from dataclasses import asdict, dataclass, field
from datetime import datetime
from pathlib import Path
from typing import Any, Callable, Iterable, Mapping, Sequence

from . import baselines, dataset, scoring
from . import download as esci_download
from . import fixtures as esci_fixtures

SURFACE_META: dict[str, dict[str, str]] = {
    "random": {"track": "A", "kind": "baseline"},
    "bm25-title": {"track": "A", "kind": "baseline"},
    "bm25-full": {"track": "A", "kind": "baseline"},
    "llm-candidates": {"track": "A", "kind": "llm"},
    "ec-cube-standard": {"track": "B", "kind": "ec-cube"},
    "mcp+llm": {"track": "B", "kind": "llm-tools"},
    "chat+llm": {"track": "B", "kind": "chat"},
}

MODEL_PRICES_PER_MILLION: dict[str, tuple[float, float]] = {
    # (input, output) USD / 1M tokens
    "openai/gpt-6-luna": (0.10, 0.50),
    "openai/gpt-4o": (2.5, 10.0),
    "anthropic/claude-sonnet-5": (3.0, 15.0),
    "gemini/gemini-3.6-flash": (0.3, 2.5),
}

DEFAULT_MAX_TOKENS = 1200
DEFAULT_MAX_TOOL_CALLS = 8
DEFAULT_TEMPERATURE = 0.0
DEFAULT_REASONING_EFFORT = "none"
# MCP ツール結果の LLM への渡し方。0 は無制限（T7 で S4 の 4,000 文字切り詰めを既定から外した）。
DEFAULT_MAX_TOOL_RESULT_CHARS = 0
# S3 / S4 は 4,000 文字で切り詰めて実行した（再現用の値）。
S4_LEGACY_MAX_TOOL_RESULT_CHARS = 4000
# S4 / S3-lite が前提とするフルカタログ（test 3,123 クエリの候補和集合）。
S4_FULL_CATALOG_COUNT = 79957

# `mcp+llm` で LLM に渡す MCP ツール（catalog 参照系のみ）。実行ループでも
# この許可リスト以外は呼ばない（製品 MCP には注文確定系のツールもある）。
MCP_ALLOWED_TOOLS: frozenset[str] = frozenset(
    {
        "search_products",
        "get_product_detail",
        "get_stock",
        "get_categories",
        "get_category_products",
        "get_tags",
        "search_by_tag",
    }
)


def is_gpt6_model(model: str) -> bool:
    return model.startswith("openai/gpt-6")


def surface_calls_llm(surface: str) -> bool:
    """面が LLM を呼ぶか（非 LLM 面にモデル設定・予算の検証をかけない）。"""
    return SURFACE_META.get(surface, {}).get("kind") in ("llm", "llm-tools", "chat")


def estimate_cost(model: str, input_tokens: int, output_tokens: int) -> float:
    price = MODEL_PRICES_PER_MILLION.get(model)
    if price is None:
        return 0.0
    input_price, output_price = price
    return (input_tokens * input_price + output_tokens * output_price) / 1_000_000.0


# ---------------------------------------------------------------------------
#  LLM クライアント（スタブに差し替えられる）
# ---------------------------------------------------------------------------


@dataclass
class LlmResponse:
    text: str = ""
    input_tokens: int = 0
    output_tokens: int = 0
    cost_usd: float = 0.0
    tool_calls: list[dict[str, Any]] = field(default_factory=list)
    failure_reason: str | None = None
    raw: dict[str, Any] | None = None


class LlmClient:
    """単発のチャット補完。`tools` を渡すとツールコールを含む応答が返る。"""

    def complete(
        self,
        messages: list[dict[str, Any]],
        *,
        model: str,
        temperature: float = DEFAULT_TEMPERATURE,
        max_tokens: int = DEFAULT_MAX_TOKENS,
        seed: int | None = None,
        tools: list[dict[str, Any]] | None = None,
        timeout: float = 120.0,
        reasoning_effort: str | None = None,
    ) -> LlmResponse:
        raise NotImplementedError


class LitellmClient(LlmClient):
    """litellm 経由の実 LLM 呼び出し（API キーは環境変数）。

    gpt-6 系の実 API 制約（2026-12-31 実測）:
    - `max_tokens` は 400 → `max_completion_tokens` を使う
    - tools 併用時は `reasoning_effort: "none"` が必須（未指定は 400）
    - `temperature: 0.0` は 400（既定の 1 のみ対応）→ 送らない
    - `seed` は受け付ける
    litellm は未知モデル `gpt-6-luna` に `reasoning_effort` の top-level 引数を
    通さないので `extra_body` で送る。
    """

    def complete(
        self,
        messages: list[dict[str, Any]],
        *,
        model: str,
        temperature: float = DEFAULT_TEMPERATURE,
        max_tokens: int = DEFAULT_MAX_TOKENS,
        seed: int | None = None,
        tools: list[dict[str, Any]] | None = None,
        timeout: float = 120.0,
        reasoning_effort: str | None = None,
    ) -> LlmResponse:
        try:
            import litellm
        except Exception as exc:  # pragma: no cover - 依存なし
            return LlmResponse(failure_reason=f"llm_import_error: {exc}")

        # プロバイダ側が `seed` や `temperature` を拒否するモデルがある
        # （実測: anthropic/gemini は seed を拒否、claude-sonnet-5 は temperature も拒否）。
        litellm.drop_params = True

        kwargs: dict[str, Any] = {
            "model": model,
            "messages": messages,
            "timeout": timeout,
        }
        if is_gpt6_model(model):
            kwargs["max_completion_tokens"] = max_tokens
            if reasoning_effort:
                kwargs["extra_body"] = {"reasoning_effort": reasoning_effort}
            if seed is not None:
                kwargs["seed"] = seed
        else:
            kwargs["max_tokens"] = max_tokens
            kwargs["temperature"] = temperature
            if seed is not None and model.startswith("openai/"):
                kwargs["seed"] = seed
            # `reasoning_effort` は gpt-6 系だけが受け付ける（既定モデル
            # openai/gpt-4o などに送ると 400 になりうる）。非 gpt-6 では送らない。
        if tools:
            kwargs["tools"] = tools
        try:
            response = litellm.completion(**kwargs)
        except Exception as exc:
            # `temperature` を拒否するモデル（実測: anthropic/claude-sonnet-5）は
            # 外して 1 回だけ再試行する（tau-bench の計測と同じ扱い）。
            if "temperature" in str(exc) and "temperature" in kwargs:
                kwargs.pop("temperature", None)
                try:
                    response = litellm.completion(**kwargs)
                except Exception as retry_exc:
                    return LlmResponse(
                        failure_reason=f"api_error: {type(retry_exc).__name__}: {retry_exc}"
                    )
            else:
                return LlmResponse(failure_reason=f"api_error: {type(exc).__name__}: {exc}")

        try:
            choice = response.choices[0]
            message = choice.message
            text = message.content or ""
            usage = getattr(response, "usage", None)
            input_tokens = int(getattr(usage, "prompt_tokens", 0) or 0)
            output_tokens = int(getattr(usage, "completion_tokens", 0) or 0)
            calls: list[dict[str, Any]] = []
            for call in getattr(message, "tool_calls", None) or []:
                function = getattr(call, "function", None)
                raw_args = getattr(function, "arguments", "{}") or "{}"
                try:
                    arguments = json.loads(raw_args) if isinstance(raw_args, str) else dict(raw_args)
                except ValueError:
                    arguments = {}
                calls.append(
                    {
                        "id": getattr(call, "id", "") or "",
                        "name": getattr(function, "name", "") or "",
                        "arguments": arguments,
                    }
                )
        except Exception as exc:  # pragma: no cover - 応答形式の崩れ
            return LlmResponse(failure_reason=f"response_parse_error: {exc}")

        cost = estimate_cost(model, input_tokens, output_tokens)
        return LlmResponse(
            text=text,
            input_tokens=input_tokens,
            output_tokens=output_tokens,
            cost_usd=cost,
            tool_calls=calls,
            raw={"content": text, "tool_calls": calls},
        )


# ---------------------------------------------------------------------------
#  プロンプトとパース
# ---------------------------------------------------------------------------

_SYSTEM_CANDIDATES = (
    "あなたは EC サイトの商品検索ランキングを担当します。"
    "ユーザーの検索クエリに対して、提示された候補商品を関連性の高い順に並べ替えてください。"
    "必ず提示されたすべての商品コードを 1 行に 1 つずつ、コードだけを関連性の高い順に出力してください。"
    "説明文は不要です。"
)

_SYSTEM_TOOLS = (
    "あなたは EC サイトの商品検索アシスタントです。"
    "ツールを使ってカタログを調べ、クエリに関連する商品を関連性の高い順に選んでください。"
    "最終回答には、選んだ商品の URL（.../products/detail/123 の形）または商品コードを、"
    "関連性の高い順に 1 行に 1 つずつ列挙してください。"
)


def build_candidates_prompt(
    query: str,
    query_id: str,
    candidates: Sequence[dataset.Candidate],
    order: Sequence[str],
    *,
    condition: str = "title-only",
    locale: str = dataset.LOCALE,
) -> list[dict[str, str]]:
    """候補一覧のプロンプト。正解ラベル・query_id・評価用語は含めない。"""
    by_id = {candidate.product_id: candidate for candidate in candidates}
    lines: list[str] = []
    for index, product_id in enumerate(order, start=1):
        candidate = by_id[product_id]
        code = dataset.product_code(product_id, locale)
        text = dataset.callable_for_candidate(candidate, condition=condition)
        lines.append(f"{index}. {code} | {text}")
    user = (
        f"検索クエリ: {query}\n\n"
        f"候補商品（{len(order)} 件。この並びは無関係な順です）:\n"
        + "\n".join(lines)
        + "\n\n関連性の高い順に、すべての商品コードを列挙してください。"
    )
    return [{"role": "system", "content": _SYSTEM_CANDIDATES}, {"role": "user", "content": user}]


def build_tools_prompt(query: str) -> list[dict[str, str]]:
    return [
        {"role": "system", "content": _SYSTEM_TOOLS},
        {"role": "user", "content": f"検索クエリ: {query}"},
    ]


def build_chat_prompt(query: str, locale: str = dataset.LOCALE) -> str:
    return (
        f"検索クエリ: {query}\n"
        "このクエリに関連する商品を、関連性の高い順に商品名または商品 URL で列挙してください。"
    )


# 商品コードの接尾辞は最大 63 文字に制限する（ESCI の product_id は ASIN 等で 10〜20 文字）。
# 制限しないと、モデルが "ESCI-JP-ESCI-JP-..." のような壊れた出力をしたとき
# 2460 文字のコードとして抽出され、records 生成で落ちる（S4 実測）。
_CODE_SUFFIX = r"([A-Za-z0-9][A-Za-z0-9._\-]{0,62})"


def _code_pattern(locale: str = dataset.LOCALE) -> re.Pattern[str]:
    return re.compile(re.escape(dataset.code_prefix(locale)) + _CODE_SUFFIX)


def parse_ranked_codes(
    text: str,
    *,
    locale: str = dataset.LOCALE,
) -> list[str]:
    """応答テキストから商品コードを出現順に抽出する（重複は最初だけ）。"""
    prefix = dataset.code_prefix(locale)
    pattern = _code_pattern(locale)
    seen: set[str] = set()
    codes: list[str] = []
    for match in pattern.finditer(text or ""):
        code = prefix + match.group(1).rstrip(".-")
        if code in seen:
            continue
        seen.add(code)
        codes.append(code)
    return codes


def extract_known_ids(text: str, known_ids: Iterable[str] | None) -> list[str]:
    """候補の product_id がコード prefix なしで書かれた場合を拾う。

    実測: anthropic/claude-sonnet-5 は `ESCI-JP-` を付けずに ASIN だけを並べた。
    既知の候補 ID に完全一致するトークンだけを位置順に拾う（誤検出を避ける）。
    """
    if not known_ids or not text:
        return []
    hits: list[tuple[int, str]] = []
    known_collection = known_ids if isinstance(known_ids, (set, frozenset)) else set(known_ids)
    for product_id in (str(pid) for pid in known_collection):
        if not product_id:
            continue
        pattern = re.compile(r"(?<![A-Za-z0-9_])" + re.escape(product_id) + r"(?![A-Za-z0-9_])")
        match = pattern.search(text)
        if match:
            hits.append((match.start(), product_id))
    hits.sort(key=lambda item: (item[0], item[1]))
    seen: set[str] = set()
    ordered: list[str] = []
    for _, product_id in hits:
        if product_id in seen:
            continue
        seen.add(product_id)
        ordered.append(product_id)
    return ordered


def extract_name_matches(
    text: str, names: Mapping[str, str] | Sequence[tuple[str, str]]
) -> list[str]:
    """商品名の部分一致から product_id を出現順に抽出する（チャット面の補助）。

    `names` は {商品名: product_id} か、事前に小文字化した (lower_name, product_id) の列。
    カタログが 8 万件ある S4 では毎回 lower() すると CPU を食うので事前計算を使う。
    """
    if not text or not names:
        return []
    normalized = text.lower()
    hits: list[tuple[int, str]] = []
    items = names.items() if isinstance(names, Mapping) else names
    for name, product_id in items:
        if not name:
            continue
        position = normalized.find(name if isinstance(names, Mapping) is False else name.lower())
        if position >= 0:
            hits.append((position, product_id))
    hits.sort(key=lambda item: (item[0], item[1]))
    seen: set[str] = set()
    ordered: list[str] = []
    for _, product_id in hits:
        if product_id in seen:
            continue
        seen.add(product_id)
        ordered.append(product_id)
    return ordered


_PRODUCT_URL_RE = re.compile(r"/products/detail/(\d+)")


def resolve_reference(
    suffix: str,
    *,
    known_ids: set[str] | None = None,
    ec_id_map: Mapping[int, str] | None = None,
) -> str:
    """商品コードの接尾辞（または URL の数値）を ESCI product_id にする。

    1. ESCI の product_id として既知ならそれを優先
    2. 数値で、EC-CUBE の商品 ID に対応するならその product_id
    3. それ以外はそのまま（架空 ID として採点される）
    """
    if known_ids and suffix in known_ids:
        return suffix
    if ec_id_map and suffix.isdigit():
        mapped = ec_id_map.get(int(suffix))
        if mapped is not None:
            return mapped
    return suffix


def extract_ranked_ids(
    text: str,
    *,
    locale: str = dataset.LOCALE,
    allow_names: bool = False,
    names: Mapping[str, str] | None = None,
    ec_id_map: Mapping[int, str] | None = None,
    known_ids: Iterable[str] | None = None,
) -> tuple[list[str], str]:
    """応答から product_id 列を取り出す。戻り値は (ids, strategy)。

    - `ESCI-JP-<...>` の商品コード（Track A では必須、Track B では EC-CUBE の
      数値商品 ID が `ESCI-JP-<数値>` の形で出ることがあるので `ec_id_map` で戻す）
    - Track B の `/products/detail/<数値>` URL（`ec_id_map` が要る）
    - 商品名の部分一致（`allow_names`）
    """
    known = (
        known_ids
        if isinstance(known_ids, (set, frozenset))
        else (set(known_ids) if known_ids is not None else None)
    )
    if ec_id_map is not None:
        events: list[tuple[int, str]] = []
        for match in _code_pattern(locale).finditer(text or ""):
            suffix = match.group(1).rstrip(".-")
            product_id = resolve_reference(suffix, known_ids=known, ec_id_map=ec_id_map)
            if product_id:
                events.append((match.start(), product_id))
        for match in _PRODUCT_URL_RE.finditer(text or ""):
            product_id = resolve_reference(match.group(1), known_ids=known, ec_id_map=ec_id_map)
            if product_id:
                events.append((match.start(), product_id))
        if events:
            events.sort(key=lambda item: item[0])
            ids: list[str] = []
            seen: set[str] = set()
            for _, product_id in events:
                if product_id in seen:
                    continue
                seen.add(product_id)
                ids.append(product_id)
            return ids, "codes"
    codes = parse_ranked_codes(text, locale=locale)
    if codes:
        ids = []
        for code in codes:
            try:
                suffix = dataset.product_id_from_code(code, locale)
            except ValueError:
                continue
            ids.append(resolve_reference(suffix, known_ids=known, ec_id_map=ec_id_map))
        return ids, "codes"
    bare = extract_known_ids(text, known)
    if bare:
        return bare, "ids"
    if allow_names and names:
        by_name = extract_name_matches(text, names)
        if by_name:
            return by_name, "names"
    return [], "none"


# ---------------------------------------------------------------------------
#  設定と記録
# ---------------------------------------------------------------------------


@dataclass
class RunConfig:
    surface: str
    split: str = "test"
    model: str = "openai/gpt-4o"
    condition: str = "title-only"
    trials: int = 1
    seed: int = dataset.DEFAULT_SEED
    queries: int | None = None
    query_ids: list[str] = field(default_factory=list)
    temperature: float = DEFAULT_TEMPERATURE
    max_tokens: int = DEFAULT_MAX_TOKENS
    max_tool_calls: int = DEFAULT_MAX_TOOL_CALLS
    max_tool_result_chars: int = DEFAULT_MAX_TOOL_RESULT_CHARS
    reasoning_effort: str | None = DEFAULT_REASONING_EFFORT
    concurrency: int = 1
    budget_usd: float | None = None
    mcp_rate_per_minute: int | None = 540
    top_k: int = 10
    locale: str = dataset.LOCALE
    data_dir: str | None = None
    run_dir: str | None = None
    seed_fixtures: bool = True
    allow_names: bool = True
    append: bool = False

    def to_dict(self) -> dict[str, Any]:
        return asdict(self)


@dataclass
class RunContext:
    """面ごとの依存（テストで差し替える）。"""

    llm: LlmClient | None = None
    chat_client: Any = None
    mcp_client: Any = None
    mcp_tools: list[dict[str, Any]] | None = None
    mcp_factory: Callable[[], Any] | None = None
    env: esci_fixtures.EsciEccubeEnv | None = None
    ec_id_map: dict[int, str] | None = None
    fixture_meta: dict[str, Any] | None = None
    catalog_names: dict[str, str] | None = None
    catalog_name_pairs: list[tuple[str, str]] | None = None
    catalog_product_ids: frozenset[str] | None = None
    chat_provider_model: tuple[str, str] | None = None
    mcp_limiter: "_Limiter | None" = None


class _Budget:
    """スレッド安全な費用の累計と上限判定。"""

    def __init__(self, limit_usd: float | None) -> None:
        self.limit_usd = limit_usd
        self.spent = 0.0
        self._lock = threading.Lock()

    def add(self, cost: float) -> None:
        with self._lock:
            self.spent += float(cost)

    def exceeded(self) -> bool:
        if self.limit_usd is None:
            return False
        with self._lock:
            return self.spent >= self.limit_usd


class _Limiter:
    """スレッド間で共有する単純なレートリミッタ（呼び出し間隔を空ける）。

    MCP の製品側レート制限は mcp_request=600/分（IP 単位）、ツール既定=120/分。
    並列で叩くと 429 になるので、クライアント側で 540/分に抑える。
    """

    def __init__(self, per_minute: int | None) -> None:
        self.interval = (60.0 / per_minute) if per_minute else 0.0
        self._lock = threading.Lock()
        self._next = 0.0

    def acquire(self) -> None:
        if self.interval <= 0:
            return
        with self._lock:
            now = time.monotonic()
            wait = self._next - now
            self._next = (self._next if wait > 0 else now) + self.interval
        if wait > 0:
            time.sleep(wait)


class _PacedMcpClient:
    """`call_tool` の前にレートリミッタを待つ MCP クライアントのラッパー。"""

    def __init__(self, client: Any, limiter: _Limiter) -> None:
        self._client = client
        self._limiter = limiter

    def call_tool(self, name: str, arguments: Mapping[str, Any] | None = None) -> Any:
        self._limiter.acquire()
        return self._client.call_tool(name, arguments)

    def __getattr__(self, item: str) -> Any:
        return getattr(self._client, item)


class _ThreadMcpClients:
    """スレッドごとに 1 つの MCP クライアント（OAuth 済み）を使う。"""

    def __init__(self, context: RunContext) -> None:
        self._context = context
        self._local = threading.local()

    def get(self) -> Any:
        if self._context.mcp_client is not None:
            return self._context.mcp_client
        client = getattr(self._local, "client", None)
        if client is None:
            if self._context.mcp_factory is None:
                raise RuntimeError("mcp client is unavailable")
            client = self._context.mcp_factory()
            self._local.client = client
        return client


@dataclass
class SurfaceOutcome:
    ranked: list[str] = field(default_factory=list)
    strategy: str = "none"
    failure_reason: str | None = None
    tool_calls: int = 0
    tool_names: list[str] = field(default_factory=list)
    tool_result_truncations: int = 0
    input_tokens: int = 0
    output_tokens: int = 0
    cost_usd: float = 0.0
    raw_logs: list[dict[str, Any]] = field(default_factory=list)
    # mcp+llm の最初に成功した search_products の結果（product_id 列）。
    # None は未計測（ツール未使用・成功なし・他面）、[] は初回成功が 0 件。
    first_search_product_ids: list[str] | None = None


def default_run_dir(config: RunConfig) -> Path:
    root = esci_download.data_dir()
    stamp = datetime.now().strftime("%Y%m%d-%H%M%S")
    model_slug = config.model.replace("/", "-") if config.model else "none"
    return root / "runs" / f"{stamp}-{config.surface}-{model_slug}"


def _safe_product_code(product_id: str, locale: str = dataset.LOCALE) -> str:
    """表示用の商品コード。壊れた（長すぎる）ID でも落ちないようにする。"""
    try:
        return dataset.product_code(product_id, locale)
    except ValueError:
        return str(product_id)[:64]


def make_record(
    *,
    config: RunConfig,
    query_record: dataset.QueryRecord,
    trial: int,
    outcome: SurfaceOutcome,
    candidate_ids: Sequence[str] | frozenset[str],
    duration_ms: int,
) -> dict[str, Any]:
    qrels = query_record.qrels()
    result = scoring.score_query(
        outcome.ranked,
        qrels,
        candidate_ids=candidate_ids,
        failure_reason=outcome.failure_reason,
    )
    meta = SURFACE_META.get(config.surface, {"track": "?", "kind": "?"})
    first_search_ids = (
        list(outcome.first_search_product_ids)
        if outcome.first_search_product_ids is not None
        else None
    )
    first_search_ndcg: float | None = None
    if first_search_ids:
        first_search_ndcg = scoring.ndcg(first_search_ids, qrels, scoring.ESCI_REPO_NDCG)
    return {
        "query_id": query_record.query_id,
        "trial": trial,
        "surface": config.surface,
        "model": config.model if meta["kind"] in ("llm", "llm-tools", "chat") else "",
        "track": meta["track"],
        "condition": config.condition,
        "ground_truth": qrels,
        "ranked_product_ids": list(outcome.ranked),
        "ranked_product_codes": [_safe_product_code(pid, config.locale) for pid in outcome.ranked],
        "first_search_product_ids": first_search_ids,
        "first_search_ndcg": first_search_ndcg,
        "failure_reason": outcome.failure_reason,
        "parse_strategy": outcome.strategy,
        "tool_calls": outcome.tool_calls,
        "tool_call_names": list(outcome.tool_names),
        "tool_result_truncations": outcome.tool_result_truncations,
        "tokens": {"input": outcome.input_tokens, "output": outcome.output_tokens},
        "cost_usd": round(float(outcome.cost_usd), 8),
        "duration_ms": duration_ms,
        "failed": result["failed"],
        "metrics": result["metrics"],
        "complete_ranking": result["complete_ranking"],
        "zero_relevant": result["zero_relevant"],
        "n_ranked": result["n_ranked"],
        "n_candidates": result["n_candidates"],
    }


# ---------------------------------------------------------------------------
#  面の実行
# ---------------------------------------------------------------------------


def _baseline_surface(
    config: RunConfig,
    query_record: dataset.QueryRecord,
    order: Sequence[str],
) -> SurfaceOutcome:
    if config.surface == "random":
        return SurfaceOutcome(
            ranked=baselines.random_ranking(query_record.query_id, order, seed=config.seed),
            strategy="random",
        )
    if config.surface in ("bm25-title", "bm25-full"):
        full = config.surface == "bm25-full"
        texts = {
            pid: (
                query_record.candidates[pid].full_text()
                if full
                else query_record.candidates[pid].title
            )
            for pid in order
        }
        ranked = baselines.bm25_ranking(query_record.query, list(order), texts)
        return SurfaceOutcome(ranked=ranked, strategy=config.surface)
    raise ValueError(f"unknown baseline surface: {config.surface}")


def _llm_candidates_surface(
    config: RunConfig,
    query_record: dataset.QueryRecord,
    order: Sequence[str],
    context: RunContext,
) -> SurfaceOutcome:
    if context.llm is None:
        return SurfaceOutcome(failure_reason="no_llm_client")
    candidates = [query_record.candidates[pid] for pid in order]
    messages = build_candidates_prompt(
        query_record.query,
        query_record.query_id,
        candidates,
        order,
        condition=config.condition,
        locale=config.locale,
    )
    response = context.llm.complete(
        messages,
        model=config.model,
        temperature=config.temperature,
        max_tokens=config.max_tokens,
        seed=config.seed,
        reasoning_effort=config.reasoning_effort,
    )
    outcome = SurfaceOutcome(
        input_tokens=response.input_tokens,
        output_tokens=response.output_tokens,
        cost_usd=response.cost_usd,
        tool_calls=len(response.tool_calls),
        tool_names=[call.get("name", "") for call in response.tool_calls],
        raw_logs=[
            {
                "query_id": query_record.query_id,
                "surface": config.surface,
                "messages": messages,
                "response": response.raw or {"text": response.text},
                "failure_reason": response.failure_reason,
            }
        ],
    )
    if response.failure_reason:
        outcome.failure_reason = response.failure_reason
        return outcome
    ranked, strategy = extract_ranked_ids(
        response.text,
        locale=config.locale,
        known_ids=order,
    )
    outcome.ranked = ranked
    outcome.strategy = strategy
    if not ranked:
        outcome.failure_reason = (
            "empty_output" if not (response.text or "").strip() else "empty_ranking"
        )
    return outcome


def mcp_tools_for_litellm(mcp_tools: Sequence[Mapping[str, Any]]) -> list[dict[str, Any]]:
    """MCP の tool 定義を OpenAI function 形式にする（catalog 系のみ）。"""
    converted: list[dict[str, Any]] = []
    for tool in mcp_tools:
        name = str(tool.get("name", ""))
        if name not in MCP_ALLOWED_TOOLS:
            continue
        schema = tool.get("inputSchema") or {"type": "object", "properties": {}}
        converted.append(
            {
                "type": "function",
                "function": {
                    "name": name,
                    "description": str(tool.get("description", "")),
                    "parameters": schema,
                },
            }
        )
    return converted


def serialize_tool_result(result: Any, max_chars: int = 0) -> tuple[str, bool]:
    """MCP ツール結果を LLM に渡す JSON 文字列にする。

    max_chars <= 0 は無制限。正の値で切り詰める場合も壊れた JSON を返さない:
    商品リスト（Mapping の products / items など、または先頭の list 値）の末尾を
    落とし、`_truncated` などのマーカーを足した有効な JSON にする。
    戻り値は (content, truncated)。
    """
    full = json.dumps(result, ensure_ascii=False)
    if max_chars <= 0 or len(full) <= max_chars:
        return full, False
    return _truncated_tool_result(result, max_chars, len(full)), True


def _truncated_tool_result(result: Any, max_chars: int, original_chars: int) -> str:
    """max_chars 以内に収まるよう商品リストの先頭だけを残した JSON を返す。

    リストが無い・マーカーすら収まらないほど上限が小さい場合も、有効な JSON の
    切り詰めマーカーを返す（極端に小さい上限では上限を超えうる）。
    """
    marker = {"_truncated": True, "_original_chars": original_chars}
    container_key: str | None = None
    items: list[Any] | None = None
    if isinstance(result, list):
        container_key = "products"
        items = result
    elif isinstance(result, Mapping):
        for key in ("products", "items"):
            value = result.get(key)
            if isinstance(value, list):
                container_key = key
                items = value
                break
        if items is None:
            for key, value in result.items():
                if isinstance(value, list):
                    container_key = key
                    items = value
                    break
    if items is None or container_key is None:
        return json.dumps(marker, ensure_ascii=False)

    def render(kept: int) -> str:
        payload: dict[str, Any]
        if isinstance(result, Mapping):
            payload = {key: value for key, value in result.items() if key != container_key}
        else:
            payload = {}
        payload[container_key] = list(items[:kept])
        payload.update(
            {
                "_truncated": True,
                "_original_chars": original_chars,
                "_original_items": len(items),
                "_kept_items": kept,
            }
        )
        return json.dumps(payload, ensure_ascii=False)

    low, high = 0, len(items)
    best: str | None = None
    while low <= high:
        mid = (low + high) // 2
        text = render(mid)
        if len(text) <= max_chars:
            best = text
            low = mid + 1
        else:
            high = mid - 1
    if best is not None:
        return best
    return json.dumps(marker, ensure_ascii=False)


def _rows_to_product_ids(
    rows: Any,
    ec_id_to_product: Mapping[int, str],
) -> tuple[list[str], int]:
    """MCP ツールの戻り（行の配列 or {"products": ...}）を product_id 列にする。"""
    if isinstance(rows, Mapping):
        rows = rows.get("products") or rows.get("items") or []
    if not isinstance(rows, list):
        return [], 0
    ids: list[str] = []
    unknown_ec = 0
    for row in rows:
        if not isinstance(row, Mapping):
            continue
        ec_id = row.get("id") or row.get("product_id")
        try:
            ec_int = int(ec_id)
        except (TypeError, ValueError):
            unknown_ec += 1
            continue
        product_id = ec_id_to_product.get(ec_int)
        if product_id is None:
            unknown_ec += 1
            continue
        ids.append(product_id)
    return ids, unknown_ec


def _tool_rows(result: Any) -> list[Any] | None:
    """MCP ツール結果から商品行の配列を取り出す。エラー応答は None。

    既知の形は `[{...}, ...]` または `{"products": [...]}` / `{"items": [...]}`。
    マッピングにリストがない場合は空（0 件）とする。
    """
    if isinstance(result, Mapping):
        if result.get("error"):
            return None
        for key in ("products", "items"):
            value = result.get(key)
            if isinstance(value, list):
                return value
        for value in result.values():
            if isinstance(value, list):
                return value
        return []
    if isinstance(result, list):
        return result
    return []


def _tool_row_product_id(
    row: Mapping[str, Any],
    ec_id_map: Mapping[int, str] | None,
    locale: str,
    known_ids: frozenset[str] | set[str],
) -> str | None:
    """ツール結果の 1 行（`id` / `product_id` / `product_code`）を product_id にする。

    - `id`: EC-CUBE の商品 ID（数値）→ `ec_id_map` で ESCI product_id に戻す
    - `product_id`: ESCI product_id そのもの（数値なら EC ID としても試す）
    - `product_code`: `ESCI-JP-<product_id>` 接尾辞を product_id にする
    """
    for key in ("id", "product_id", "product_code"):
        raw = row.get(key)
        if raw is None or raw == "":
            continue
        text = str(raw).strip()
        if not text:
            continue
        if text in known_ids:
            return text
        try:
            return dataset.product_id_from_code(text, locale)
        except ValueError:
            pass
        try:
            ec_int: int | None = int(text)
        except ValueError:
            ec_int = None
        if ec_int is not None and ec_id_map:
            mapped = ec_id_map.get(ec_int)
            if mapped is not None:
                return mapped
        if key == "product_id":
            # product_id は ESCI の ID そのもの（クエリ候補外の未判定商品も含む）
            return text
    return None


def _first_search_ids(
    result: Any,
    ec_id_map: Mapping[int, str] | None,
    locale: str,
    known_ids: frozenset[str] | set[str],
) -> list[str] | None:
    """search_products の結果から product_id 列を取り出す（エラー応答は None）。"""
    rows = _tool_rows(result)
    if rows is None:
        return None
    ids: list[str] = []
    for row in rows:
        if not isinstance(row, Mapping):
            continue
        product_id = _tool_row_product_id(row, ec_id_map, locale, known_ids)
        if product_id is not None:
            ids.append(product_id)
    return ids


def _ec_cube_standard_surface(
    config: RunConfig,
    query_record: dataset.QueryRecord,
    context: RunContext,
    mcp_client: Any,
) -> SurfaceOutcome:
    if mcp_client is None or context.ec_id_map is None:
        return SurfaceOutcome(failure_reason="no_mcp_client")
    result = mcp_client.call_tool(
        "search_products",
        {"keyword": query_record.query, "limit": config.top_k},
    )
    outcome = SurfaceOutcome(tool_calls=1, tool_names=["search_products"], strategy="search_products")
    if isinstance(result, Mapping) and result.get("error"):
        outcome.failure_reason = f"mcp_error: {result.get('error')}"
        outcome.strategy = "none"
        return outcome
    ids, _unknown = _rows_to_product_ids(result, context.ec_id_map)
    outcome.ranked = ids
    return outcome


def _mcp_llm_surface(
    config: RunConfig,
    query_record: dataset.QueryRecord,
    context: RunContext,
    mcp_client: Any,
) -> SurfaceOutcome:
    if context.llm is None or mcp_client is None or context.mcp_tools is None:
        return SurfaceOutcome(failure_reason="no_mcp_client")
    tools = mcp_tools_for_litellm(context.mcp_tools)
    if not tools:
        return SurfaceOutcome(failure_reason="no_mcp_tools")
    messages: list[dict[str, Any]] = list(build_tools_prompt(query_record.query))
    outcome = SurfaceOutcome()
    text = ""
    fail: str | None = None
    max_calls = max(1, config.max_tool_calls)

    def ask(send_tools: list[dict[str, Any]] | None) -> LlmResponse:
        response = context.llm.complete(
            messages,
            model=config.model,
            temperature=config.temperature,
            max_tokens=config.max_tokens,
            seed=config.seed,
            tools=send_tools,
            reasoning_effort=config.reasoning_effort,
        )
        outcome.input_tokens += response.input_tokens
        outcome.output_tokens += response.output_tokens
        outcome.cost_usd += response.cost_usd
        outcome.raw_logs.append(
            {
                "query_id": query_record.query_id,
                "surface": config.surface,
                "messages": list(messages),
                "response": response.raw or {"text": response.text},
                "failure_reason": response.failure_reason,
            }
        )
        return response

    while True:
        response = ask(tools)
        if response.failure_reason:
            fail = response.failure_reason
            break
        if response.tool_calls:
            # tool_call_id は assistant の tool_calls と tool 応答で同じ ID を使う。
            normalized_calls: list[tuple[str, str, dict[str, Any]]] = []
            for index, call in enumerate(response.tool_calls):
                call_id = str(call.get("id") or f"call_{outcome.tool_calls + index}")
                arguments = call.get("arguments") or {}
                normalized_calls.append((call_id, str(call.get("name", "")), arguments))
            messages.append(
                {
                    "role": "assistant",
                    "content": response.text or "",
                    "tool_calls": [
                        {
                            "id": call_id,
                            "type": "function",
                            "function": {
                                "name": name,
                                "arguments": json.dumps(arguments, ensure_ascii=False),
                            },
                        }
                        for call_id, name, arguments in normalized_calls
                    ],
                }
            )
            for call_id, name, arguments in normalized_calls:
                if outcome.tool_calls >= max_calls:
                    # 上限後に同じ応答へ含まれていた未実行の呼び出し。最終回答ターンの
                    # メッセージ列を壊さないようエラー応答だけ返す（MCP は呼ばない）。
                    messages.append(
                        {
                            "role": "tool",
                            "tool_call_id": call_id,
                            "content": json.dumps(
                                {"error": "tool_call_limit_reached"}, ensure_ascii=False
                            ),
                        }
                    )
                    continue
                outcome.tool_calls += 1
                outcome.tool_names.append(name)
                if name not in MCP_ALLOWED_TOOLS:
                    # LLM が許可外（注文確定など）のツール名を返しても MCP は呼ばない。
                    fail = f"disallowed_tool: {name}"
                    messages.append(
                        {
                            "role": "tool",
                            "tool_call_id": call_id,
                            "content": json.dumps({"error": fail}, ensure_ascii=False),
                        }
                    )
                    break
                result = mcp_client.call_tool(name, arguments)
                if name == "search_products" and outcome.first_search_product_ids is None:
                    # 最初に成功した検索結果（エラー応答は除く）を初回検索として残す。
                    # 初回が 0 件なら [] のまま（2 回目の結果では上書きしない）。
                    first_ids = _first_search_ids(
                        result,
                        context.ec_id_map,
                        config.locale,
                        _known_product_ids(context, query_record),
                    )
                    if first_ids is not None:
                        outcome.first_search_product_ids = first_ids
                content, truncated = serialize_tool_result(
                    result, config.max_tool_result_chars
                )
                if truncated:
                    outcome.tool_result_truncations += 1
                messages.append(
                    {
                        "role": "tool",
                        "tool_call_id": call_id,
                        "content": content,
                    }
                )
            if fail is not None:
                break
            if outcome.tool_calls >= max_calls:
                # 上限に達したらツールを渡さずに最終回答を 1 回だけ要求する（T7）。
                # それでもテキストが空なら empty_output。
                final = ask(None)
                if final.failure_reason:
                    fail = final.failure_reason
                else:
                    text = final.text or ""
                break
            continue
        text = response.text or ""
        break

    if fail is not None:
        outcome.failure_reason = fail
        return outcome
    if not text:
        outcome.failure_reason = "empty_output"
        return outcome
    names = _name_map(query_record, context, config) if config.allow_names else None
    ranked, strategy = extract_ranked_ids(
        text,
        locale=config.locale,
        allow_names=config.allow_names,
        names=names,
        ec_id_map=context.ec_id_map,
        known_ids=_small_known_ids(query_record),
    )
    outcome.ranked = ranked
    outcome.strategy = strategy
    if not ranked:
        outcome.failure_reason = "empty_ranking"
    return outcome


def _chat_llm_surface(
    config: RunConfig,
    query_record: dataset.QueryRecord,
    context: RunContext,
) -> SurfaceOutcome:
    if context.chat_client is None:
        return SurfaceOutcome(failure_reason="no_chat_client")
    prompt = build_chat_prompt(query_record.query, locale=config.locale)
    session_id = _uuid4()
    try:
        payload = context.chat_client.chat(prompt, session_id)
    except Exception as exc:  # ChatApiError を含む
        return SurfaceOutcome(
            failure_reason=f"chat_error: {type(exc).__name__}: {exc}",
            raw_logs=[
                {
                    "query_id": query_record.query_id,
                    "surface": config.surface,
                    "messages": [{"role": "user", "content": prompt}],
                    "session_id": session_id,
                    "failure_reason": f"chat_error: {type(exc).__name__}: {exc}",
                }
            ],
        )
    reply = str(payload.get("reply") or "") if isinstance(payload, Mapping) else ""
    outcome = SurfaceOutcome(
        raw_logs=[
            {
                "query_id": query_record.query_id,
                "surface": config.surface,
                "messages": [{"role": "user", "content": prompt}],
                "session_id": session_id,
                "response": payload if isinstance(payload, Mapping) else {"reply": reply},
                "failure_reason": None,
            }
        ]
    )
    tools_used = payload.get("tools_used") if isinstance(payload, Mapping) else None
    if isinstance(tools_used, list):
        outcome.tool_calls = len(tools_used)
        outcome.tool_names = [str(t) for t in tools_used]

    if context.env is not None:
        try:
            log = context.env.chat_log_for_session(session_id)
        except Exception as exc:  # ログ取得失敗で採点は止めない
            log = {"calls": 0, "token_input": 0, "token_output": 0, "provider_models": [], "error": str(exc)}
        outcome.input_tokens = int(log.get("token_input") or 0)
        outcome.output_tokens = int(log.get("token_output") or 0)
        provider_models = log.get("provider_models") or []
        if context.chat_provider_model and provider_models:
            expected = tuple(context.chat_provider_model)
            if any(tuple(pm) != expected for pm in provider_models):
                outcome.failure_reason = (
                    f"model_mismatch: expected {expected}, log={provider_models}"
                )
                outcome.cost_usd = estimate_cost(config.model, outcome.input_tokens, outcome.output_tokens)
                return outcome
    outcome.cost_usd = estimate_cost(config.model, outcome.input_tokens, outcome.output_tokens)

    if not reply.strip():
        outcome.failure_reason = "empty_output"
        return outcome
    names = _name_map(query_record, context, config) if config.allow_names else None
    ranked, strategy = extract_ranked_ids(
        reply,
        locale=config.locale,
        allow_names=config.allow_names,
        names=names,
        ec_id_map=context.ec_id_map,
        known_ids=_small_known_ids(query_record),
    )
    outcome.ranked = ranked
    outcome.strategy = strategy
    if not ranked:
        outcome.failure_reason = "empty_ranking"
    return outcome


def _uuid4() -> str:
    import uuid

    return str(uuid.uuid4())


def _name_map(
    query_record: dataset.QueryRecord,
    context: RunContext,
    config: RunConfig,
) -> Mapping[str, str] | Sequence[tuple[str, str]]:
    """商品名 → product_id。カタログ全体の名前（事前計算済み）があればそれを優先する。"""
    if context.catalog_name_pairs:
        return context.catalog_name_pairs
    names: dict[str, str] = {}
    for pid, candidate in query_record.candidates.items():
        if candidate.title:
            names[candidate.title] = pid
    return names


def _small_known_ids(query_record: dataset.QueryRecord) -> frozenset[str]:
    """候補 ID だけ（Track B のカタログ全件を走査しない）。

    bare ID 抽出をカタログ全体で行うと 8 万件の正規表現走査になる（S4 実測で CPU 98%）。
    """
    return frozenset(query_record.candidates)


def _known_product_ids(context: RunContext, query_record: dataset.QueryRecord) -> set[str]:
    known = set(query_record.candidates)
    if context.ec_id_map:
        known.update(context.ec_id_map.values())
    return known


# ---------------------------------------------------------------------------
#  実行本体
# ---------------------------------------------------------------------------


def _resolve_query_ids(
    config: RunConfig,
    queries: Mapping[str, dataset.QueryRecord],
) -> list[str]:
    if config.query_ids:
        missing = [qid for qid in config.query_ids if qid not in queries]
        if missing:
            raise ValueError(f"unknown query_ids for split={config.split}: {missing[:5]}")
        return sorted(config.query_ids)
    all_ids = list(queries)
    count = config.queries if config.queries is not None else len(all_ids)
    return dataset.select_queries(all_ids, count, seed=config.seed)


def _run_one(
    config: RunConfig,
    meta: Mapping[str, str],
    query_record: dataset.QueryRecord,
    trial: int,
    order: Sequence[str] | None,
    catalog_ids: frozenset[str] | Sequence[str] | None,
    context: RunContext,
    clients: _ThreadMcpClients,
    budget: _Budget,
    raw_dir: Path,
) -> dict[str, Any]:
    started = time.perf_counter()
    try:
        if budget.exceeded():
            outcome = SurfaceOutcome(failure_reason="budget_exceeded")
        elif meta["kind"] == "baseline":
            outcome = _baseline_surface(config, query_record, order or [])
        elif config.surface == "llm-candidates":
            outcome = _llm_candidates_surface(config, query_record, order or [], context)
        elif config.surface == "ec-cube-standard":
            outcome = _ec_cube_standard_surface(config, query_record, context, clients.get())
        elif config.surface == "mcp+llm":
            outcome = _mcp_llm_surface(config, query_record, context, clients.get())
        elif config.surface == "chat+llm":
            outcome = _chat_llm_surface(config, query_record, context)
        else:  # pragma: no cover - SURFACE_META と同期している
            outcome = SurfaceOutcome(failure_reason=f"unimplemented_surface: {config.surface}")
    except Exception as exc:  # 1 エピソードの失敗で全体を止めない
        outcome = SurfaceOutcome(failure_reason=f"runner_error: {type(exc).__name__}: {exc}")

    duration_ms = int((time.perf_counter() - started) * 1000)
    budget.add(outcome.cost_usd)
    candidate_ids = order if meta["track"] == "A" else catalog_ids
    if candidate_ids is None:  # pragma: no cover - track A は order が必ずある
        candidate_ids = []
    try:
        record = make_record(
            config=config,
            query_record=query_record,
            trial=trial,
            outcome=outcome,
            candidate_ids=candidate_ids,
            duration_ms=duration_ms,
        )
    except Exception as exc:  # 記録作成の失敗で run 全体を止めない（失敗として 0 点）
        record = make_record(
            config=config,
            query_record=query_record,
            trial=trial,
            outcome=SurfaceOutcome(failure_reason=f"record_error: {type(exc).__name__}: {exc}"),
            candidate_ids=candidate_ids,
            duration_ms=duration_ms,
        )
    if outcome.raw_logs:
        slug = (config.model or "none").replace("/", "-")
        raw_path = (
            raw_dir
            / f"{config.surface}-{slug}-{config.condition}-{query_record.query_id}.{trial}.json"
        )
        try:
            raw_path.write_text(
                json.dumps(outcome.raw_logs, ensure_ascii=False, indent=2) + "\n",
                encoding="utf-8",
            )
        except OSError:  # pragma: no cover - ディスク障害で採点を止めない
            pass
    return record


def run(
    config: RunConfig,
    *,
    context: RunContext | None = None,
    write_manifest: bool = True,
) -> dict[str, Any]:
    """設定に従って 1 surface を実行し、run ディレクトリと集計を返す。"""
    if config.surface not in SURFACE_META:
        raise ValueError(f"unknown surface: {config.surface} (known: {sorted(SURFACE_META)})")
    if (
        config.budget_usd is not None
        and surface_calls_llm(config.surface)
        and config.model not in MODEL_PRICES_PER_MILLION
    ):
        # 未登録モデルは estimate_cost が 0 を返し、上限が効かずに走り続ける。
        # 非 LLM 面（random / bm25-* / ec-cube-standard）はモデルを使わないので検査しない。
        raise ValueError(
            f"budget_usd requires a priced model in MODEL_PRICES_PER_MILLION: {config.model!r}"
        )
    root = Path(config.data_dir) if config.data_dir else esci_download.data_dir()
    queries, stats = dataset.build_dataset(config.split, root=root, locale=config.locale)
    query_ids = _resolve_query_ids(config, queries)

    run_dir = Path(config.run_dir) if config.run_dir else default_run_dir(config)
    run_dir.mkdir(parents=True, exist_ok=True)
    raw_dir = run_dir / "raw"
    raw_dir.mkdir(parents=True, exist_ok=True)

    context = context or RunContext()
    meta = SURFACE_META[config.surface]
    track = meta["track"]

    # Track B は固定カタログを投入してから測る。
    catalog_ids: list[str] = []
    catalog_ec_products: int | None = None
    catalog_warnings: list[str] = []
    if track == "B":
        fixture, _product_map = esci_fixtures.build_fixture(queries, query_ids, locale=config.locale)
        fixture_path = run_dir / "esci_fixture.json"
        fixture_meta = esci_fixtures.write_fixture(fixture, fixture_path)
        context.fixture_meta = fixture_meta
        catalog_ids = sorted({pid for qid in query_ids for pid in queries[qid].candidates})
        if context.env is not None:
            if config.seed_fixtures:
                context.env.seed(fixture_path)
                context.env.snapshot()
            ec_map = context.env.product_id_map()
            context.ec_id_map = {
                ec_id: dataset.product_id_from_code(code, config.locale)
                for code, ec_id in ec_map.items()
            }
            catalog_ec_products = len(ec_map)
            context.fixture_meta["ec_products"] = catalog_ec_products
        if catalog_ec_products is None and context.ec_id_map:
            catalog_ec_products = len(context.ec_id_map)
        if catalog_ec_products is None:
            catalog_warnings.append(
                f"catalog_count_unknown: EC-CUBE の投入商品数を取得できなかった（前提: {S4_FULL_CATALOG_COUNT} 件）"
            )
        elif catalog_ec_products != S4_FULL_CATALOG_COUNT:
            catalog_warnings.append(
                f"catalog_count_mismatch: EC-CUBE の投入商品数 {catalog_ec_products} が "
                f"S4 / S3-lite の前提（{S4_FULL_CATALOG_COUNT} 件）と異なる。S4 と同じ条件で比較できない"
            )
        if context.catalog_names is None:
            names: dict[str, str] = {}
            for qid in query_ids:
                for pid, candidate in queries[qid].candidates.items():
                    if candidate.title:
                        names.setdefault(candidate.title, pid)
            context.catalog_names = names
            context.catalog_name_pairs = [
                (name.lower(), pid) for name, pid in names.items() if name
            ]
            context.catalog_product_ids = frozenset(catalog_ids)

    # チャット面は推論モデルを設定 DB に反映してから測る（ベースライン復元の後）。
    if meta["kind"] == "chat":
        if context.chat_provider_model is None:
            try:
                context.chat_provider_model = esci_fixtures.parse_chat_model(config.model)
            except ValueError as exc:
                raise SystemExit(str(exc)) from exc
        if context.env is not None:
            # チャットのモデル検証は製品が PluginData の ai_models.json を読む。
            # `--no-seed-fixtures` でも上書きを必ず置いてからモデルを設定する。
            write_override = getattr(context.env, "write_ai_models_override", None)
            if callable(write_override):
                write_override()
            context.env.set_chat_model(*context.chat_provider_model)

    if track == "A":
        candidate_sets = {
            qid: dataset.assign_candidate_order(qid, queries[qid].candidate_ids(), seed=config.seed)
            for qid in query_ids
        }
        catalog_for_scoring: frozenset[str] | None = None
    else:
        # Track B の候補はカタログ全体（S4 では約 80,000 件）。クエリごとに複製すると
        # メモリを食うので、1 つの frozenset を全レコードで共有する。
        # --no-seed-fixtures で既存のフルカタログを使う場合（S3-lite）は、処理対象の
        # 100 クエリの候補和集合（約 2,949）より EC-CUBE に存在する商品全体を採点候補に
        # する。そうしないとカタログ内だが候補外の商品が「架空 ID」に数えられ、S4 と
        # unjudged_rate / fabricated_id_rate を比較できない。
        candidate_sets = {}
        scoring_ids = set(catalog_ids)
        if context.ec_id_map:
            scoring_ids.update(context.ec_id_map.values())
        catalog_for_scoring = frozenset(scoring_ids)
    manifest = dataset.build_manifest(
        config.split,
        query_ids=query_ids,
        seed=config.seed,
        queries=queries,
        stats=stats,
        candidate_sets=candidate_sets if track == "A" else None,
        schemes=scoring.SCHEMES,
        download_manifest=_load_download_manifest(root),
    )
    manifest["surface"] = config.surface
    manifest["track"] = track
    manifest["run"] = config.to_dict()
    manifest["model_settings"] = _model_settings(config, context)
    manifest["tool_result"] = {
        "max_chars": config.max_tool_result_chars,
        "truncation": (
            "unlimited" if config.max_tool_result_chars <= 0 else "structured_json"
        ),
    }
    manifest["product_map"] = {
        pid: dataset.product_code(pid, config.locale)
        for qid in query_ids
        for pid in queries[qid].candidates
    }
    manifest["catalog"] = {
        "count": len(catalog_ids) if track == "B" else None,
        "ec_products": catalog_ec_products if track == "B" else None,
        "scoring_candidates": (
            len(catalog_for_scoring) if catalog_for_scoring is not None else None
        ),
        "seeded": bool(config.seed_fixtures) if track == "B" else None,
        "expected_full_catalog": S4_FULL_CATALOG_COUNT if track == "B" else None,
        "warnings": list(catalog_warnings),
        "synthetic": {"price": esci_fixtures.SYNTHETIC_PRICE, "stock": esci_fixtures.SYNTHETIC_STOCK},
        "fixture": context.fixture_meta,
    }
    for warning in catalog_warnings:
        print(f"[esci-runner] warning: {warning}", file=sys.stderr)
    manifest["scoring"] = {
        "k": scoring.DEFAULT_K,
        "relevant_labels": list(scoring.DEFAULT_RELEVANT_LABELS),
        "schemes": {
            name: {"gains": dict(scheme.gains), "source": scheme.source}
            for name, scheme in scoring.SCHEMES.items()
        },
        "failure_policy": "failure => score 0, included in all-query denominator",
        "judged_only": {
            "definition": (
                "drop IDs not present in qrels from the ranking, then rescore with the same scheme"
            ),
            "metrics": [f"judged_only.{name}" for name in scoring.SCHEMES],
        },
    }
    if write_manifest:
        payload = json.dumps(manifest, ensure_ascii=False, indent=2, sort_keys=True) + "\n"
        (run_dir / "manifest.json").write_text(payload, encoding="utf-8")
        if config.append:
            slug = (config.model or "none").replace("/", "-")
            per_run = run_dir / "manifests" / f"{config.surface}-{slug}-{config.condition}.json"
            per_run.parent.mkdir(parents=True, exist_ok=True)
            per_run.write_text(payload, encoding="utf-8")

    records_path = run_dir / "records.jsonl"
    existing: list[dict[str, Any]] = []
    if config.append and records_path.is_file():
        existing = load_records(run_dir)
    records: list[dict[str, Any]] = []
    budget = _Budget(config.budget_usd)
    clients = _ThreadMcpClients(context)
    tasks = [(qid, trial) for qid in query_ids for trial in range(config.trials)]

    with records_path.open("w", encoding="utf-8") as handle:
        if config.concurrency <= 1:
            for query_id, trial in tasks:
                record = _run_one(
                    config,
                    meta,
                    queries[query_id],
                    trial,
                    candidate_sets.get(query_id),
                    catalog_for_scoring,
                    context,
                    clients,
                    budget,
                    raw_dir,
                )
                records.append(record)
                handle.write(json.dumps(record, ensure_ascii=False, sort_keys=True) + "\n")
                handle.flush()
                _progress(len(records), len(tasks), budget, config.surface)
        else:
            with ThreadPoolExecutor(max_workers=max(1, config.concurrency)) as pool:
                pending: dict[Future[dict[str, Any]], tuple[str, int]] = {}
                iterator = iter(tasks)
                exhausted = False
                while True:
                    while not exhausted and len(pending) < max(1, config.concurrency) * 2:
                        try:
                            query_id, trial = next(iterator)
                        except StopIteration:
                            exhausted = True
                            break
                        future = pool.submit(
                            _run_one,
                            config,
                            meta,
                            queries[query_id],
                            trial,
                            candidate_sets.get(query_id),
                            catalog_for_scoring,
                            context,
                            clients,
                            budget,
                            raw_dir,
                        )
                        pending[future] = (query_id, trial)
                    if not pending:
                        break
                    done, _ = wait(pending, return_when=FIRST_COMPLETED)
                    for future in done:
                        pending.pop(future)
                        record = future.result()
                        records.append(record)
                        handle.write(json.dumps(record, ensure_ascii=False, sort_keys=True) + "\n")
                        handle.flush()
                        _progress(len(records), len(tasks), budget, config.surface)
                    if exhausted and not pending:
                        break

        if config.append:
            merged: dict[tuple[Any, ...], dict[str, Any]] = {}
            for item in [*existing, *records]:
                key = (
                    item.get("query_id"),
                    item.get("trial"),
                    item.get("surface"),
                    item.get("model"),
                    item.get("condition"),
                )
                merged[key] = item
            records_out = [
                merged[key]
                for key in sorted(merged, key=lambda k: tuple(str(part) for part in k))
            ]
            handle.seek(0)
            handle.truncate()
            for item in records_out:
                handle.write(json.dumps(item, ensure_ascii=False, sort_keys=True) + "\n")
        else:
            records_out = list(records)

    skipped = sum(1 for r in records if r.get("failure_reason") == "budget_exceeded")
    budget_exceeded = skipped > 0
    if budget_exceeded:
        manifest["budget_exceeded"] = True
        if write_manifest:
            payload = json.dumps(manifest, ensure_ascii=False, indent=2, sort_keys=True) + "\n"
            (run_dir / "manifest.json").write_text(payload, encoding="utf-8")
        print(
            f"[esci-runner] budget exceeded: spent=${budget.spent:.4f} limit=${config.budget_usd}. "
            f"{skipped} of {len(tasks)} tasks recorded as budget_exceeded.",
            file=sys.stderr,
        )

    summary = write_summary(run_dir, records_out, manifest=manifest)
    spent = sum(float(r.get("cost_usd") or 0.0) for r in records_out)
    print(
        f"[esci-runner] {config.surface}: {len(records_out)} records, cost=${spent:.6f}"
        + (f" (budget ${config.budget_usd})" if config.budget_usd else ""),
        file=sys.stderr,
    )
    return {
        "run_dir": str(run_dir),
        "records": records_out,
        "summary": summary,
        "manifest": manifest,
        "budget_exceeded": budget_exceeded,
        "cost_usd": spent,
    }


def _progress(done: int, total: int, budget: _Budget, surface: str) -> None:
    if done % 500 == 0 or done == total:
        spent = budget.spent
        print(
            f"[esci-runner] {surface}: {done}/{total} records, spent=${spent:.6f}",
            file=sys.stderr,
            flush=True,
        )


def _model_settings(config: RunConfig, context: RunContext) -> dict[str, Any]:
    """実行時のモデル設定を manifest に残す（送った値と送らなかった値を区別）。"""
    gpt6 = is_gpt6_model(config.model)
    llm_surface = surface_calls_llm(config.surface)
    settings: dict[str, Any] = {
        "model": config.model if llm_surface else None,
        "surface_calls_llm": llm_surface,
        "temperature_requested": config.temperature,
        "seed_requested": config.seed,
        "reasoning_effort_requested": config.reasoning_effort,
        "max_tokens_requested": config.max_tokens,
        "chat_provider_model": list(context.chat_provider_model)
        if context.chat_provider_model
        else None,
        "concurrency": config.concurrency,
    }
    if not llm_surface:
        note = f"not_applicable: surface {config.surface!r} does not call an LLM"
        settings.update(
            {
                "temperature_applied": None,
                "temperature_note": note,
                "seed_applied": None,
                "seed_note": note,
                "reasoning_effort": None,
                "reasoning_effort_note": note,
                "max_tokens_param": None,
                "max_tokens": None,
                "max_tokens_note": note,
            }
        )
        return settings
    if config.surface == "chat+llm":
        # チャット面は製品（PHP）が送る。ランナーの --max-tokens / --seed /
        # --reasoning-effort / 温度は使われないので「送っていない」と記録する。
        settings.update(
            {
                "temperature_applied": None,
                "temperature_note": "chat surface: product OpenAiAgent does not send temperature",
                "seed_applied": None,
                "seed_note": "chat surface: product OpenAiAgent does not send seed",
                "reasoning_effort": None,
                "reasoning_effort_note": (
                    "chat surface: resolved by the product from ai_models.json"
                    " (reasoning_effort_with_tools) when tools are used"
                ),
                "max_tokens_param": None,
                "max_tokens": None,
                "max_tokens_note": (
                    "chat surface: product Config::max_tokens (default 4096); "
                    "runner --max-tokens is not sent"
                ),
            }
        )
        return settings

    openai_model = config.model.startswith("openai/")
    settings.update(
        {
            "temperature_applied": None if gpt6 else config.temperature,
            "temperature_note": (
                "gpt-6-luna rejects temperature 0.0 (only the default 1 is supported); "
                "the request omits temperature"
                if gpt6
                else None
            ),
            "seed_applied": config.seed if openai_model else None,
            "seed_note": None if openai_model else "only openai/* receives seed",
            "reasoning_effort": config.reasoning_effort if gpt6 else None,
            "reasoning_effort_note": (
                None if gpt6 else "only openai/gpt-6* receives reasoning_effort"
            ),
            "max_tokens_param": "max_completion_tokens" if gpt6 else "max_tokens",
            "max_tokens": config.max_tokens,
        }
    )
    return settings


def _load_download_manifest(root: Path) -> dict[str, Any] | None:
    path = esci_download.manifest_path(root)
    if not path.is_file():
        return None
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except ValueError:
        return None


# ---------------------------------------------------------------------------
#  集計・レポート
# ---------------------------------------------------------------------------


def _group_key(record: Mapping[str, Any]) -> tuple[str, str, str, str]:
    return (
        str(record.get("track", "")),
        str(record.get("surface", "")),
        str(record.get("model", "")),
        str(record.get("condition", "")),
    )


def _percentile(values: Sequence[float], p: float) -> float | None:
    """線形補間のパーセンタイル（numpy の既定と同じ方式）。空列は None。"""
    data = sorted(float(value) for value in values)
    if not data:
        return None
    if len(data) == 1:
        return data[0]
    rank = (len(data) - 1) * (p / 100.0)
    low = math.floor(rank)
    high = math.ceil(rank)
    if low == high:
        return data[int(rank)]
    weight = rank - low
    return data[low] * (1.0 - weight) + data[high] * weight


def _is_number(value: Any) -> bool:
    return isinstance(value, (int, float)) and not isinstance(value, bool)


def _record_ranked_count(record: Mapping[str, Any]) -> int:
    n_ranked = record.get("n_ranked")
    if _is_number(n_ranked):
        return int(n_ranked)
    ranked = record.get("ranked_product_ids")
    return len(ranked) if isinstance(ranked, list) else 0


def _quality_stats(records: Sequence[Mapping[str, Any]]) -> dict[str, Any]:
    """遅延・費用・抽出件数・初回検索の集計（全レコードを分母にする）。

    - `duration_ms_*`: `duration_ms`（失敗時の打ち切り時間を含む）
    - `cost_usd_*`: `cost_usd` の合計と 1 レコードあたり（失敗で LLM を呼んでいなければ 0）
    - `ranked_count_*`: `ranked_product_ids` の件数（LLM が列挙した件数、失敗は 0 件）
    - `first_search_*`: `first_search_ndcg` が非 null のレコードだけを分母にする
      （`first_search_n` がその件数）
    """
    count = len(records)
    durations = [
        float(record["duration_ms"])
        for record in records
        if _is_number(record.get("duration_ms"))
    ]
    costs = [float(record.get("cost_usd") or 0.0) for record in records]
    ranked_counts = [_record_ranked_count(record) for record in records]
    first_search = [
        float(record["first_search_ndcg"])
        for record in records
        if _is_number(record.get("first_search_ndcg"))
    ]
    total_cost = sum(costs)
    return {
        "duration_ms_mean": (sum(durations) / len(durations)) if durations else None,
        "duration_ms_p50": _percentile(durations, 50),
        "duration_ms_p95": _percentile(durations, 95),
        "cost_usd_total": total_cost,
        "cost_per_query": (total_cost / count) if count else None,
        "ranked_count_mean": (sum(ranked_counts) / count) if count else None,
        "ranked_count_median": _percentile(ranked_counts, 50),
        "ranked_count_zero_rate": (
            sum(1 for value in ranked_counts if value == 0) / count if count else None
        ),
        "first_search_n": len(first_search),
        "first_search_ndcg": (
            sum(first_search) / len(first_search) if first_search else None
        ),
    }


def summarize_records(records: Sequence[Mapping[str, Any]]) -> list[dict[str, Any]]:
    groups: dict[tuple[str, str, str, str], list[Mapping[str, Any]]] = {}
    for record in records:
        groups.setdefault(_group_key(record), []).append(record)
    rows: list[dict[str, Any]] = []
    for key in sorted(groups):
        track, surface, model, condition = key
        summary = scoring.summarize(groups[key])
        row: dict[str, Any] = {
            "track": track,
            "surface": surface,
            "model": model,
            "condition": condition,
            "n_records": summary["n_records"],
            "n_completed": summary["n_completed"],
            "n_failed": summary["n_failed"],
            "failures": summary["failures"],
        }
        for name, value in summary["all"].items():
            row[f"all.{name}"] = value
        for name, value in summary["completed"].items():
            row[f"completed.{name}"] = value
        row.update(_quality_stats(groups[key]))
        rows.append(row)
    return rows


def _read_manifest(run_dir: Path) -> dict[str, Any] | None:
    path = Path(run_dir) / "manifest.json"
    if not path.is_file():
        return None
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except ValueError:
        return None
    return data if isinstance(data, dict) else None


def write_summary(
    run_dir: Path,
    records: Sequence[Mapping[str, Any]],
    *,
    manifest: Mapping[str, Any] | None = None,
) -> list[dict[str, Any]]:
    rows = summarize_records(records)
    if manifest is None:
        manifest = _read_manifest(run_dir)
    columns = [
        "track",
        "surface",
        "model",
        "condition",
        "n_records",
        "n_completed",
        "n_failed",
        "all.esci_repo_ndcg",
        "all.esci_challenge_ndcg",
        "all.esci_repo_ndcg@10",
        "all.esci_challenge_ndcg@10",
        "all.precision@10",
        "all.recall@10",
        "all.exact@1",
        "all.complete_ranking",
        "all.unjudged_rate",
        "all.fabricated_id_rate",
        "all.duplicate_id_rate",
        "completed.esci_repo_ndcg",
        "completed.esci_challenge_ndcg",
        # 以下は追加区分（既存列は変えない）
        "all.judged_only.esci_repo_ndcg",
        "all.judged_only.esci_challenge_ndcg",
        "duration_ms_mean",
        "duration_ms_p50",
        "duration_ms_p95",
        "cost_usd_total",
        "cost_per_query",
        "ranked_count_mean",
        "ranked_count_median",
        "ranked_count_zero_rate",
        "first_search_n",
        "first_search_ndcg",
    ]
    csv_lines = [",".join(columns)]
    for row in rows:
        values: list[str] = []
        for column in columns:
            value = row.get(column)
            if isinstance(value, float):
                digits = 6 if column in ("cost_usd_total", "cost_per_query") else 4
                values.append(f"{value:.{digits}f}")
            elif value is None:
                values.append("")
            else:
                values.append(str(value).replace(",", ";"))
        csv_lines.append(",".join(values))
    (run_dir / "summary.csv").write_text("\n".join(csv_lines) + "\n", encoding="utf-8")
    (run_dir / "summary.md").write_text(
        render_summary_markdown(rows, manifest=manifest), encoding="utf-8"
    )
    (run_dir / "summary.json").write_text(
        json.dumps(rows, ensure_ascii=False, indent=2, sort_keys=True) + "\n", encoding="utf-8"
    )
    return rows


def _fmt(value: Any, digits: int = 4) -> str:
    if value is None:
        return "-"
    if isinstance(value, float):
        return f"{value:.{digits}f}"
    return str(value)


def render_summary_markdown(
    rows: Sequence[Mapping[str, Any]],
    manifest: Mapping[str, Any] | None = None,
) -> str:
    lines = [
        "| track | surface | model | condition | n | 失敗 | ESCI repo nDCG | ESCI challenge nDCG | nDCG@10 (repo) | P@10 | R@10 | Exact@1 | 完全順位 | 未判定率 | 架空ID率 |",
        "| --- | --- | --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |",
    ]
    for row in rows:
        lines.append(
            "| "
            + " | ".join(
                [
                    _fmt(row.get("track")),
                    _fmt(row.get("surface")),
                    _fmt(row.get("model")),
                    _fmt(row.get("condition")),
                    _fmt(row.get("n_records")),
                    _fmt(row.get("n_failed")),
                    _fmt(row.get("all.esci_repo_ndcg")),
                    _fmt(row.get("all.esci_challenge_ndcg")),
                    _fmt(row.get("all.esci_repo_ndcg@10")),
                    _fmt(row.get("all.precision@10")),
                    _fmt(row.get("all.recall@10")),
                    _fmt(row.get("all.exact@1")),
                    _fmt(row.get("all.complete_ranking")),
                    _fmt(row.get("all.unjudged_rate")),
                    _fmt(row.get("all.fabricated_id_rate")),
                ]
            )
            + " |"
        )
    if not rows:
        lines.append("| - | - | - | - | 0 | 0 | - | - | - | - | - | - | - | - | - |")
    lines.append("")
    lines.append(
        "- `all.*` は失敗（タイムアウト・API 障害・パース失敗）を 0 として全クエリを分母に含めた値。"
    )
    lines.append("- `esci_repo_ndcg` は固定 commit のコード準拠（E=1,C=0.1,S=0.01,I=0）、`esci_challenge_ndcg` は KDD Cup 方式（E=1,S=0.1,C=0.01,I=0）。")
    lines.append("- `completed.*` は失敗を除いた平均（`summary.json` にあり）。")
    lines.append("")
    lines.append("### 追加指標（判定済みのみ nDCG・遅延・費用・抽出件数・初回検索）")
    lines.append("")
    lines.append(
        "| track | surface | model | condition | judged-only repo nDCG | judged-only challenge nDCG "
        "| 所要 平均 ms | 所要 p50 ms | 所要 p95 ms | 費用合計 $ | 費用/件 $ "
        "| 抽出件数 平均 | 抽出件数 中央 | 抽出 0件率 | 初回検索 nDCG | 初回検索 n |"
    )
    lines.append(
        "| --- | --- | --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: "
        "| ---: | ---: | ---: | ---: | ---: |"
    )
    for row in rows:
        lines.append(
            "| "
            + " | ".join(
                [
                    _fmt(row.get("track")),
                    _fmt(row.get("surface")),
                    _fmt(row.get("model")),
                    _fmt(row.get("condition")),
                    _fmt(row.get("all.judged_only.esci_repo_ndcg")),
                    _fmt(row.get("all.judged_only.esci_challenge_ndcg")),
                    _fmt(row.get("duration_ms_mean"), digits=1),
                    _fmt(row.get("duration_ms_p50"), digits=1),
                    _fmt(row.get("duration_ms_p95"), digits=1),
                    _fmt(row.get("cost_usd_total"), digits=6),
                    _fmt(row.get("cost_per_query"), digits=6),
                    _fmt(row.get("ranked_count_mean"), digits=2),
                    _fmt(row.get("ranked_count_median"), digits=2),
                    _fmt(row.get("ranked_count_zero_rate")),
                    _fmt(row.get("first_search_ndcg")),
                    _fmt(row.get("first_search_n")),
                ]
            )
            + " |"
        )
    if not rows:
        lines.append("| - | - | - | - | - | - | - | - | - | - | - | - | - | - | - | - |")
    lines.append("")
    lines.append(
        "- `all.judged_only.*` は qrels にある商品だけを順位に残して再採点した nDCG"
        "（未判定・架空 ID を順位から除く）。`all.esci_*_ndcg`（全カタログ採点）とは"
        "分母と順位スロットの扱いが違うので、両方を並べて読む。"
    )
    lines.append(
        "- `duration_ms_*` / `cost_usd_*` は全レコード（失敗を含む）を分母にする。"
        "所要時間は失敗時の打ち切り時間を含み、費用は LLM を呼ばなかった失敗で 0。"
    )
    lines.append(
        "- `ranked_count_*` は各レコードの `ranked_product_ids` の件数（LLM が列挙した件数）。"
        "失敗・空回答は 0 件として含む。`records.jsonl` の `n_ranked` から再集計できる。"
    )
    lines.append(
        "- `first_search_*` は `mcp+llm` の最初に成功した `search_products` の結果順位での"
        " repo nDCG。初回 0 件・ツール未使用・他面は null で分母から除き、"
        "`first_search_n`（計測できたレコード数）を分母にする（`all.*` の分母とは別）。"
    )
    catalog = manifest.get("catalog") if isinstance(manifest, Mapping) else None
    if isinstance(catalog, Mapping) and catalog.get("count") is not None:
        lines.append(
            "- カタログ: EC-CUBE 投入商品数 "
            f"{_fmt(catalog.get('ec_products'), digits=0)} / クエリ候補 "
            f"{_fmt(catalog.get('count'), digits=0)} / 採点候補 "
            f"{_fmt(catalog.get('scoring_candidates'), digits=0)}"
            f"（S4 / S3-lite の前提: {S4_FULL_CATALOG_COUNT} 件）"
        )
        for warning in catalog.get("warnings") or []:
            lines.append(f"- **カタログ警告**: {warning}")
    return "\n".join(lines) + "\n"


def load_records(run_dir: Path) -> list[dict[str, Any]]:
    path = Path(run_dir) / "records.jsonl"
    records: list[dict[str, Any]] = []
    if not path.is_file():
        return records
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line:
            continue
        records.append(json.loads(line))
    return records


# ---------------------------------------------------------------------------
#  CLI
# ---------------------------------------------------------------------------


def _parse_args(argv: Sequence[str] | None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="ESCI ベンチマークのランナー")
    sub = parser.add_subparsers(dest="command", required=True)

    run_p = sub.add_parser("run", help="1 surface を実行する")
    run_p.add_argument("--surface", required=True, choices=sorted(SURFACE_META))
    run_p.add_argument("--split", default="test", choices=list(dataset.SPLITS))
    run_p.add_argument("--model", default="openai/gpt-4o")
    run_p.add_argument("--condition", default="title-only", choices=["title-only", "title+full"])
    run_p.add_argument("--trials", type=int, default=1)
    run_p.add_argument("--seed", type=int, default=dataset.DEFAULT_SEED)
    run_p.add_argument("--queries", type=int, default=None, help="先頭ではなく seed で抽出する件数")
    run_p.add_argument("--query-ids", nargs="*", default=[])
    run_p.add_argument("--temperature", type=float, default=DEFAULT_TEMPERATURE)
    run_p.add_argument("--max-tokens", type=int, default=DEFAULT_MAX_TOKENS)
    run_p.add_argument("--max-tool-calls", type=int, default=DEFAULT_MAX_TOOL_CALLS)
    run_p.add_argument(
        "--max-tool-result-chars",
        type=int,
        default=DEFAULT_MAX_TOOL_RESULT_CHARS,
        help="MCP ツール結果を LLM に渡す上限文字数（0=無制限、既定）。正なら有効な JSON のまま切り詰める",
    )
    run_p.add_argument("--reasoning-effort", default=DEFAULT_REASONING_EFFORT)
    run_p.add_argument("--concurrency", type=int, default=1)
    run_p.add_argument("--budget-usd", type=float, default=None)
    run_p.add_argument("--mcp-rate-per-minute", type=int, default=540)
    run_p.add_argument("--top-k", type=int, default=10)
    run_p.add_argument("--run-dir", default=None)
    run_p.add_argument("--data-dir", default=None)
    run_p.add_argument("--no-seed-fixtures", action="store_true")
    run_p.add_argument("--no-names", action="store_true")
    run_p.add_argument("--offline", action="store_true", help="LLM/MCP クライアントを作らない")
    run_p.add_argument("--append", action="store_true", help="既存 records.jsonl に追記（同じキーは上書き）")

    rep_p = sub.add_parser("report", help="records.jsonl から summary を作り直す")
    rep_p.add_argument("--run-dir", required=True)
    return parser.parse_args(argv)


def _mcp_credentials(index: int) -> tuple[str, str]:
    """MCP の OAuth ログインに使う会員。0 番は τ-bench と同じ会員。"""
    data = json.loads(
        (Path(__file__).resolve().parent.parent / "eccube" / "fixtures" / "fixtures.json")
        .read_text(encoding="utf-8")
    )
    base = data.get("customer") or {}
    email = base.get("email", "")
    password = base.get("password", "")
    if index <= 0:
        return email, password
    return f"bench-buyer{index}@example.com", password


def _connect_mcp(base_url: str, customer_index: int = 0) -> Any:
    from eccube.mcp_client import McpClient

    email, password = _mcp_credentials(customer_index)
    client = McpClient(base_url=base_url, email=email, password=password)
    if not client.authenticate():
        raise RuntimeError(f"MCP auth failed (customer {customer_index}): {client.last_error}")
    client.handshake()
    return client


def _build_context(config: RunConfig, *, offline: bool) -> RunContext:
    context = RunContext()
    meta = SURFACE_META[config.surface]
    if meta["kind"] in ("llm", "llm-tools") and not offline:
        context.llm = LitellmClient()
    if meta["kind"] in ("ec-cube", "llm-tools") and not offline:
        env = esci_fixtures.EsciEccubeEnv()
        context.env = env
        limiter = _Limiter(config.mcp_rate_per_minute)
        context.mcp_limiter = limiter
        probe: Any = None
        tools: list[dict[str, Any]] = []
        last_error: Any = None
        # MCP はレート制限（600/分・IP）で tools/list が [] を返すことがある。
        # 空のまま進むと「ツールなしの LLM」を測ってしまうので、取れるまで待つ。
        for _attempt in range(8):
            try:
                probe = _connect_mcp(env.base_url)
                tools = probe.list_tools()
                if tools:
                    break
                last_error = getattr(probe, "last_error", None)
            except Exception as exc:  # 認証・ハンドシェイクもレート制限されうる
                probe = None
                last_error = exc
            time.sleep(10)
        if not tools or probe is None:
            raise SystemExit(f"MCP の tools/list を取得できません: {last_error}")
        context.mcp_tools = tools
        if config.concurrency <= 1:
            context.mcp_client = _PacedMcpClient(probe, limiter)
        else:
            counter = itertools.count(1)
            context.mcp_factory = lambda base_url=env.base_url: _PacedMcpClient(
                _connect_mcp(base_url, next(counter) % esci_fixtures.ESCI_MCP_CUSTOMERS),
                limiter,
            )
            context.mcp_client = None
    if meta["kind"] == "chat" and not offline:
        try:
            context.chat_provider_model = esci_fixtures.parse_chat_model(config.model)
        except ValueError as exc:
            raise SystemExit(str(exc)) from exc
        try:
            from eccube.chat_client import ChatClient

            env = esci_fixtures.EsciEccubeEnv()
            context.env = env
            context.chat_client = ChatClient(base_url=env.base_url)
        except Exception as exc:
            raise SystemExit(f"チャットクライアントを用意できません: {exc}") from exc
    if meta["track"] == "B" and context.env is None:
        context.env = esci_fixtures.EsciEccubeEnv()
    return context


def main(argv: Sequence[str] | None = None) -> int:
    args = _parse_args(argv)
    if args.command == "report":
        run_dir = Path(args.run_dir)
        records = load_records(run_dir)
        rows = write_summary(run_dir, records)
        print(render_summary_markdown(rows))
        return 0

    config = RunConfig(
        surface=args.surface,
        split=args.split,
        model=args.model,
        condition=args.condition,
        trials=args.trials,
        seed=args.seed,
        queries=args.queries,
        query_ids=list(args.query_ids),
        temperature=args.temperature,
        max_tokens=args.max_tokens,
        max_tool_calls=args.max_tool_calls,
        max_tool_result_chars=args.max_tool_result_chars,
        reasoning_effort=args.reasoning_effort or None,
        concurrency=args.concurrency,
        budget_usd=args.budget_usd,
        mcp_rate_per_minute=args.mcp_rate_per_minute,
        top_k=args.top_k,
        data_dir=args.data_dir,
        run_dir=args.run_dir,
        seed_fixtures=not args.no_seed_fixtures,
        allow_names=not args.no_names,
        append=args.append,
    )
    context = _build_context(config, offline=args.offline)
    result = run(config, context=context)
    print(f"run_dir: {result['run_dir']}")
    print(render_summary_markdown(result["summary"]))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
