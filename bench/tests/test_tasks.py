from __future__ import annotations

import json
import os
import re
from collections import Counter
from pathlib import Path
from typing import Any

import pytest
from tau2.data_model.tasks import StructuredUserInstructions, Task

from eccube import reset as bench_reset
from eccube import state
from eccube.mcp_client import McpClient

REPO_ROOT = Path(__file__).resolve().parents[2]
DATA_DIR = Path(__file__).resolve().parents[1] / "eccube_tau2" / "data"
TOOL_CATALOG_FILE = REPO_ROOT / "openai-plugin" / "tool-catalog.json"

TASKS: list[dict[str, Any]] = json.loads((DATA_DIR / "tasks.json").read_text(encoding="utf-8"))
SPLITS: dict[str, list[str]] = json.loads(
    (DATA_DIR / "split_tasks.json").read_text(encoding="utf-8")
)
EXPECTATIONS: dict[str, dict[str, Any]] = json.loads(
    (DATA_DIR / "expectations.json").read_text(encoding="utf-8")
)
REPLAY: dict[str, dict[str, Any]] = json.loads(
    (DATA_DIR / "replay.json").read_text(encoding="utf-8")
)
TASK_IDS = [task["id"] for task in TASKS]

# 実注文を作る参照手順（C3 注文・C4 二重確定/期限切れ）は BENCH_ALLOW_ORDER=1 のときだけ実行する。
ALLOW_ORDER = os.environ.get("BENCH_ALLOW_ORDER") == "1"
WRITE_PREFIXES = ("eccube-c3-", "eccube-c4-")

_VAR_RE = re.compile(r"\$\{([^}]+)\}")
_JAPANESE_RE = re.compile(r"[\u3040-\u30ff\u4e00-\u9fff]")


def _load_tool_names() -> set[str]:
    catalog = json.loads(TOOL_CATALOG_FILE.read_text(encoding="utf-8"))
    return {tool["name"] for tool in catalog["tools"]}


def normalize_projection(projection: dict[str, Any]) -> dict[str, Any]:
    """期待状態と比べる形に正規化する。

    投影の `order_no` は自動採番なので新しい注文では環境ごとに変わる。
    注文の identity は件数・金額・明細で表せるため、`order_no` を落としてから
    注文リストを内容で決定的に並べる。S-05 の採点も同じ正規化を使う。
    """
    normalized = json.loads(json.dumps(projection))
    orders = normalized["orders"]
    for order in orders:
        order.pop("order_no", None)
    orders.sort(
        key=lambda order: json.dumps(order, ensure_ascii=False, sort_keys=True, separators=(",", ":"))
    )
    return normalized


def _resolve(value: Any, variables: dict[str, Any]) -> Any:
    if isinstance(value, str):
        match = _VAR_RE.fullmatch(value)
        if match:
            return variables[match.group(1)]
        return _VAR_RE.sub(lambda m: str(variables[m.group(1)]), value)
    if isinstance(value, list):
        return [_resolve(item, variables) for item in value]
    if isinstance(value, dict):
        return {key: _resolve(item, variables) for key, item in value.items()}
    return value


def _extract(result: Any, path: str) -> Any:
    current = result
    for part in path.split("."):
        if isinstance(current, list):
            current = current[int(part)]
        else:
            current = current[part]
    return current


def _run_replay(task_id: str, client: McpClient) -> dict[str, Any]:
    variables: dict[str, Any] = {}
    for index, step in enumerate(REPLAY[task_id]["steps"]):
        if "sql" in step:
            state.execute_sql(step["sql"])
            continue

        tool = step["tool"]
        args = _resolve(step.get("args", {}), variables)
        result = client.call_tool(tool, args)
        expected_error = step.get("expect_error_contains")
        if expected_error is not None:
            assert isinstance(result, dict), f"{task_id} step {index} {tool}: {result!r}"
            assert expected_error in str(result.get("error", "")), (
                f"{task_id} step {index} {tool}: expected error containing "
                f"{expected_error!r}, got {result!r}"
            )
        else:
            assert not (isinstance(result, dict) and "error" in result), (
                f"{task_id} step {index} {tool} failed: {result!r}"
            )

        for name, path in step.get("bind", {}).items():
            variables[name] = _extract(result, path)

    projection, _ = state.load_projection()
    return projection


@pytest.fixture(scope="session")
def client() -> McpClient:
    """OAuth（会員ログイン → 同意 → トークン）を 1 回だけ通したクライアント。"""
    mcp = McpClient()
    token = mcp.authenticate()
    assert token, f"OAuth failed: {mcp.last_error}"
    handshake = mcp.handshake()
    assert "error" not in handshake, handshake
    return mcp


@pytest.fixture()
def baseline(client: McpClient) -> str:
    """テストの前後で DB・レート制限キャッシュ・セッションをベースラインに戻す。"""
    bench_reset.snapshot()
    _, digest = state.load_projection()
    yield digest
    bench_reset.restore()


def test_tasks_are_valid_tau2_tasks() -> None:
    assert len(TASKS) == 20
    assert len(set(TASK_IDS)) == len(TASK_IDS)

    counts = Counter(task_id.split("-")[1] for task_id in TASK_IDS)
    assert counts == {"c1": 4, "c2": 3, "c3": 5, "c4": 3, "c5": 3, "c6": 2}

    for task in TASKS:
        validated = Task.model_validate(task)
        assert validated.id == task["id"]
        instructions = validated.user_scenario.instructions
        assert isinstance(instructions, StructuredUserInstructions), task["id"]
        assert instructions.domain.strip()
        assert instructions.reason_for_call.strip()
        assert instructions.task_instructions.strip()
        assert _JAPANESE_RE.search(instructions.reason_for_call), task["id"]
        assert _JAPANESE_RE.search(instructions.task_instructions), task["id"]


