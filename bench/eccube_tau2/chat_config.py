"""Web チャット面のモデル設定と検証（S-08）。

チャット面の推論は PHP 側が行うため、エージェントのモデルは
`plg_ai_chat_assistant_config` の `provider` / `model` 列で決まる。
（MCP 面は litellm にモデル名を直接渡すので関係ない。）

ここでやること:

1. `Resource/config/ai_models.json` を正として `--model` の `provider/model-id` を検証する。
   製品側（`AiModelRegistry::isValidModel`）も同じ一覧で弾くので、無効なモデルは
   試行を始める前に落とす。
2. ベースライン復元後に config の 1 行（`ConfigRepository::get()` が読む最初の行）を
   書き換え、書き戻しを読んで一致を確認する（`reset.restore()` はベースラインの
   `openai` / `gpt-4o` に戻すので、順序は必ず restore → apply）。
3. 試行中の `plg_ai_chat_assistant_log` を集計し、実際に使われた provider/model と
   トークン合計（`token_input` / `token_output`）を記録用に返す。

DB アクセスは `bench/eccube/state.py` の `run_sql_json` / `execute_sql` を使う
（コンテナ内 sqlite3）。
"""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any

from eccube import state as bench_state

REPO_ROOT = Path(__file__).resolve().parents[2]
AI_MODELS_FILE = REPO_ROOT / "Resource" / "config" / "ai_models.json"


class UnknownChatModelError(ValueError):
    """`ai_models.json` に無い provider / model が指定された。"""


def load_models(path: Path | None = None) -> dict[str, dict[str, Any]]:
    """`ai_models.json` の `providers` を返す。"""
    source = Path(path) if path is not None else AI_MODELS_FILE
    data = json.loads(source.read_text(encoding="utf-8"))
    providers = data.get("providers") if isinstance(data, dict) else None
    if not isinstance(providers, dict):
        raise ValueError(f"{source} must contain a providers object")
    return providers


def parse_model_spec(model: str, *, config_path: Path | None = None) -> tuple[str, str]:
    """litellm 形式の `provider/model-id` をチャット面の (provider, model) にする。

    `openai/gpt-4o` → (`openai`, `gpt-4o`)。`ai_models.json` に無いプロバイダ・
    モデルは `UnknownChatModelError`（ValueError のサブクラス）で拒否する。
    """
    if not isinstance(model, str) or "/" not in model:
        raise UnknownChatModelError(
            f"chat surface requires --model in provider/model-id form (e.g. openai/gpt-4o), got {model!r}"
        )
    provider, model_id = (part.strip() for part in model.split("/", 1))
    if not provider or not model_id:
        raise UnknownChatModelError(
            f"chat surface requires --model in provider/model-id form, got {model!r}"
        )

    providers = load_models(config_path)
    if provider not in providers:
        raise UnknownChatModelError(
            f"provider {provider!r} is not in ai_models.json; available providers: {sorted(providers)}"
        )
    models = providers[provider].get("models") or []
    valid_ids = [str(item.get("id")) for item in models if isinstance(item, dict)]
    if model_id not in valid_ids:
        raise UnknownChatModelError(
            f"model {model_id!r} is not available for provider {provider!r} in ai_models.json; "
            f"available models: {valid_ids}"
        )
    return provider, model_id


def _sql_literal(value: str) -> str:
    return "'" + value.replace("'", "''") + "'"


def read_chat_config() -> dict[str, str] | None:
    """`plg_ai_chat_assistant_config` の最初の 1 行（製品が読む行）を返す。"""
    rows = bench_state.run_sql_json(
        "SELECT provider, model FROM plg_ai_chat_assistant_config ORDER BY id ASC LIMIT 1"
    )
    if not rows:
        return None
    row = rows[0]
    return {"provider": str(row.get("provider") or ""), "model": str(row.get("model") or "")}


def set_chat_model(
    provider: str,
    model_id: str,
    *,
    verify: bool = True,
) -> dict[str, str]:
    """config の 1 行を書き換え、書き戻しを読んで確認する。

    `ConfigRepository::get()` は `findOneBy([], ['id' => 'ASC'])` なので、
    更新対象は最初の行に合わせる。戻り値は書き込み後に読んだ
    `{"provider": ..., "model": ...}`。
    """
    sql = (
        "UPDATE plg_ai_chat_assistant_config "
        f"SET provider = {_sql_literal(provider)}, model = {_sql_literal(model_id)} "
        "WHERE id = (SELECT id FROM plg_ai_chat_assistant_config ORDER BY id ASC LIMIT 1)"
    )
    bench_state.execute_sql(sql)
    actual = read_chat_config()
    if verify and actual != {"provider": provider, "model": model_id}:
        raise RuntimeError(
            "failed to apply chat model config: "
            f"expected provider={provider!r} model={model_id!r}, read back {actual!r}"
        )
    return actual or {"provider": provider, "model": model_id}


def summarize_chat_logs(session_id: str | None = None) -> dict[str, Any]:
    """`plg_ai_chat_assistant_log` を provider/model ごとに集計する。

    `session_id` を渡すとその試行の行だけを見る。DB はベースライン復元で
    空に戻るが、セッションで絞ることで他のログが混ざっても影響を受けない。
    戻り値:

    - `log_rows`: 行数（API 呼び出し回数）
    - `provider_models`: `[{provider, model, calls, token_input_total, token_output_total}, ...]`
    - `token_input_total` / `token_output_total`: 全行の合計
    """
    where = ""
    if session_id:
        where = f" WHERE session_id = {_sql_literal(session_id)}"
    rows = bench_state.run_sql_json(
        "SELECT provider, model, COUNT(*) AS calls, "
        "COALESCE(SUM(token_input), 0) AS token_input_total, "
        "COALESCE(SUM(token_output), 0) AS token_output_total "
        f"FROM plg_ai_chat_assistant_log{where} GROUP BY provider, model ORDER BY provider, model"
    )
    entries = [
        {
            "provider": str(row.get("provider") or ""),
            "model": str(row.get("model") or ""),
            "calls": int(row.get("calls") or 0),
            "token_input_total": int(row.get("token_input_total") or 0),
            "token_output_total": int(row.get("token_output_total") or 0),
        }
        for row in rows
    ]
    return {
        "log_rows": sum(entry["calls"] for entry in entries),
        "provider_models": entries,
        "token_input_total": sum(entry["token_input_total"] for entry in entries),
        "token_output_total": sum(entry["token_output_total"] for entry in entries),
    }


def log_matches_expected(
    summary: dict[str, Any], provider: str, model_id: str
) -> bool | None:
    """ログの provider/model が期待どおりか。行が無ければ None（未確認）。"""
    entries = summary.get("provider_models") or []
    if not entries:
        return None
    return all(
        entry.get("provider") == provider and entry.get("model") == model_id
        for entry in entries
    )
