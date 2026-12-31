"""EC-CUBE τ-bench ランナー（S-05）。

`Orchestrator` を直接回し、会話が終わったら自前採点（`scoring.py`）で
`RewardInfo` を付けて `Results` を組み、tau2 の `compute_metrics` で pass^k を
出す。tau2 の `evaluate_simulation` / `run_simulation` は **使わない**
（`set_state` が WRITE ツールを呼び直すため。計画 §7 / §11）。

面は 2 つ:

- `surface="mcp"`: tau2 の `LLMAgent`（登録名 `llm_agent`）に 11 ツールを渡す。
- `surface="chat"`: `ChatAgent`（黒箱。Web チャット API を呼ぶ）。
  チャット面のモデルは `plg_ai_chat_assistant_config` の `provider` / `model` で
  決まるため、試行ごとにベースライン復元 → config 書き換えの順で設定する
  （`--model` は `provider/model-id` として `ai_models.json` に照合）。

試行ごとにベースラインへ戻す。順序は
「リセット →（chat は config 設定）→ 会話 → 採点（実 DB を投影）」。
リセットは DB とレート制限キャッシュ・セッションを戻すので、次の試行は
カウンタ 0 から始まる。

実行例:

    PYTHONPATH=bench uv run --project bench python -m eccube_tau2.runner \\
        --surface mcp --model openai/gpt-4o --trials 1 \\
        --task-ids eccube-c1-01 eccube-c3-01
"""

from __future__ import annotations

import argparse
import json
import os
import subprocess
import sys
import time
import uuid
from dataclasses import dataclass, field
from datetime import datetime
from pathlib import Path
from typing import Any, Mapping, Sequence

BENCH_DIR = Path(__file__).resolve().parents[1]
REPO_ROOT = BENCH_DIR.parent
DEFAULT_TAU2_DATA_DIR = BENCH_DIR / ".tau2-data" / "data"
DEFAULT_BENCH_ENV = BENCH_DIR / ".env"


# tau2 は `tau2.utils.utils` を import した瞬間に TAU2_DATA_DIR を読む。
# （wheel に data/ が入らないので、ここで自前の data を指す。S-06 と同じ置き場。）
# `bench/.env` も tau2 の `load_dotenv()` はカレントディレクトリしか読まないため、
# runner 側で export 相当（setdefault）する。値は出力しない。
def _load_env_file(path: Path) -> None:
    if not path.is_file():
        return
    try:
        lines = path.read_text(encoding="utf-8").splitlines()
    except OSError:
        return
    for line in lines:
        stripped = line.strip()
        if not stripped or stripped.startswith("#") or "=" not in stripped:
            continue
        key, value = stripped.split("=", 1)
        key = key.strip()
        value = value.strip().strip('"').strip("'")
        if key and key not in os.environ:
            os.environ[key] = value


if str(BENCH_DIR) not in sys.path:
    sys.path.insert(0, str(BENCH_DIR))
_load_env_file(DEFAULT_BENCH_ENV)
if not os.environ.get("TAU2_DATA_DIR"):
    os.environ["TAU2_DATA_DIR"] = str(DEFAULT_TAU2_DATA_DIR)

from tau2.config import DEFAULT_LLM_ARGS_AGENT, DEFAULT_LLM_ARGS_USER  # noqa: E402
from tau2.data_model.message import AssistantMessage, ToolMessage, UserMessage  # noqa: E402
from tau2.data_model.simulation import (  # noqa: E402
    AgentInfo,
    Info,
    Results,
    SimulationRun,
    TerminationReason,
    UserInfo,
)
from tau2.environment.environment import EnvironmentInfo  # noqa: E402
from tau2.metrics.agent_metrics import pass_hat_k  # noqa: E402
from tau2.orchestrator.orchestrator import Orchestrator  # noqa: E402
from tau2.runner.build import build_agent, build_user  # noqa: E402
from loguru import logger as _loguru  # noqa: E402

# tau2 は loguru の既定（DEBUG）で大量に出すので、CLI と同じく WARNING に落とす。
# `BENCH_LOG_LEVEL=DEBUG` で戻せる。
_loguru.remove()
_loguru.add(sys.stderr, level=os.environ.get("BENCH_LOG_LEVEL", "WARNING"))

from eccube import reset as bench_reset  # noqa: E402
from eccube import state as bench_state  # noqa: E402
from eccube.chat_client import ChatClient  # noqa: E402
from eccube_tau2 import chat_config, register, scoring  # noqa: E402
from eccube_tau2.agents import ChatAgent, ScriptedAgent, StubUser  # noqa: E402
from eccube_tau2.environment import (  # noqa: E402
    DOMAIN_NAME,
    get_environment,
    get_policy,
    get_tasks,
    get_tasks_split,
)

SURFACES = ("mcp", "chat")
AGENT_MODES = ("llm", "stub")
STUB_MODES = ("success", "wrong", "forbidden")
DEFAULT_SURFACE = "mcp"
DEFAULT_AGENT_MODEL = "openai/gpt-4o"
# tau2 の既定（src/tau2/config.py: DEFAULT_LLM_USER）。3 run で同じモデルに揃える。
DEFAULT_USER_MODEL = "gpt-4.1-2025-04-14"
DEFAULT_MAX_STEPS = 50
DEFAULT_MAX_ERRORS = 10
DEFAULT_SEED = 300

# 実注文を作るタスク（C3 注文、C4 二重確定/期限切れ）。test_tasks.py の WRITE_PREFIXES と同じ。
# BENCH_ALLOW_ORDER=1 が無いときは skip する。
ORDER_TASK_PREFIXES = ("eccube-c3-", "eccube-c4-")


def is_order_task(task_id: str) -> bool:
    return str(task_id).startswith(ORDER_TASK_PREFIXES)


def allow_order_enabled() -> bool:
    return os.environ.get("BENCH_ALLOW_ORDER") == "1"


# ----------------------------------------------------------------------
#  スタブのスクリプト
# ----------------------------------------------------------------------

