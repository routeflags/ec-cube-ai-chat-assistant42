"""EC-CUBE ドメインの tau2 接続点（get_environment / get_tasks / get_tasks_split）。

tau2 の `registry.register_domain` / `register_tasks` に渡す関数を置く。
`task_split_name` は `data/split_tasks.json` の `base` / `mcp` / `chat`。
"""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any, Optional

from tau2.data_model.tasks import Task
from tau2.environment.environment import Environment

from .data_model import EccubeDB
from .tools import EccubeTools

DATA_DIR = Path(__file__).resolve().parent / "data"
TASKS_FILE = DATA_DIR / "tasks.json"
SPLITS_FILE = DATA_DIR / "split_tasks.json"
POLICY_FILE = DATA_DIR / "policy.md"
EXPECTATIONS_FILE = DATA_DIR / "expectations.json"

DOMAIN_NAME = "eccube"
DEFAULT_TASK_SPLIT = "base"


def get_policy() -> str:
    """MCP 面のエージェントに渡す方針文（`data/policy.md`）。"""
    return POLICY_FILE.read_text(encoding="utf-8")


def get_environment(
    db: Optional[EccubeDB] = None,
    solo_mode: bool = False,
    authenticate: bool = True,
) -> Environment:
    """tau2 の `Environment` を作る。

    `policy` は `data/policy.md`、`tools` は 11 ツール（`EccubeTools`）。
    `authenticate=True` のとき MCP の OAuth を 1 回通してトークンを再利用する。
    チャット面（黒箱）の実行など、ツールを呼ばないと分かっている場合だけ
    `authenticate=False` にする（最初のツール呼び出し時に遅延認証される）。
    """
    if solo_mode:
        raise ValueError("eccube domain does not support solo mode")
    if db is None:
        db = EccubeDB()
    tools = EccubeTools(db, authenticate=authenticate)
    return Environment(
        domain_name=DOMAIN_NAME,
        policy=get_policy(),
        tools=tools,
    )


def _load_task_dicts() -> list[dict[str, Any]]:
    data = json.loads(TASKS_FILE.read_text(encoding="utf-8"))
    if not isinstance(data, list):
        raise ValueError(f"{TASKS_FILE} must contain a JSON array")
    return data


def get_tasks(task_split_name: Optional[str] = DEFAULT_TASK_SPLIT) -> list[Task]:
    """`tasks.json` を tau2 の `Task` にして返す。`None` なら全件。"""
    tasks = [Task.model_validate(task) for task in _load_task_dicts()]
    if task_split_name is None:
        return tasks
    splits = get_tasks_split()
    if task_split_name not in splits:
        raise ValueError(
            f"Invalid task split name: {task_split_name}. Valid splits are: {sorted(splits)}"
        )
    members = set(splits[task_split_name])
    return [task for task in tasks if task.id in members]


def get_tasks_split() -> dict[str, list[str]]:
    """`split_tasks.json`（`base` / `mcp` / `chat`）を返す。"""
    data = json.loads(SPLITS_FILE.read_text(encoding="utf-8"))
    if not isinstance(data, dict):
        raise ValueError(f"{SPLITS_FILE} must contain a JSON object")
    return data
