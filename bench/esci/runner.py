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
import json
import os
import re
import sys
import time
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
    "openai/gpt-4o": (2.5, 10.0),
    "anthropic/claude-sonnet-5": (3.0, 15.0),
    "gemini/gemini-3.6-flash": (0.3, 2.5),
}

DEFAULT_MAX_TOKENS = 1200
DEFAULT_MAX_TOOL_CALLS = 8
DEFAULT_TEMPERATURE = 0.0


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
    ) -> LlmResponse:
        raise NotImplementedError


class LitellmClient(LlmClient):
    """litellm 経由の実 LLM 呼び出し（API キーは環境変数）。"""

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
    ) -> LlmResponse:
        try:
            import litellm
        except Exception as exc:  # pragma: no cover - 依存なし
            return LlmResponse(failure_reason=f"llm_import_error: {exc}")

        # プロバイダ側が `seed` や `temperature` を拒否するモデルがある
        # （実測: anthropic/claude-sonnet-5 と gemini/gemini-3.6-flash は
        # seed を拒否して UnsupportedParamsError になる）。未対応パラメータは
        # litellm に落とさせる。seed は対応している openai/* にだけ渡す。
        litellm.drop_params = True

        kwargs: dict[str, Any] = {
            "model": model,
            "messages": messages,
            "temperature": temperature,
            "max_tokens": max_tokens,
            "timeout": timeout,
        }
        if seed is not None and model.startswith("openai/"):
            kwargs["seed"] = seed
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


def _code_pattern(locale: str = dataset.LOCALE) -> re.Pattern[str]:
    return re.compile(re.escape(dataset.code_prefix(locale)) + r"([A-Za-z0-9][A-Za-z0-9._\-]*)")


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
    for product_id in set(str(pid) for pid in known_ids):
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


def extract_name_matches(text: str, names: Mapping[str, str]) -> list[str]:
    """商品名の部分一致から product_id を出現順に抽出する（チャット面の補助）。"""
    if not text or not names:
        return []
    normalized = text.lower()
    hits: list[tuple[int, str]] = []
    for name, product_id in names.items():
        if not name:
            continue
        position = normalized.find(name.lower())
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
    known = set(known_ids) if known_ids is not None else None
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
    env: esci_fixtures.EsciEccubeEnv | None = None
    ec_id_map: dict[int, str] | None = None
    fixture_meta: dict[str, Any] | None = None
    catalog_names: dict[str, str] | None = None


def default_run_dir(config: RunConfig) -> Path:
    root = esci_download.data_dir()
    stamp = datetime.now().strftime("%Y%m%d-%H%M%S")
    model_slug = config.model.replace("/", "-") if config.model else "none"
    return root / "runs" / f"{stamp}-{config.surface}-{model_slug}"


def make_record(
    *,
    config: RunConfig,
    query_record: dataset.QueryRecord,
    trial: int,
    ranked_ids: Sequence[str],
    candidate_ids: Sequence[str],
    failure_reason: str | None,
    tool_calls: int,
    tool_names: Sequence[str],
    input_tokens: int,
    output_tokens: int,
    cost_usd: float,
    duration_ms: int,
    strategy: str,
) -> dict[str, Any]:
    qrels = query_record.qrels()
    result = scoring.score_query(
        ranked_ids,
        qrels,
        candidate_ids=candidate_ids,
        failure_reason=failure_reason,
    )
    meta = SURFACE_META.get(config.surface, {"track": "?", "kind": "?"})
    return {
        "query_id": query_record.query_id,
        "trial": trial,
        "surface": config.surface,
        "model": config.model if meta["kind"] in ("llm", "llm-tools", "chat") else "",
        "track": meta["track"],
        "condition": config.condition,
        "ground_truth": qrels,
        "ranked_product_ids": list(ranked_ids),
        "ranked_product_codes": [dataset.product_code(pid, config.locale) for pid in ranked_ids],
        "failure_reason": failure_reason,
        "parse_strategy": strategy,
        "tool_calls": tool_calls,
        "tool_call_names": list(tool_names),
        "tokens": {"input": input_tokens, "output": output_tokens},
        "cost_usd": round(float(cost_usd), 6),
        "duration_ms": duration_ms,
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
) -> tuple[list[str], str, str | None]:
    if config.surface == "random":
        return baselines.random_ranking(query_record.query_id, order, seed=config.seed), "random", None
    if config.surface in ("bm25-title", "bm25-full"):
        full = config.surface == "bm25-full"
        texts = {
            pid: (query_record.candidates[pid].full_text() if full else query_record.candidates[pid].title)
            for pid in order
        }
        ranked = baselines.bm25_ranking(query_record.query, list(order), texts)
        return ranked, config.surface, None
    raise ValueError(f"unknown baseline surface: {config.surface}")