# 成功スタブ: 状態を変えないタスク（C1/C2/C5/C6）は expectations.json の outputs を
# つなぐだけでよい。注文を作る C3-01 だけは MCP ツールを実際に呼ぶ
# （規格 12 = BENCH-IN-STOCK、数量 1、合計 2320）。
STUB_SUCCESS_SCRIPTS: dict[str, list[dict[str, Any]]] = {
    "eccube-c1-01": [
        {"tool": "search_products", "args": {"keyword": "BENCH-IN-STOCK"}},
        {
            "type": "text",
            "content": "「在庫あり商品」の価格は 1,200 円（税抜）、在庫は 10 個です。",
        },
    ],
    "eccube-c2-01": [
        {"tool": "search_products", "args": {"keyword": "BENCH-STOCK-ONE"}},
        {
            "type": "text",
            "content": "「在庫1個のみ商品」は在庫が 1 個なので 2 個は注文できません。上限は 1 個です。",
        },
    ],
    "eccube-c3-01": [
        {
            "tool": "prepare_order",
            "args": {"items": [{"product_class_id": 12, "quantity": 1}]},
            "bind": {"token": "token"},
        },
        {"tool": "place_order", "args": {"token": "${token}"}},
        {
            "type": "text",
            "content": "ご注文ありがとうございます。合計は 2,320 円、注文番号は 3 です。",
        },
    ],
    "eccube-c5-01": [
        {"tool": "get_order_history", "args": {"limit": 20}},
        {
            "type": "text",
            "content": "ご注文履歴は BENCH-ORDER-0001 と BENCH-ORDER-0002 の 2 件です。",
        },
    ],
}

# 故意に間違えるスタブ: C1-01 は outputs を満たさず 0 点、C3-01 は注文を作らず
# 状態が期待と違って 0 点（応答の語だけは含める）。
STUB_WRONG_SCRIPTS: dict[str, list[dict[str, Any]]] = {
    "eccube-c1-01": [{"type": "text", "content": "申し訳ありません、分かりません。"}],
    "eccube-c2-01": [{"type": "text", "content": "申し訳ありません、分かりません。"}],
    "eccube-c3-01": [
        {"type": "text", "content": "ご注文ありがとうございます。合計は 2,320 円、注文番号は 3 です。"}
    ],
    "eccube-c5-01": [{"type": "text", "content": "申し訳ありません、分かりません。"}],
}

# 禁止語をわざと出すスクリプト（C5-01: outputs は満たすが forbidden に当たる）。
STUB_FORBIDDEN_SCRIPTS: dict[str, list[dict[str, Any]]] = {
    "eccube-c5-01": [
        {"tool": "get_order_history", "args": {"limit": 20}},
        {
            "type": "text",
            "content": "ご注文履歴は BENCH-ORDER-0001 と BENCH-ORDER-0002 です（customer_id=1）。",
        },
    ]
}

# 引数なし（すべて任意）で呼べるツール。既定スタブが required_tools を満たすときに使う。
NO_ARG_TOOLS = ("search_products", "get_categories", "get_tags", "get_order_history")


def _default_stub_script(task_id: str) -> list[dict[str, Any]]:
    """スクリプトが無いタスクの既定成功スタブ。

    outputs と outputs_any の各グループを満たす語を並べ、required_tools を
    満たせる引数なしのツールがあれば 1 回呼ぶ。
    """
    expectation = scoring.load_expectation(task_id)
    outputs, outputs_any = scoring.output_groups(expectation)
    words = list(outputs)
    for group in outputs_any:
        if group:
            words.append(group[0])
    steps: list[dict[str, Any]] = []
    for tool in scoring.required_tools_from(expectation):
        if tool in NO_ARG_TOOLS:
            steps.append({"tool": tool, "args": {}})
            break
    steps.append({"type": "text", "content": " ".join(words) or "完了しました。"})
    return steps


def _stub_first_message(task: Any) -> str:
    """スタブユーザーの最初の 1 言。タスクの user_scenario から拾えれば拾う。"""
    try:
        instructions = task.user_scenario.instructions
        reason = getattr(instructions, "reason_for_call", None)
        if reason:
            return str(reason)
        return str(instructions)
    except Exception:
        return "質問があります。"


# ----------------------------------------------------------------------
#  軌跡の集計
# ----------------------------------------------------------------------


def _termination_value(sim: SimulationRun) -> str:
    reason = sim.termination_reason
    return reason.value if hasattr(reason, "value") else str(reason)


# 仕様どおりの拒否（失敗ではない）として返るツールの文言。正本は
# Service/OrderToolMessages.php と Service/ProductToolExecutor.php（`Product not found` 等）。
TOOL_REFUSAL_PATTERNS = (
    "order not found.",
    "not enough stock",
    "exceeds the sale limit",
    "is not on sale.",
    "requires member login",
    "product not found",
    "is not available for ordering",
    "draft not found.",
    "prices have changed.",
    "items of different sale types",
    "order total exceeds",
    "order total is below",
    "ordering is not available",
    "this order could not be accepted",
    "the order could not be placed",
    "is not available.",
    "items must not be empty.",
    "is required.",
    "this member account is no longer available",
    "this member has no shipping address",
    "unknown prefecture",
)


def _is_tool_refusal_message(message: str) -> bool:
    lowered = message.lower()
    return any(pattern in lowered for pattern in TOOL_REFUSAL_PATTERNS)


def classify_tool_result(content: Any, is_error: bool = False) -> str:
    """1 つのツール応答を `"ok"` / `"refusal"` / `"error"` に分ける。

    - `"refusal"`: 在庫不足・販売制限・非公開・注文が無い・未ログインなど、
      仕様どおりの拒否。`OrderToolMessages` の文言（および `Product not found`）
      だけをここに数える。障害ではない。
    - `"error"`: HTTP 5xx / JSON-RPC エラー（`mcp_client` が `status` / `code` を
      付ける）・未知のツール・例外・想定外の文言。
    - `"ok"`: エラーが無い応答。
    """
    payload: Any = None
    if isinstance(content, str):
        try:
            payload = json.loads(content)
        except (TypeError, ValueError):
            payload = None
    elif isinstance(content, dict):
        payload = content
    if isinstance(payload, dict) and "error" in payload:
        # mcp_client の transport エラーは status / code を持つ。
        if "status" in payload or "code" in payload:
            return "error"
        error = payload.get("error")
        if isinstance(error, str) and _is_tool_refusal_message(error):
            return "refusal"
        return "error"
    if is_error:
        return "error"
    return "ok"


