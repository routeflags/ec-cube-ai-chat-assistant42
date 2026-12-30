"""EC-CUBE の エージェント実装（S-05）。

公開するもの:

- 面 MCP: tau2 の `LLMAgent` をそのまま使う（登録名 `llm_agent`）。ここには置かない。
- 面 chat（黒箱）: `ChatAgent`（`HalfDuplexAgent` 継承）。最後のユーザーメッセージを
  `eccube.chat_client.ChatClient.chat(message, session_id)` に投げ、返ってきた
  `reply` を `AssistantMessage.text(content=..., cost=0.0)` で返す。`session_id` は
  タスク×試行ごとに新しい UUID。チャット API にはツール一覧を渡さない（PHP 側が
  持っている）。`tools_used` を `turn_log` / `tools_used` に記録する。
- スタブ（LLM を呼ばない）: `ScriptedAgent` と `StubUser`。ランナーの
  パイプライン（記録→採点→pass^k→表→リセット）を API 費用ゼロで検証する。
  `ScriptedAgent` のスクリプトは `{"type": "text", ...}` または
  `{"tool": ..., "args": {...}, "bind": {...}}`（`bench/tests/test_tasks.py` の
  参照手順と同じ `${var}` 置換と `bind` パス抽出）。
"""

from __future__ import annotations

import json
import re
from typing import Any, Mapping, Optional, Sequence

from pydantic import BaseModel, Field

from tau2.agent.base_agent import HalfDuplexAgent
from tau2.data_model.message import (
    APICompatibleMessage,
    AssistantMessage,
    Message,
    MultiToolMessage,
    ToolCall,
    ToolMessage,
    UserMessage,
)
from tau2.environment.tool import Tool
from tau2.user.user_simulator_base import HalfDuplexUser, UserState

from eccube.chat_client import ChatApiError, ChatClient, new_session_id


# ----------------------------------------------------------------------
#  面 chat（黒箱エージェント）
# ----------------------------------------------------------------------


class ChatAgentState(BaseModel):
    """会話履歴とチャット API の応答ログ。"""

    messages: list[APICompatibleMessage] = Field(default_factory=list)


class ChatAgent(HalfDuplexAgent[ChatAgentState]):
    """Web チャット API をそのまま呼ぶ黒箱エージェント。

    チャット API は PHP 側がツールを実行するので、ここではツールを呼ばない
    （`self.tools = []`、`tools_used` は応答の記録用のみ）。
    """

    def __init__(
        self,
        domain_policy: str = "",
        *,
        chat_client: Optional[ChatClient] = None,
        session_id: Optional[str] = None,
    ) -> None:
        super().__init__(tools=[], domain_policy=domain_policy)
        self.chat_client = chat_client or ChatClient()
        # 1 エージェント = 1 タスク×試行。呼び出し側が新しいエージェントを作るので
        # session_id もここで新しくする（濡れた履歴を引き継がない）。
        self.session_id = session_id or new_session_id()
        self.tools_used: list[str] = []
        self.turn_log: list[dict[str, Any]] = []

    def get_init_state(
        self, message_history: Optional[list[Message]] = None
    ) -> ChatAgentState:
        return ChatAgentState(messages=list(message_history or []))

    def set_seed(self, seed: int) -> None:
        """チャット API 側の生成は制御できないので、シードは使わない（警告を抑える）。"""
        return None

    def generate_next_message(
        self, message: Message, state: ChatAgentState
    ) -> tuple[AssistantMessage, ChatAgentState]:
        if isinstance(message, UserMessage):
            state.messages.append(message)
            user_text = message.content or ""
        elif isinstance(message, MultiToolMessage):
            state.messages.extend(message.tool_messages)
            user_text = _last_user_text(state.messages)
        elif isinstance(message, ToolMessage):
            state.messages.append(message)
            user_text = _last_user_text(state.messages)
        else:
            user_text = _last_user_text(state.messages)

        turn_index = len(self.turn_log)
        try:
            payload = self.chat_client.chat(user_text, self.session_id)
            reply = payload.get("reply")
            used = payload.get("tools_used") or []
            used_list = [str(name) for name in used] if isinstance(used, list) else []
            self.tools_used.extend(used_list)
            self.turn_log.append(
                {
                    "turn": turn_index,
                    "ok": True,
                    "tools_used": used_list,
                    "reply_chars": len(reply) if isinstance(reply, str) else 0,
                }
            )
            text = reply if isinstance(reply, str) and reply.strip() else "(empty reply)"
        except ChatApiError as exc:
            self.turn_log.append(
                {
                    "turn": turn_index,
                    "ok": False,
                    "tools_used": [],
                    "error": str(exc)[:300],
                }
            )
            # 例外でオーケストレータを落とさない。応答としては失敗なので
            # 通常 outputs を満たさず 0 点になる。
            text = f"[chat API error] {exc}"

        assistant_message = AssistantMessage.text(content=text, cost=0.0)
        state.messages.append(assistant_message)
        return assistant_message, state