def _llm_candidates_surface(
    config: RunConfig,
    query_record: dataset.QueryRecord,
    order: Sequence[str],
    context: RunContext,
    raw_logs: list[dict[str, Any]],
) -> tuple[list[str], str, str | None, int, list[str], int, int, float]:
    if context.llm is None:
        return [], "none", "no_llm_client", 0, [], 0, 0, 0.0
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
    )
    raw_logs.append(
        {
            "query_id": query_record.query_id,
            "surface": config.surface,
            "messages": messages,
            "response": response.raw or {"text": response.text},
            "failure_reason": response.failure_reason,
        }
    )
    if response.failure_reason:
        return (
            [],
            "none",
            response.failure_reason,
            len(response.tool_calls),
            [call.get("name", "") for call in response.tool_calls],
            response.input_tokens,
            response.output_tokens,
            response.cost_usd,
        )
    ranked, strategy = extract_ranked_ids(
        response.text,
        locale=config.locale,
        known_ids=order,
    )
    if ranked:
        failure = None
    else:
        failure = "empty_output" if not (response.text or "").strip() else "empty_ranking"
    return (
        ranked,
        strategy,
        failure,
        len(response.tool_calls),
        [call.get("name", "") for call in response.tool_calls],
        response.input_tokens,
        response.output_tokens,
        response.cost_usd,
    )


def mcp_tools_for_litellm(mcp_tools: Sequence[Mapping[str, Any]]) -> list[dict[str, Any]]:
    """MCP の tool 定義を OpenAI function 形式にする（catalog 系のみ）。"""
    allowed = {
        "search_products",
        "get_product_detail",
        "get_stock",
        "get_categories",
        "get_category_products",
        "get_tags",
        "search_by_tag",
    }
    converted: list[dict[str, Any]] = []
    for tool in mcp_tools:
        name = str(tool.get("name", ""))
        if name not in allowed:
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


def _ec_cube_standard_surface(
    config: RunConfig,
    query_record: dataset.QueryRecord,
    context: RunContext,
) -> tuple[list[str], str, str | None, int, list[str]]:
    if context.mcp_client is None or context.ec_id_map is None:
        return [], "none", "no_mcp_client", 0, []
    result = context.mcp_client.call_tool(
        "search_products",
        {"keyword": query_record.query, "limit": config.top_k},
    )
    if isinstance(result, Mapping) and result.get("error"):
        return [], "none", f"mcp_error: {result.get('error')}", 1, ["search_products"]
    ids, unknown = _rows_to_product_ids(result, context.ec_id_map)
    return ids, "search_products", None, 1, ["search_products"]