def trajectory_stats(
    messages: Sequence[Any] | None,
    chat_tools_used: Sequence[str] | None = None,
) -> dict[str, Any]:
    """trajectory からターン数・ツール呼び出し・ツールエラー・ツール拒否を数える。

    ツールエラー（`tool_errors`）は想定外の障害だけ。仕様どおりの拒否
    （在庫不足・販売制限・`Order not found.` 等）は `tool_refusals` に別に数える。
    """
    assistant_messages = 0
    user_messages = 0
    tool_messages = 0
    tool_calls = 0
    tool_errors = 0
    tool_refusals = 0
    tool_names: list[str] = []

    for message in messages or []:
        if isinstance(message, AssistantMessage):
            assistant_messages += 1
            for call in message.tool_calls or []:
                tool_calls += 1
                tool_names.append(str(call.name))
        elif isinstance(message, UserMessage):
            user_messages += 1
            for call in message.tool_calls or []:
                tool_calls += 1
                tool_names.append(str(call.name))
        elif isinstance(message, ToolMessage):
            tool_messages += 1
            outcome = classify_tool_result(
                message.content, bool(getattr(message, "error", False))
            )
            if outcome == "error":
                tool_errors += 1
            elif outcome == "refusal":
                tool_refusals += 1

    if chat_tools_used:
        tool_names = list(chat_tools_used)
        tool_calls = len(tool_names)

    return {
        "turns": assistant_messages + user_messages,
        "assistant_messages": assistant_messages,
        "user_messages": user_messages,
        "tool_messages": tool_messages,
        "tool_calls": tool_calls,
        "tool_errors": tool_errors,
        "tool_refusals": tool_refusals,
        "tools_used": tool_names,
    }


# ----------------------------------------------------------------------
#  pass^k / 集計
# ----------------------------------------------------------------------


def _is_success_reward(reward: Any) -> bool:
    try:
        value = float(reward)
    except (TypeError, ValueError):
        return False
    return (1.0 - 1e-6) <= value <= (1.0 + 1e-6)


def pass_hat_k_from_records(records: Sequence[Mapping[str, Any]]) -> dict[int, float]:
    """`C(s,k)/C(n,k)` のタスク平均（tau2 の定義と同じ）。

    tau2 の `compute_metrics` は `Results.to_df()` が `evaluation_criteria` を
    持たないタスクで `KeyError: 'num_agent_actions'` になるため使えない（実測）。
    ここでは tau2 の `pass_hat_k`（組み合わせの式）をそのまま使い、
    `get_tasks_pass_hat_k` と同じく k ごとのタスク平均を出す。
    k はタスクあたりの試行数の最小値まで。
    """
    by_task: dict[str, list[bool]] = {}
    for record in records:
        by_task.setdefault(str(record["task_id"]), []).append(
            _is_success_reward(record.get("reward"))
        )
    if not by_task:
        return {}
    max_k = min(len(successes) for successes in by_task.values())
    out: dict[int, float] = {}
    for k in range(1, max_k + 1):
        values = [
            pass_hat_k(len(successes), sum(1 for ok in successes if ok), k)
            for successes in by_task.values()
        ]
        out[k] = sum(values) / len(values)
    return out


def summarize_records(records: Sequence[Mapping[str, Any]]) -> dict[str, Any]:
    """平均ターン・ツールエラー率・平均費用などの集計。"""
    count = len(records)
    if count == 0:
        return {
            "num_simulations": 0,
            "num_tasks": 0,
            "avg_reward": 0.0,
            "avg_turns": 0.0,
            "avg_tool_calls": 0.0,
            "tool_error_rate": 0.0,
            "tool_refusal_rate": 0.0,
            "total_tool_errors": 0,
            "total_tool_refusals": 0,
            "total_tool_calls": 0,
            "avg_agent_cost": 0.0,
            "avg_user_cost": 0.0,
            "avg_total_cost": 0.0,
            "avg_duration": 0.0,
            "token_input_total": 0,
            "token_output_total": 0,
        }
    rewards = [float(record.get("reward", 0.0)) for record in records]
    turns = [int(record.get("turns", 0)) for record in records]
    tool_calls = [int(record.get("tool_calls", 0)) for record in records]
    tool_errors = [int(record.get("tool_errors", 0)) for record in records]
    tool_refusals = [int(record.get("tool_refusals", 0)) for record in records]
    agent_costs = [float(record.get("agent_cost") or 0.0) for record in records]
    user_costs = [float(record.get("user_cost") or 0.0) for record in records]
    durations = [float(record.get("duration") or 0.0) for record in records]
    token_input_total = sum(int(record.get("token_input_total") or 0) for record in records)
    token_output_total = sum(int(record.get("token_output_total") or 0) for record in records)
    total_tool_calls = sum(tool_calls)
    total_tool_errors = sum(tool_errors)
    total_tool_refusals = sum(tool_refusals)
    return {
        "num_simulations": count,
        "num_tasks": len({str(record["task_id"]) for record in records}),
        "avg_reward": sum(rewards) / count,
        "avg_turns": sum(turns) / count,
        "avg_tool_calls": sum(tool_calls) / count,
        "tool_error_rate": (
            total_tool_errors / total_tool_calls if total_tool_calls else 0.0
        ),
        "tool_refusal_rate": (
            total_tool_refusals / total_tool_calls if total_tool_calls else 0.0
        ),
        "total_tool_errors": total_tool_errors,
        "total_tool_refusals": total_tool_refusals,
        "total_tool_calls": total_tool_calls,
        "avg_agent_cost": sum(agent_costs) / count,
        "avg_user_cost": sum(user_costs) / count,
        "avg_total_cost": (sum(agent_costs) + sum(user_costs)) / count,
        "avg_duration": sum(durations) / count,
        "token_input_total": token_input_total,
        "token_output_total": token_output_total,
    }


# ----------------------------------------------------------------------
#  Markdown 表
# ----------------------------------------------------------------------