def _last_user_text(messages: Sequence[Any]) -> str:
    for message in reversed(list(messages)):
        if isinstance(message, UserMessage) and message.content:
            return message.content
    return ""


def create_chat_agent(
    tools: Sequence[Tool] | None = None,
    domain_policy: str = "",
    llm: Optional[str] = None,
    llm_args: Optional[dict] = None,
    task: Any = None,
    audio_native_config: Any = None,
    audio_taps_dir: Any = None,
    **kwargs: Any,
) -> ChatAgent:
    """`registry.register_agent_factory(..., "eccube_chat_agent")` 用のファクトリ。

    `build_agent` は `tools` / `domain_policy` / `llm` / `llm_args` / `task` /
    `audio_native_config` / `audio_taps_dir` をキーワードで渡す。チャット面では
    ツールをエージェントに渡さない（PHP 側が持つ）。`chat_client` / `session_id` は
    直接呼ぶときだけ使う。
    """
    return ChatAgent(
        domain_policy=domain_policy,
        chat_client=kwargs.get("chat_client"),
        session_id=kwargs.get("session_id"),
    )


# ----------------------------------------------------------------------
#  スタブ（LLM を呼ばない検証用）
# ----------------------------------------------------------------------


class StubUser(HalfDuplexUser[UserState]):
    """スクリプトだけのユーザー。最初の 1 回だけ発話し、次に ###STOP### を返す。"""

    def __init__(self, first_message: str, stop_token: str = "###STOP###") -> None:
        super().__init__(instructions="stub user")
        self._first_message = first_message
        self._stop_token = stop_token
        self._turns = 0

    def get_init_state(
        self, message_history: Optional[list[Message]] = None
    ) -> UserState:
        return UserState(system_messages=[], messages=list(message_history or []))

    def set_seed(self, seed: int) -> None:
        return None

    def generate_next_message(
        self, message: Any, state: UserState
    ) -> tuple[UserMessage, UserState]:
        if isinstance(message, Message):
            state.messages.append(message)
        if self._turns == 0:
            content = self._first_message
        else:
            content = self._stop_token
        self._turns += 1
        reply = UserMessage(role="user", content=content, cost=0.0)
        state.messages.append(reply)
        return reply, state


class ScriptedAgentState(BaseModel):
    step_index: int = 0
    variables: dict[str, Any] = Field(default_factory=dict)
    pending_bind: dict[str, str] = Field(default_factory=dict)


_VAR_RE = re.compile(r"\$\{([^}]+)\}")


def _resolve(value: Any, variables: Mapping[str, Any]) -> Any:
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


class ScriptedAgent(HalfDuplexAgent[ScriptedAgentState]):
    """決められた手順（テキスト or ツール呼び出し）をそのまま返すエージェント。"""

    def __init__(
        self,
        tools: Sequence[Tool] | None,
        domain_policy: str,
        script: Sequence[Mapping[str, Any]],
    ) -> None:
        super().__init__(tools=list(tools or []), domain_policy=domain_policy)
        self.script = [dict(step) for step in script]
        self._call_seq = 0

    def get_init_state(
        self, message_history: Optional[list[Message]] = None
    ) -> ScriptedAgentState:
        return ScriptedAgentState()

    def set_seed(self, seed: int) -> None:
        return None

    def _bind_from_tool_message(
        self, message: Any, state: ScriptedAgentState
    ) -> None:
        if not state.pending_bind:
            return
        content: Any = None
        if isinstance(message, ToolMessage):
            try:
                content = json.loads(message.content)
            except (TypeError, ValueError):
                content = None
        elif isinstance(message, MultiToolMessage) and message.tool_messages:
            try:
                content = json.loads(message.tool_messages[-1].content)
            except (TypeError, ValueError):
                content = None
        for name, path in state.pending_bind.items():
            if content is not None:
                try:
                    state.variables[name] = _extract(content, path)
                except (KeyError, IndexError, TypeError, ValueError):
                    pass
        state.pending_bind = {}

    def generate_next_message(
        self, message: Any, state: ScriptedAgentState
    ) -> tuple[AssistantMessage, ScriptedAgentState]:
        self._bind_from_tool_message(message, state)
        if state.step_index >= len(self.script):
            return AssistantMessage.text(content="(script exhausted)", cost=0.0), state

        step = self.script[state.step_index]
        state.step_index += 1

        if "tool" in step:
            self._call_seq += 1
            args = _resolve(step.get("args") or {}, state.variables)
            bind = step.get("bind") or {}
            if bind:
                state.pending_bind = dict(bind)
            tool_call = ToolCall(
                id=f"stub-call-{self._call_seq}",
                name=str(step["tool"]),
                arguments=dict(args),
                requestor="assistant",
            )
            return AssistantMessage(role="assistant", tool_calls=[tool_call]), state

        return AssistantMessage.text(content=str(step.get("content", "")), cost=0.0), state