def _mcp_llm_surface(
    config: RunConfig,
    query_record: dataset.QueryRecord,
    context: RunContext,
    raw_logs: list[dict[str, Any]],
) -> tuple[list[str], str, str | None, int, list[str], int, int, float]:
    if context.llm is None or context.mcp_client is None or context.mcp_tools is None:
        return [], "none", "no_mcp_client", 0, [], 0, 0, 0.0
    tools = mcp_tools_for_litellm(context.mcp_tools)
    messages: list[dict[str, Any]] = list(build_tools_prompt(query_record.query))
    tool_names: list[str] = []
    input_tokens = 0
    output_tokens = 0
    cost = 0.0
    tool_calls = 0
    fail: str | None = None
    text = ""
    for _step in range(max(1, config.max_tool_calls) + 1):
        response = context.llm.complete(
            messages,
            model=config.model,
            temperature=config.temperature,
            max_tokens=config.max_tokens,
            seed=config.seed,
            tools=tools,
        )
        input_tokens += response.input_tokens
        output_tokens += response.output_tokens
        cost += response.cost_usd
        raw_logs.append(
            {
                "query_id": query_record.query_id,
                "surface": config.surface,
                "messages": messages,
                "response": response.raw or {"text": response.text},
                "failure_reason": response.failure_reason,
            }
        )
        if response.failure_reason:
            fail = response.failure_reason
            break
        if response.tool_calls:
            messages.append(
                {
                    "role": "assistant",
                    "content": response.text or "",
                    "tool_calls": [
                        {
                            "id": call.get("id") or f"call_{tool_calls + index}",
                            "type": "function",
                            "function": {
                                "name": call.get("name", ""),
                                "arguments": json.dumps(call.get("arguments") or {}, ensure_ascii=False),
                            },
                        }
                        for index, call in enumerate(response.tool_calls)
                    ],
                }
            )
            for call in response.tool_calls:
                name = str(call.get("name", ""))
                tool_calls += 1
                tool_names.append(name)
                result = context.mcp_client.call_tool(name, call.get("arguments") or {})
                messages.append(
                    {
                        "role": "tool",
                        "tool_call_id": call.get("id") or f"call_{tool_calls}",
                        "content": json.dumps(result, ensure_ascii=False)[:4000],
                    }
                )
                if tool_calls >= config.max_tool_calls:
                    break
            if tool_calls >= config.max_tool_calls:
                break
            continue
        text = response.text or ""
        break

    if fail is None and not text:
        fail = "empty_output"
    if fail is not None:
        return [], "none", fail, tool_calls, tool_names, input_tokens, output_tokens, cost
    names = _name_map(query_record, context, config) if config.allow_names else None
    known = _known_product_ids(context, query_record)
    ranked, strategy = extract_ranked_ids(
        text,
        locale=config.locale,
        allow_names=config.allow_names,
        names=names,
        ec_id_map=context.ec_id_map,
        known_ids=known,
    )
    if not ranked:
        return [], "none", "empty_ranking", tool_calls, tool_names, input_tokens, output_tokens, cost
    return ranked, strategy, None, tool_calls, tool_names, input_tokens, output_tokens, cost


def _chat_llm_surface(
    config: RunConfig,
    query_record: dataset.QueryRecord,
    context: RunContext,
    raw_logs: list[dict[str, Any]],
) -> tuple[list[str], str, str | None]:
    if context.chat_client is None:
        return [], "none", "no_chat_client"
    prompt = build_chat_prompt(query_record.query, locale=config.locale)
    try:
        payload = context.chat_client.chat(prompt, _uuid4())
    except Exception as exc:  # ChatApiError を含む
        raw_logs.append(
            {
                "query_id": query_record.query_id,
                "surface": config.surface,
                "messages": [{"role": "user", "content": prompt}],
                "failure_reason": f"chat_error: {type(exc).__name__}: {exc}",
            }
        )
        return [], "none", f"chat_error: {type(exc).__name__}: {exc}"
    reply = str(payload.get("reply") or "") if isinstance(payload, Mapping) else ""
    raw_logs.append(
        {
            "query_id": query_record.query_id,
            "surface": config.surface,
            "messages": [{"role": "user", "content": prompt}],
            "response": payload if isinstance(payload, Mapping) else {"reply": reply},
            "failure_reason": None,
        }
    )
    names = _name_map(query_record, context, config) if config.allow_names else None
    ranked, strategy = extract_ranked_ids(
        reply,
        locale=config.locale,
        allow_names=config.allow_names,
        names=names,
        ec_id_map=context.ec_id_map,
        known_ids=_known_product_ids(context, query_record),
    )
    if not ranked:
        reason = "empty_output" if not reply.strip() else "empty_ranking"
        return [], "none", reason
    return ranked, strategy, None


def _uuid4() -> str:
    import uuid

    return str(uuid.uuid4())


def _name_map(
    query_record: dataset.QueryRecord,
    context: RunContext,
    config: RunConfig,
) -> dict[str, str]:
    """商品名 → product_id。クエリの候補（Track A/B とも）から作る。"""
    if context.catalog_names:
        return dict(context.catalog_names)
    names: dict[str, str] = {}
    for pid, candidate in query_record.candidates.items():
        if candidate.title:
            names[candidate.title] = pid
    return names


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