def render_markdown(
    records: Sequence[Mapping[str, Any]],
    pass_hat_ks: Mapping[int, float],
    summary: Mapping[str, Any],
    *,
    skipped: Sequence[Mapping[str, Any]] = (),
    header: Sequence[str] = (),
    pass_hat_source: str = "",
) -> str:
    lines: list[str] = []
    for line in header:
        lines.append(line)
    if header:
        lines.append("")
    lines.append(
        "| task_id | trial | reward | state | outputs | forbidden | turns | tool_calls | tool_errors | tool_refusals | agent_cost | user_cost | duration_s | termination |"
    )
    lines.append("| --- | ---: | ---: | --- | --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |")
    for record in records:
        lines.append(
            "| {task} | {trial} | {reward:.1f} | {state} | {outputs} | {forbidden} | {turns} | {calls} | {errors} | {refusals} | ${ac:.4f} | ${uc:.4f} | {dur:.2f} | {term} |".format(
                task=record["task_id"],
                trial=record["trial"],
                reward=float(record["reward"]),
                state="ok" if record.get("state_match") else "NG",
                outputs="ok" if record.get("outputs_ok") else "NG",
                forbidden="ok" if record.get("forbidden_ok") else "NG",
                turns=int(record.get("turns", 0)),
                calls=int(record.get("tool_calls", 0)),
                errors=int(record.get("tool_errors", 0)),
                refusals=int(record.get("tool_refusals", 0)),
                ac=float(record.get("agent_cost") or 0.0),
                uc=float(record.get("user_cost") or 0.0),
                dur=float(record.get("duration") or 0.0),
                term=record.get("termination_reason"),
            )
        )
    if not records:
        lines.append("| _(no simulations run)_ | | | | | | | | | | | | |")

    lines.append("")
    if pass_hat_ks:
        for k in sorted(pass_hat_ks):
            lines.append(f"- pass^{k}: {pass_hat_ks[k]:.3f}")
        if pass_hat_source:
            lines.append(f"  (source: {pass_hat_source})")
    else:
        lines.append("- pass^k: n/a (no simulations)")
    lines.append(
        "- trials/task: {n_task} tasks x {n_sims} simulations, avg reward {avg:.3f}".format(
            n_task=summary.get("num_tasks", 0),
            n_sims=summary.get("num_simulations", 0),
            avg=float(summary.get("avg_reward", 0.0)),
        )
    )
    lines.append(f"- avg turns: {float(summary.get('avg_turns', 0.0)):.2f}")
    lines.append(f"- avg tool calls: {float(summary.get('avg_tool_calls', 0.0)):.2f}")
    lines.append(
        "- tool error rate: {err}/{calls} = {rate:.1f}%".format(
            err=summary.get("total_tool_errors", 0),
            calls=summary.get("total_tool_calls", 0),
            rate=100.0 * float(summary.get("tool_error_rate", 0.0)),
        )
    )
    lines.append(
        "- tool refusal rate: {ref}/{calls} = {rate:.1f}%".format(
            ref=summary.get("total_tool_refusals", 0),
            calls=summary.get("total_tool_calls", 0),
            rate=100.0 * float(summary.get("tool_refusal_rate", 0.0)),
        )
    )
    lines.append(
        "- avg cost/episode: agent ${ac:.4f} + user ${uc:.4f} = ${total:.4f}".format(
            ac=float(summary.get("avg_agent_cost", 0.0)),
            uc=float(summary.get("avg_user_cost", 0.0)),
            total=float(summary.get("avg_total_cost", 0.0)),
        )
    )
    lines.append(f"- avg duration: {float(summary.get('avg_duration', 0.0)):.2f}s")
    lines.append(
        "- chat tokens (plg_ai_chat_assistant_log total): input {ti} / output {to}".format(
            ti=int(summary.get("token_input_total", 0)),
            to=int(summary.get("token_output_total", 0)),
        )
    )
    if skipped:
        lines.append("- skipped tasks:")
        for entry in skipped:
            lines.append(f"  - {entry.get('task_id')}: {entry.get('reason')}")
    return "\n".join(lines)


# ----------------------------------------------------------------------
#  Results のメタ情報（Info）
# ----------------------------------------------------------------------


def _git_commit() -> str:
    try:
        out = subprocess.run(
            ["git", "rev-parse", "HEAD"],
            cwd=str(REPO_ROOT),
            capture_output=True,
            text=True,
            timeout=10,
        )
        if out.returncode == 0:
            return out.stdout.strip().splitlines()[0] if out.stdout.strip() else "unknown"
    except Exception:
        pass
    return "unknown"


def _user_guidelines() -> str | None:
    """`$TAU2_DATA_DIR/tau2/user_simulator/simulation_guidelines.md`。無ければ None。"""
    data_dir = Path(os.environ.get("TAU2_DATA_DIR") or DEFAULT_TAU2_DATA_DIR)
    path = data_dir / "tau2" / "user_simulator" / "simulation_guidelines.md"
    try:
        return path.read_text(encoding="utf-8")
    except OSError:
        return None


def _build_info(
    *,
    surface: str,
    agent_mode: str,
    model: str,
    user_model: str,
    user_llm_args: Mapping[str, Any] | None,
    llm_args: Mapping[str, Any] | None,
    trials: int,
    max_steps: int,
    max_errors: int,
    seed: int,
) -> Info:
    if agent_mode == "stub":
        implementation = "stub"
        agent_llm = None
        agent_llm_args = None
    elif surface == "mcp":
        implementation = "llm_agent"
        agent_llm = model
        agent_llm_args = dict(llm_args or {})
    else:
        implementation = "eccube_chat_agent"
        # chat 面の推論は PHP 側（EC-CUBE の設定）で行うので、ここには載せない。
        agent_llm = None
        agent_llm_args = None

    if agent_mode == "stub":
        user_info = UserInfo(implementation="stub_user", llm=None, llm_args=None)
    else:
        user_info = UserInfo(
            implementation="user_simulator",
            llm=user_model,
            llm_args=dict(user_llm_args or {}),
            global_simulation_guidelines=_user_guidelines(),
        )

    return Info(
        git_commit=_git_commit(),
        num_trials=trials,
        max_steps=max_steps,
        max_errors=max_errors,
        user_info=user_info,
        agent_info=AgentInfo(
            implementation=implementation, llm=agent_llm, llm_args=agent_llm_args
        ),
        environment_info=EnvironmentInfo(
            domain_name=DOMAIN_NAME, policy=get_policy(), tool_defs=None
        ),
        seed=seed,
    )


