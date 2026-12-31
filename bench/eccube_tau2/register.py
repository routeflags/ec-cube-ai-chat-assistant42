"""tau2 の registry に EC-CUBE ドメイン・タスク・エージェントを登録する（S-05）。

fork せず、`tau2.registry.registry` に登録して runner から使う（計画 §11）。
`ensure_registered()` は何度呼んでも OK（既に登録済みなら何もしない）。
"""

from __future__ import annotations

from tau2.registry import registry

from .agents import create_chat_agent
from .environment import DOMAIN_NAME, get_environment, get_tasks, get_tasks_split

CHAT_AGENT_NAME = "eccube_chat_agent"


def ensure_registered() -> None:
    """ドメイン `eccube`、タスクセット `eccube`、`eccube_chat_agent` を登録する。

    tau2 の `Registry.register_*` は同名の再登録で例外を投げるので、
    `get_domains()` / `get_task_sets()` / `get_agents()` で存在を確かめてから登録する。
    """
    if DOMAIN_NAME not in registry.get_domains():
        registry.register_domain(get_environment, DOMAIN_NAME)
    if DOMAIN_NAME not in registry.get_task_sets():
        registry.register_tasks(get_tasks, DOMAIN_NAME, get_task_splits=get_tasks_split)
    if CHAT_AGENT_NAME not in registry.get_agents():
        registry.register_agent_factory(create_chat_agent, CHAT_AGENT_NAME)