def run(
    config: RunConfig,
    *,
    context: RunContext | None = None,
    write_manifest: bool = True,
) -> dict[str, Any]:
    """設定に従って 1 surface を実行し、run ディレクトリと集計を返す。"""
    if config.surface not in SURFACE_META:
        raise ValueError(f"unknown surface: {config.surface} (known: {sorted(SURFACE_META)})")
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
    if track == "B":
        fixture, product_map = esci_fixtures.build_fixture(queries, query_ids, locale=config.locale)
        fixture_path = run_dir / "esci_fixture.json"
        fixture_meta = esci_fixtures.write_fixture(fixture, fixture_path)
        context.fixture_meta = fixture_meta
        catalog_ids = sorted(
            pid for qid in query_ids for pid in queries[qid].candidates
        )
        catalog_ids = sorted(set(catalog_ids))
        if config.seed_fixtures and context.env is not None:
            context.env.seed(fixture_path)
            context.env.snapshot()
            ec_map = context.env.product_id_map()
            code_to_id = ec_map
            context.ec_id_map = {
                ec_id: dataset.product_id_from_code(code, config.locale)
                for code, ec_id in code_to_id.items()
            }
            context.fixture_meta["ec_products"] = len(ec_map)
        if context.catalog_names is None:
            names: dict[str, str] = {}
            for qid in query_ids:
                for pid, candidate in queries[qid].candidates.items():
                    if candidate.title:
                        names.setdefault(candidate.title, pid)
            context.catalog_names = names

    candidate_sets = {
        qid: (
            dataset.assign_candidate_order(qid, queries[qid].candidate_ids(), seed=config.seed)
            if track == "A"
            else list(catalog_ids)
        )
        for qid in query_ids
    }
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
    manifest["product_map"] = {
        pid: dataset.product_code(pid, config.locale)
        for qid in query_ids
        for pid in queries[qid].candidates
    }
    manifest["catalog"] = {
        "count": len(catalog_ids) if track == "B" else None,
        "synthetic": {"price": esci_fixtures.SYNTHETIC_PRICE, "stock": esci_fixtures.SYNTHETIC_STOCK},
        "fixture": context.fixture_meta,
    }
    manifest["scoring"] = {
        "k": scoring.DEFAULT_K,
        "relevant_labels": list(scoring.DEFAULT_RELEVANT_LABELS),
        "schemes": {
            name: {"gains": dict(scheme.gains), "source": scheme.source}
            for name, scheme in scoring.SCHEMES.items()
        },
        "failure_policy": "failure => score 0, included in all-query denominator",
    }
    if write_manifest:
        payload = json.dumps(manifest, ensure_ascii=False, indent=2, sort_keys=True) + "\n"
        (run_dir / "manifest.json").write_text(payload, encoding="utf-8")
        if config.append:
            # --append で複数 surface を 1 ディレクトリにまとめると manifest.json は
            # 最後の 1 回になる。設定を失わないよう surface ごとにも残す。
            slug = (config.model or "none").replace("/", "-")
            per_run = run_dir / "manifests" / f"{config.surface}-{slug}-{config.condition}.json"
            per_run.parent.mkdir(parents=True, exist_ok=True)
            per_run.write_text(payload, encoding="utf-8")

    records_path = run_dir / "records.jsonl"
    existing: list[dict[str, Any]] = []
    if config.append and records_path.is_file():
        existing = load_records(run_dir)
    records: list[dict[str, Any]] = []
    with records_path.open("w", encoding="utf-8") as handle:
        for query_id in query_ids:
            query_record = queries[query_id]
            order = candidate_sets[query_id]
            for trial in range(config.trials):
                started = time.perf_counter()
                raw_logs: list[dict[str, Any]] = []
                tool_calls = 0
                tool_names: list[str] = []
                input_tokens = 0
                output_tokens = 0
                cost = 0.0
                strategy = ""
                failure: str | None = None
                ranked: list[str] = []

                if meta["kind"] == "baseline":
                    ranked, strategy, failure = _baseline_surface(config, query_record, order)
                elif config.surface == "llm-candidates":
                    (
                        ranked,
                        strategy,
                        failure,
                        tool_calls,
                        tool_names,
                        input_tokens,
                        output_tokens,
                        cost,
                    ) = _llm_candidates_surface(config, query_record, order, context, raw_logs)
                elif config.surface == "ec-cube-standard":
                    ranked, strategy, failure, tool_calls, tool_names = _ec_cube_standard_surface(
                        config, query_record, context
                    )
                elif config.surface == "mcp+llm":
                    (
                        ranked,
                        strategy,
                        failure,
                        tool_calls,
                        tool_names,
                        input_tokens,
                        output_tokens,
                        cost,
                    ) = _mcp_llm_surface(config, query_record, context, raw_logs)
                elif config.surface == "chat+llm":
                    ranked, strategy, failure = _chat_llm_surface(config, query_record, context, raw_logs)
                else:  # pragma: no cover - SURFACE_META と同期している
                    failure = f"unimplemented_surface: {config.surface}"

                duration_ms = int((time.perf_counter() - started) * 1000)
                candidate_ids = order if track == "A" else catalog_ids
                record = make_record(
                    config=config,
                    query_record=query_record,
                    trial=trial,
                    ranked_ids=ranked,
                    candidate_ids=candidate_ids,
                    failure_reason=failure,
                    tool_calls=tool_calls,
                    tool_names=tool_names,
                    input_tokens=input_tokens,
                    output_tokens=output_tokens,
                    cost_usd=cost,
                    duration_ms=duration_ms,
                    strategy=strategy,
                )
                records.append(record)
                handle.write(json.dumps(record, ensure_ascii=False, sort_keys=True) + "\n")
                handle.flush()
                if raw_logs:
                    slug = (config.model or "none").replace("/", "-")
                    raw_path = (
                        raw_dir
                        / f"{config.surface}-{slug}-{config.condition}-{query_id}.{trial}.json"
                    )
                    raw_path.write_text(
                        json.dumps(raw_logs, ensure_ascii=False, indent=2) + "\n",
                        encoding="utf-8",
                    )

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
            all_records = [
                merged[key]
                for key in sorted(merged, key=lambda k: tuple(str(part) for part in k))
            ]
            handle.seek(0)
            handle.truncate()
            for item in all_records:
                handle.write(json.dumps(item, ensure_ascii=False, sort_keys=True) + "\n")
            records_out = all_records
        else:
            records_out = list(records)

    summary = write_summary(run_dir, records_out)
    return {
        "run_dir": str(run_dir),
        "records": records_out,
        "summary": summary,
        "manifest": manifest,
    }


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
        rows.append(row)
    return rows