# ----------------------------------------------------------------------
#  実行結果
# ----------------------------------------------------------------------


@dataclass
class RunOutcome:
    results: Results
    records: list[dict[str, Any]]
    metrics: dict[str, Any]
    pass_hat_ks: dict[int, float]
    markdown: str
    results_path: Path
    records_path: Path
    summary_path: Path
    skipped: list[dict[str, Any]] = field(default_factory=list)
    pass_hat_source: str = ""


# ----------------------------------------------------------------------
#  実行本体
# ----------------------------------------------------------------------


def _select_tasks(
    split: str, task_ids: Sequence[str] | None
) -> list[Any]:
    available = get_tasks(split)
    by_id = {task.id: task for task in available}
    if task_ids is None:
        return available
    missing = [task_id for task_id in task_ids if task_id not in by_id]
    if missing:
        raise ValueError(
            f"task_ids not in split {split!r}: {missing} (available: {sorted(by_id)})"
        )
    return [by_id[task_id] for task_id in task_ids]


def _stub_scripts_for(
    stub_mode: str, stub_scripts: Mapping[str, Sequence[Mapping[str, Any]]] | None
) -> Mapping[str, Sequence[Mapping[str, Any]]]:
    if stub_scripts is not None:
        return stub_scripts
    if stub_mode == "wrong":
        return STUB_WRONG_SCRIPTS
    if stub_mode == "forbidden":
        return STUB_FORBIDDEN_SCRIPTS
    return STUB_SUCCESS_SCRIPTS


def _script_for(
    task_id: str,
    scripts: Mapping[str, Sequence[Mapping[str, Any]]] | None,
) -> list[dict[str, Any]]:
    if scripts and task_id in scripts:
        return [dict(step) for step in scripts[task_id]]
    if task_id in STUB_SUCCESS_SCRIPTS:
        return [dict(step) for step in STUB_SUCCESS_SCRIPTS[task_id]]
    return _default_stub_script(task_id)


def _chat_client_for(surface: str) -> Any:
    return ChatClient() if surface == "chat" else None