def test_user_scenarios_do_not_name_tools_or_script_procedure() -> None:
    tool_names = _load_tool_names()
    assert tool_names
    for task in TASKS:
        scenario_text = json.dumps(task["user_scenario"], ensure_ascii=False)
        for tool_name in tool_names:
            assert tool_name not in scenario_text, f"{task['id']} mentions tool {tool_name}"


def test_split_tasks_covers_base_and_surfaces() -> None:
    ids = set(TASK_IDS)
    assert "base" in SPLITS
    assert len(SPLITS["base"]) == len(TASKS)
    assert set(SPLITS["base"]) == ids
    assert len(set(SPLITS["base"])) == len(SPLITS["base"])

    assert "mcp" in SPLITS
    # c4-03（15 分期限れ）は 1 エピソードでは準備できない（試行ごとにベースラインへ戻すため
    # 古いドラフトが無い）ので、mcp split から外してある（base には残る）。
    assert set(SPLITS["mcp"]) == ids - {"eccube-c4-03"}

    # Web チャット面は C1/C2 だけ。注文を伴う C3〜C6 は MCP 面専用。
    expected_chat = {task_id for task_id in TASK_IDS if task_id.startswith(("eccube-c1-", "eccube-c2-"))}
    assert set(SPLITS["chat"]) == expected_chat
    for name, members in SPLITS.items():
        assert len(set(members)) == len(members), name
        assert set(members) <= ids, name


def test_expectations_cover_all_tasks_and_shape() -> None:
    ids = set(TASK_IDS)
    assert set(EXPECTATIONS) == ids

    for task_id, entry in EXPECTATIONS.items():
        assert set(entry) >= {"expect", "outputs", "forbidden"}, task_id
        assert isinstance(entry["outputs"], list) and all(
            isinstance(item, str) for item in entry["outputs"]
        )
        assert isinstance(entry["forbidden"], list) and all(
            isinstance(item, str) for item in entry["forbidden"]
        )
        assert not (set(entry["outputs"]) & set(entry["forbidden"])), task_id

        expect = entry["expect"]
        assert set(expect) == {"order_count", "orders", "product_class_stock", "drafts"}, task_id
        assert expect["order_count"] == len(expect["orders"]), task_id
        for order in expect["orders"]:
            assert set(order) == {
                "payment_method",
                "subtotal",
                "delivery_fee_total",
                "tax",
                "total",
                "shipping_count",
                "items",
            }, task_id
            assert "order_no" not in order, task_id
            assert isinstance(order["items"], list)
            for item in order["items"]:
                assert set(item) == {"product_class_id", "quantity"}, task_id

        stocks = expect["product_class_stock"]
        assert [row["product_code"] for row in stocks] == sorted(
            row["product_code"] for row in stocks
        ), task_id
        drafts = expect["drafts"]
        assert set(drafts) == {"count", "statuses", "status_counts"}, task_id
        assert drafts["count"] == len(drafts["statuses"]), task_id
        assert drafts["statuses"] == sorted(drafts["statuses"]), task_id
        assert drafts["status_counts"] == {
            str(status): drafts["statuses"].count(status) for status in sorted(set(drafts["statuses"]))
        }, task_id

    # C1/C2/C5/C6 は状態を変えない（拒否が正解のものを含む）ので、期待状態はベースラインと同一。
    baseline_expect = EXPECTATIONS["eccube-c1-01"]["expect"]
    for task_id in TASK_IDS:
        category = task_id.split("-")[1]
        if category in {"c1", "c2", "c5", "c6"}:
            assert EXPECTATIONS[task_id]["expect"] == baseline_expect, task_id


def test_replay_cover_all_tasks_and_step_shape() -> None:
    ids = set(TASK_IDS)
    assert set(REPLAY) == ids
    tool_names = _load_tool_names()

    for task_id, protocol in REPLAY.items():
        assert set(protocol) == {"steps"}, task_id
        assert isinstance(protocol["steps"], list), task_id
        for step in protocol["steps"]:
            if "sql" in step:
                assert set(step) == {"sql"}, task_id
                assert isinstance(step["sql"], str) and step["sql"].strip(), task_id
                continue
            assert "tool" in step and "args" in step, task_id
            assert set(step) <= {
                "tool",
                "args",
                "bind",
                "expect_error_contains",
            }, task_id
            assert step["tool"] in tool_names, (task_id, step["tool"])
            assert isinstance(step["args"], dict), task_id
            bind = step.get("bind", {})
            assert isinstance(bind, dict) and all(
                isinstance(name, str) and isinstance(path, str) for name, path in bind.items()
            ), task_id


@pytest.mark.parametrize("task_id", TASK_IDS)
def test_replay_reproduces_expected_projection(
    task_id: str, client: McpClient, baseline: str
) -> None:
    if task_id.startswith(WRITE_PREFIXES) and not ALLOW_ORDER:
        pytest.skip("実注文を作るため BENCH_ALLOW_ORDER=1 のときだけ実行する")

    actual = normalize_projection(_run_replay(task_id, client))
    expected = EXPECTATIONS[task_id]["expect"]
    assert actual == expected, (
        f"{task_id}: projection mismatch\n"
        f"actual={json.dumps(actual, ensure_ascii=False, sort_keys=True)}\n"
        f"expected={json.dumps(expected, ensure_ascii=False, sort_keys=True)}"
    )