def write_summary(run_dir: Path, records: Sequence[Mapping[str, Any]]) -> list[dict[str, Any]]:
    rows = summarize_records(records)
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
    ]
    csv_lines = [",".join(columns)]
    for row in rows:
        values: list[str] = []
        for column in columns:
            value = row.get(column)
            if isinstance(value, float):
                values.append(f"{value:.4f}")
            elif value is None:
                values.append("")
            else:
                values.append(str(value).replace(",", ";"))
        csv_lines.append(",".join(values))
    (run_dir / "summary.csv").write_text("\n".join(csv_lines) + "\n", encoding="utf-8")
    (run_dir / "summary.md").write_text(render_summary_markdown(rows), encoding="utf-8")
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


def render_summary_markdown(rows: Sequence[Mapping[str, Any]]) -> str:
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


def _build_context(config: RunConfig, *, offline: bool) -> RunContext:
    context = RunContext()
    meta = SURFACE_META[config.surface]
    if meta["kind"] in ("llm", "llm-tools") and not offline:
        context.llm = LitellmClient()
    if meta["kind"] in ("ec-cube", "llm-tools") and not offline:
        try:
            from eccube.mcp_client import McpClient

            env = esci_fixtures.EsciEccubeEnv()
            context.env = env
            client = McpClient(base_url=env.base_url)
            if not client.authenticate():
                raise RuntimeError(f"MCP auth failed: {client.last_error}")
            client.handshake()
            context.mcp_client = client
            context.mcp_tools = client.list_tools()
            if context.env.is_running():
                mapping = context.env.product_id_map()
                context.ec_id_map = {
                    ec_id: dataset.product_id_from_code(code, config.locale)
                    for code, ec_id in mapping.items()
                }
        except Exception as exc:
            raise SystemExit(f"MCP クライアントを用意できません: {exc}") from exc
    if meta["kind"] == "chat" and not offline:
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