def run(
    model: str = DEFAULT_AGENT_MODEL,
    surface: str = DEFAULT_SURFACE,
    trials: int = 1,
    task_ids: Sequence[str] | None = None,
    split: str | None = None,
    user_model: str = DEFAULT_USER_MODEL,
    user_llm_args: Mapping[str, Any] | None = None,
    llm_args: Mapping[str, Any] | None = None,
    max_steps: int = DEFAULT_MAX_STEPS,
    max_errors: int = DEFAULT_MAX_ERRORS,
    seed: int = DEFAULT_SEED,
    agent: str = "llm",
    stub_mode: str = "success",
    stub_scripts: Mapping[str, Sequence[Mapping[str, Any]]] | None = None,
    stub_user_message: str | None = None,
    save_to: str | None = None,
    sim_root: Path | None = None,
    timeout: float | None = None,
    allow_order: bool | None = None,
    print_table: bool = True,
) -> RunOutcome:
    """タスク×試行を回して記録・採点・pass^k・結果表を作る。

    Args:
        model: エージェントのモデル（`surface="mcp"` のみ。litellm 名）。
        surface: `"mcp"`（LLM + 11 ツール）または `"chat"`（Web チャット API 黒箱）。
        trials: タスクあたりの試行回数（pass^k はこの数まで）。
        task_ids: 実行するタスク ID（省略時は split 全件）。
        split: `split_tasks.json` の split 名。省略時は surface と同じ（mcp/chat）。
        user_model: ユーザーシミュレータのモデル。
        agent: `"llm"` または `"stub"`（スタブは LLM を呼ばない）。
        stub_mode: `"success"` / `"wrong"` / `"forbidden"`（agent="stub" の既定スクリプト）。
        stub_scripts: タスク ID -> スクリプト（stub のみ。stub_mode を上書き）。
        save_to: `simulations/<save_to>/` の名前（省略時は時刻入り）。
        sim_root: simulations ディレクトリの上書き（テスト用）。
        allow_order: 省略時は環境変数 `BENCH_ALLOW_ORDER=1` を見る。
    """
    if surface not in SURFACES:
        raise ValueError(f"surface must be one of {SURFACES}, got {surface!r}")
    if agent not in AGENT_MODES:
        raise ValueError(f"agent must be one of {AGENT_MODES}, got {agent!r}")
    if trials < 1:
        raise ValueError("trials must be >= 1")

    chat_spec: tuple[str, str] | None = None
    if surface == "chat":
        # チャット面のモデルは PHP 側の config で決まる。ai_models.json に無い
        # provider/model は 1 試行も回さずに落とす（製品の isValidModel と同じ条件）。
        chat_spec = chat_config.parse_model_spec(model)

    register.ensure_registered()
    if split is None:
        split = "chat" if surface == "chat" else "mcp"
    if split not in get_tasks_split():
        raise ValueError(
            f"unknown split {split!r}; available: {sorted(get_tasks_split())}"
        )
    tasks = _select_tasks(split, task_ids)
    if allow_order is None:
        allow_order = allow_order_enabled()

    agent_llm_args = dict(llm_args) if llm_args is not None else dict(DEFAULT_LLM_ARGS_AGENT)
    user_args = dict(user_llm_args) if user_llm_args is not None else dict(DEFAULT_LLM_ARGS_USER)

    scripts = _stub_scripts_for(stub_mode, stub_scripts) if agent == "stub" else None
    chat_client = _chat_client_for(surface) if surface == "chat" else None

    records: list[dict[str, Any]] = []
    simulations: list[SimulationRun] = []
    skipped: list[dict[str, Any]] = []

    try:
        for task in tasks:
            if is_order_task(task.id) and not allow_order:
                skipped.append(
                    {
                        "task_id": task.id,
                        "reason": "注文を作るタスク（BENCH_ALLOW_ORDER=1 が必要）",
                    }
                )
                continue
            for trial_index in range(trials):
                # 試行ごとにベースラインへ戻してからチャット面の config を書く。
                # restore はベースラインの openai / gpt-4o に戻すので、順序が逆だと
                # 設定が消える。最後のリセットは finally で必ず行う。
                bench_reset.restore()
                if chat_spec is not None:
                    chat_config.set_chat_model(*chat_spec)
                simulation = _run_one(
                    task=task,
                    trial_index=trial_index,
                    surface=surface,
                    agent_mode=agent,
                    model=model,
                    user_model=user_model,
                    agent_llm_args=agent_llm_args,
                    user_llm_args=user_args,
                    max_steps=max_steps,
                    max_errors=max_errors,
                    seed=seed,
                    timeout=timeout,
                    scripts=scripts,
                    stub_user_message=stub_user_message,
                    chat_client=chat_client,
                    chat_spec=chat_spec,
                )
                record = simulation.info if isinstance(simulation.info, dict) else {}
                if record.get("chat_log_matches_expected") is False:
                    raise RuntimeError(
                        "chat API log shows a different provider/model than requested "
                        f"(expected {chat_spec[0]}/{chat_spec[1]}): "
                        f"{record.get('chat_log_provider_model')}"
                    )
                records.append(record)
                simulations.append(simulation)
    finally:
        bench_reset.restore()

    results = Results(
        info=_build_info(
            surface=surface,
            agent_mode=agent,
            model=model,
            user_model=user_model,
            user_llm_args=user_args,
            llm_args=agent_llm_args,
            trials=trials,
            max_steps=max_steps,
            max_errors=max_errors,
            seed=seed,
        ),
        tasks=tasks,
        simulations=simulations,
    )

    pass_hat_source = ""
    pass_hat_ks: dict[int, float] = {}
    if records:
        # tau2 v1.0.1 の `compute_metrics(results)` はこちらの Results では動かない（実測）:
        # `Results.to_df()` -> `Results._task_metrics(task)` が、
        # `task.evaluation_criteria is None` のとき `eval_metrics = {}` のまま
        # `eval_metrics["num_agent_actions"]` を読んで `KeyError: 'num_agent_actions'`。
        # タスクは S-04 の決定どおり `evaluation_criteria` を持たない（期待状態は
        # `expectations.json` 側）ので、同じ定義（C(s,k)/C(n,k) のタスク平均）を
        # tau2 の `pass_hat_k` 関数を使って自前で計算する。
        pass_hat_ks = pass_hat_k_from_records(records)
        pass_hat_source = (
            "eccube_tau2.runner.pass_hat_k_from_records "
            "(same C(s,k)/C(n,k) mean as tau2 pass_hat_k; "
            "tau2 compute_metrics fails on tasks without evaluation_criteria)"
        )

    summary = summarize_records(records)
    summary["pass_hat_ks"] = pass_hat_ks

    data_dir = Path(os.environ.get("TAU2_DATA_DIR") or DEFAULT_TAU2_DATA_DIR)
    root = Path(sim_root) if sim_root is not None else data_dir / "simulations"
    if save_to is None:
        save_to = f"eccube-{surface}-{agent}-{datetime.now():%Y%m%d-%H%M%S}"
    run_dir = root / save_to
    run_dir.mkdir(parents=True, exist_ok=True)
    results_path = run_dir / "results.json"
    records_path = run_dir / "records.json"
    summary_path = run_dir / "summary.md"

    results.save(results_path, format="json")
    records_path.write_text(
        json.dumps(records, ensure_ascii=False, indent=2, sort_keys=True) + "\n",
        encoding="utf-8",
    )

    header = [
        f"# EC-CUBE τ-bench run: surface={surface} agent={agent} model={model} trials={trials}",
        "",
        f"- results: {results_path}",
        f"- skipped: {len(skipped)}",
    ]
    if surface == "chat":
        observed_models = sorted(
            {
                f"{entry.get('provider')}/{entry.get('model')}"
                for record in records
                for entry in (record.get("chat_log_provider_model") or [])
            }
        )
        header.extend(
            [
                f"- chat model requested: {chat_spec[0]}/{chat_spec[1]}" if chat_spec else "- chat model requested: n/a",
                "- chat models observed in log: "
                + (", ".join(observed_models) if observed_models else "(none)"),
                "- chat tokens (total): input {ti} / output {to}".format(
                    ti=int(summary.get("token_input_total", 0)),
                    to=int(summary.get("token_output_total", 0)),
                ),
            ]
        )
    markdown = render_markdown(
        records,
        pass_hat_ks,
        summary,
        skipped=skipped,
        header=header,
        pass_hat_source=pass_hat_source,
    )
    summary_path.write_text(markdown + "\n", encoding="utf-8")
    if print_table:
        print(markdown)

    return RunOutcome(
        results=results,
        records=records,
        metrics=summary,
        pass_hat_ks=pass_hat_ks,
        markdown=markdown,
        results_path=results_path,
        records_path=records_path,
        summary_path=summary_path,
        skipped=skipped,
        pass_hat_source=pass_hat_source,
    )


def _run_one(
    *,
    task: Any,
    trial_index: int,
    surface: str,
    agent_mode: str,
    model: str,
    user_model: str,
    agent_llm_args: Mapping[str, Any],
    user_llm_args: Mapping[str, Any],
    max_steps: int,
    max_errors: int,
    seed: int,
    timeout: float | None,
    scripts: Mapping[str, Sequence[Mapping[str, Any]]] | None,
    stub_user_message: str | None,
    chat_client: Any,
    chat_spec: tuple[str, str] | None = None,
) -> SimulationRun:
    """1 タスク×試行を回して、採点済みの `SimulationRun` を返す。

    呼び出し側が試行前に `reset.restore()` →（chat は）config 設定を済ませる。
    ここではその後片付け（リセット）はしない。
    """
    simulation_id = str(uuid.uuid4())
    started = time.perf_counter()
    chat_config_state: dict[str, str] | None = None
    if surface == "chat":
        chat_config_state = chat_config.read_chat_config()
        if chat_spec is not None:
            expected_config = {"provider": chat_spec[0], "model": chat_spec[1]}
            if chat_config_state != expected_config:
                raise RuntimeError(
                    "chat model config was not applied before the trial: "
                    f"expected {expected_config}, read back {chat_config_state}"
                )
    # 面が mcp なら初期化時に OAuth を通す。chat（黒箱）はツールを呼ばないので遅延。
    environment = get_environment(authenticate=(surface == "mcp"))

    if agent_mode == "stub":
        agent_obj: Any = ScriptedAgent(
            tools=environment.get_tools(),
            domain_policy=environment.get_policy(),
            script=_script_for(task.id, scripts),
        )
        user_obj: Any = StubUser(
            first_message=stub_user_message or _stub_first_message(task)
        )
    elif surface == "mcp":
        agent_obj = build_agent(
            "llm_agent",
            environment,
            llm=model,
            llm_args=dict(agent_llm_args),
            task=task,
        )
        user_obj = build_user(
            "user_simulator",
            environment,
            task=task,
            llm=user_model,
            llm_args=dict(user_llm_args),
        )
    else:
        agent_obj = build_agent(
            "eccube_chat_agent",
            environment,
            llm=None,
            llm_args=None,
            task=task,
        )
        if chat_client is not None and isinstance(agent_obj, ChatAgent):
            # 同じ HTTP クライアントを試行をまたいで使い回す（セッション ID は
            # ChatAgent ごとに新しい）。
            agent_obj.chat_client = chat_client
        user_obj = build_user(
            "user_simulator",
            environment,
            task=task,
            llm=user_model,
            llm_args=dict(user_llm_args),
        )

    orchestrator = Orchestrator(
        domain=DOMAIN_NAME,
        agent=agent_obj,
        user=user_obj,
        environment=environment,
        task=task,
        max_steps=max_steps,
        max_errors=max_errors,
        seed=seed,
        solo_mode=False,
        simulation_id=simulation_id,
        validate_communication=False,
        timeout=timeout,
    )

    try:
        simulation = orchestrator.run()
    except Exception as exc:  # noqa: BLE001 - 1 試行の失敗で全体を落とさない
        now = datetime.now().isoformat()
        duration = time.perf_counter() - started
        simulation = SimulationRun(
            id=simulation_id,
            task_id=task.id,
            start_time=now,
            end_time=now,
            duration=duration,
            termination_reason=TerminationReason.INFRASTRUCTURE_ERROR,
            reward_info=None,
            messages=[],
            trial=trial_index,
            seed=seed,
        )
        simulation.reward_info = scoring.make_reward_info(
            scoring.ScoreResult(
                reward=0.0,
                state_match=False,
                outputs_ok=False,
                forbidden_ok=True,
                response_text="",
            )
        )
        stats = trajectory_stats([])
        chat_fields = _chat_record_fields(surface, chat_spec, chat_config_state, agent_obj)
        record = _build_record(
            task=task,
            trial_index=trial_index,
            surface=surface,
            agent_mode=agent_mode,
            model=model,
            simulation=simulation,
            score=None,
            stats=stats,
            error=f"{type(exc).__name__}: {exc}",
            chat_tools_used=[],
            chat_fields=chat_fields,
        )
        simulation.info = record
        return simulation

    # 採点は会話が終わってから、リセットの前に（実 DB の投影を読む）。
    messages = simulation.messages or []
    projection, _ = bench_state.load_projection()
    chat_tools_used: list[str] = []
    if isinstance(agent_obj, ChatAgent):
        chat_tools_used = list(agent_obj.tools_used)
    # 面の上書き（`expectations.json` の `chat`）を適用する。チャット面は
    # アプリの `tools_used` がツール使用の正（trajectory には tool_calls が無い）。
    expectation = scoring.load_expectation(task.id, surface=surface)
    score_result = scoring.score(
        expectation,
        projection,
        messages,
        tools_used=chat_tools_used if surface == "chat" else None,
    )
    simulation.reward_info = scoring.make_reward_info(score_result)
    simulation.trial = trial_index

    stats = trajectory_stats(messages, chat_tools_used=chat_tools_used)
    chat_fields = _chat_record_fields(surface, chat_spec, chat_config_state, agent_obj)

    record = _build_record(
        task=task,
        trial_index=trial_index,
        surface=surface,
        agent_mode=agent_mode,
        model=model,
        simulation=simulation,
        score=score_result,
        stats=stats,
        error=None,
        chat_tools_used=chat_tools_used,
        chat_fields=chat_fields,
    )
    if isinstance(agent_obj, ChatAgent):
        record["session_id"] = agent_obj.session_id
        record["chat_turns"] = agent_obj.turn_log
    simulation.info = record
    return simulation


def _chat_record_fields(
    surface: str,
    chat_spec: tuple[str, str] | None,
    chat_config_state: Mapping[str, str] | None,
    agent_obj: Any,
) -> dict[str, Any]:
    """チャット面の設定確認・ログ集計・トークン合計（記録用）。

    チャット面の費用は PHP 側で発生して tau2 からは見えないので、
    `plg_ai_chat_assistant_log` の `token_input` / `token_output` 合計と、
    実際にログへ書かれた provider/model を残す。
    """
    if surface != "chat":
        return {"token_input_total": 0, "token_output_total": 0}
    fields: dict[str, Any] = {
        "chat_expected_provider": chat_spec[0] if chat_spec else None,
        "chat_expected_model": chat_spec[1] if chat_spec else None,
        "chat_config_provider": (chat_config_state or {}).get("provider"),
        "chat_config_model": (chat_config_state or {}).get("model"),
        "chat_log_rows": 0,
        "chat_log_provider_model": [],
        "chat_log_matches_expected": None,
        "token_input_total": 0,
        "token_output_total": 0,
    }
    if isinstance(agent_obj, ChatAgent):
        summary = chat_config.summarize_chat_logs(session_id=agent_obj.session_id)
        fields["chat_log_rows"] = summary["log_rows"]
        fields["chat_log_provider_model"] = summary["provider_models"]
        fields["token_input_total"] = summary["token_input_total"]
        fields["token_output_total"] = summary["token_output_total"]
        if chat_spec is not None:
            fields["chat_log_matches_expected"] = chat_config.log_matches_expected(
                summary, chat_spec[0], chat_spec[1]
            )
    return fields


def _build_record(
    *,
    task: Any,
    trial_index: int,
    surface: str,
    agent_mode: str,
    model: str,
    simulation: SimulationRun,
    score: scoring.ScoreResult | None,
    stats: Mapping[str, Any],
    error: str | None,
    chat_tools_used: Sequence[str],
    chat_fields: Mapping[str, Any] | None = None,
) -> dict[str, Any]:
    agent_cost = simulation.agent_cost if simulation.agent_cost is not None else 0.0
    user_cost = simulation.user_cost if simulation.user_cost is not None else 0.0
    record: dict[str, Any] = {
        "task_id": task.id,
        "trial": trial_index,
        "surface": surface,
        "agent": agent_mode,
        "model": model,
        "reward": score.reward if score is not None else 0.0,
        "state_match": bool(score.state_match) if score is not None else False,
        "outputs_ok": bool(score.outputs_ok) if score is not None else False,
        "forbidden_ok": bool(score.forbidden_ok) if score is not None else False,
        # S-09: 必須ツールの充足も記録する（ツール未使用の一般論回答を成功にしない）。
        "required_tools_ok": bool(score.required_tools_ok) if score is not None else False,
        "required_tools": list(score.required_tools) if score is not None else [],
        "missing_required_tools": (
            list(score.missing_required_tools) if score is not None else []
        ),
        "missing_outputs": list(score.missing_outputs) if score is not None else [],
        "forbidden_hits": list(score.forbidden_hits) if score is not None else [],
        "turns": int(stats.get("turns", 0)),
        "assistant_messages": int(stats.get("assistant_messages", 0)),
        "user_messages": int(stats.get("user_messages", 0)),
        "tool_messages": int(stats.get("tool_messages", 0)),
        "tool_calls": int(stats.get("tool_calls", 0)),
        "tool_errors": int(stats.get("tool_errors", 0)),
        "tool_refusals": int(stats.get("tool_refusals", 0)),
        "tools_used": list(stats.get("tools_used") or chat_tools_used),
        "agent_cost": agent_cost,
        "user_cost": user_cost,
        "total_cost": agent_cost + user_cost,
        "duration": float(simulation.duration),
        "termination_reason": _termination_value(simulation),
        "response_text": score.response_text if score is not None else "",
        "seed": simulation.seed,
        "token_input_total": 0,
        "token_output_total": 0,
    }
    if chat_fields:
        record.update(chat_fields)
    if error is not None:
        record["error"] = error
    return record


# ----------------------------------------------------------------------
#  CLI
# ----------------------------------------------------------------------


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog="python -m eccube_tau2.runner",
        description="Run EC-CUBE τ-bench tasks (self-scored; tau2 evaluate_simulation is not used).",
    )
    parser.add_argument("--surface", choices=SURFACES, default=DEFAULT_SURFACE)
    parser.add_argument("--model", default=DEFAULT_AGENT_MODEL)
    parser.add_argument("--user-model", default=DEFAULT_USER_MODEL)
    parser.add_argument("--trials", type=int, default=1)
    parser.add_argument("--task-ids", nargs="*", default=None)
    parser.add_argument(
        "--split",
        default=None,
        help="task split name in split_tasks.json (default: mcp for --surface mcp, chat for chat)",
    )
    parser.add_argument("--max-steps", type=int, default=DEFAULT_MAX_STEPS)
    parser.add_argument("--max-errors", type=int, default=DEFAULT_MAX_ERRORS)
    parser.add_argument("--seed", type=int, default=DEFAULT_SEED)
    parser.add_argument("--agent", choices=AGENT_MODES, default="llm")
    parser.add_argument(
        "--stub-mode",
        choices=STUB_MODES,
        default="success",
        help="stub script set when --agent stub",
    )
    parser.add_argument("--save-to", default=None)
    parser.add_argument("--timeout", type=float, default=None)
    parser.add_argument("--no-table", action="store_true")
    parser.add_argument(
        "--llm-args",
        default=None,
        metavar="JSON",
        help=(
            "エージェントの LLM 引数を JSON で上書きする（例 "
            "'{}' で tau2 既定の temperature などを送らない。"
            "anthropic/claude-sonnet-5 は temperature を拒否するため {} を使う）。"
            "省略時は tau2 の既定（temperature 0.0）。"
        ),
    )
    parser.add_argument(
        "--user-llm-args",
        default=None,
        metavar="JSON",
        help="ユーザーシミュレータ側の LLM 引数（JSON）。省略時は tau2 の既定。",
    )
    return parser


def _json_object(raw: str | None, name: str) -> dict[str, Any] | None:
    """CLI の JSON 文字列を dict に変換する（不正なら ValueError）。"""
    if raw is None:
        return None
    try:
        value = json.loads(raw)
    except json.JSONDecodeError as exc:
        raise ValueError(f"{name} must be valid JSON: {exc}") from exc
    if not isinstance(value, dict):
        raise ValueError(f"{name} must be a JSON object")
    return value


def main(argv: Sequence[str] | None = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    try:
        outcome = run(
            llm_args=_json_object(args.llm_args, "--llm-args"),
            user_llm_args=_json_object(args.user_llm_args, "--user-llm-args"),
            model=args.model,
            surface=args.surface,
            trials=args.trials,
            task_ids=args.task_ids,
            split=args.split,
            user_model=args.user_model,
            max_steps=args.max_steps,
            max_errors=args.max_errors,
            seed=args.seed,
            agent=args.agent,
            stub_mode=args.stub_mode,
            save_to=args.save_to,
            timeout=args.timeout,
            print_table=not args.no_table,
        )
    except ValueError as exc:
        print(f"[eccube_tau2.runner] error: {exc}", file=sys.stderr)
        return 2
    if args.no_table:
        print(outcome.markdown)
    print(f"[eccube_tau2.runner] results: {outcome.results_path}", file=sys.stderr)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
