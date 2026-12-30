from __future__ import annotations

import json
import re

import pytest

from eccube import reset as bench_reset
from eccube import state
from eccube.chat_client import ChatApiError, ChatClient, new_session_id

UUID_V4_PATTERN = re.compile(
    r"^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$"
)

# plg_ai_chat_assistant_log の列（ChatLogger::log / Entity\ChatLog）。
LOG_COLUMNS = (
    "id, session_id, provider, model, user_message, assistant_reply, tools_used, "
    "response_time_ms, token_input, token_output, error_message, created_at"
)


@pytest.fixture()
def baseline():
    """テスト前の DB をベースラインにして、終了時に DB と揮発状態を戻す。

    reset.restore() は DB 復元に加えて var/cache/*/pools/app/* を消すので、
    チャットが消費したレート制限カウンタもテストごとにリセットされる。
    """
    bench_reset.snapshot()
    yield
    bench_reset.restore()


def fetch_log_rows(session_id: str) -> list[dict]:
    literal = "'" + session_id.replace("'", "''") + "'"
    return state.run_sql_json(
        f"SELECT {LOG_COLUMNS} FROM plg_ai_chat_assistant_log "
        f"WHERE session_id = {literal} ORDER BY id"
    )


def assert_tools_used_matches_log(row: dict, response: dict) -> None:
    raw = row["tools_used"]
    if raw is None:
        assert response["tools_used"] == []
        return
    logged = json.loads(raw) if isinstance(raw, str) else raw
    assert logged == response["tools_used"]


def test_single_turn_returns_reply_tools_used_and_logs_it(baseline) -> None:
    client = ChatClient()
    session_id = new_session_id()
    assert UUID_V4_PATTERN.match(session_id)

    message = "「[bench] 在庫あり商品」の在庫は今いくつありますか？"
    response = client.chat(message, session_id)

    assert response["success"] is True
    assert isinstance(response["reply"], str)
    assert response["reply"].strip() != ""
    assert isinstance(response["tools_used"], list)
    assert all(isinstance(name, str) for name in response["tools_used"])

    rows = fetch_log_rows(session_id)
    assert len(rows) == 1
    row = rows[0]
    assert row["provider"] == "openai"
    assert row["model"] == "gpt-4o"
    assert row["user_message"] == message
    assert row["assistant_reply"] == response["reply"]
    assert row["error_message"] is None
    assert row["response_time_ms"] is not None and row["response_time_ms"] >= 0
    assert row["token_input"] is not None and row["token_input"] > 0
    assert row["token_output"] is not None and row["token_output"] > 0
    assert row["created_at"] is not None
    assert_tools_used_matches_log(row, response)


def test_two_turns_same_session_append_two_log_rows(baseline) -> None:
    """同じ session_id で 2 ターン送ると、同じセッションのログが 2 件増える。

    サーバーは 2 ターン目に ChatLogger::fetchSessionHistory の履歴を
    AI へ渡す（ChatApiController.php:425-446）。履歴が渡ること自体は
    LLM の文面に依存するため、ここでは同一セッションのログ 2 件と
    2 ターン目も成功すること・応答が空でないことで示す。
    """
    client = ChatClient()
    session_id = new_session_id()

    first_message = "こんにちは。1 文で短く挨拶してください。"
    first = client.chat(first_message, session_id)
    assert first["success"] is True
    assert first["reply"].strip() != ""
    assert isinstance(first["tools_used"], list)

    second_message = "ありがとうございます。今の挨拶を踏まえて、もう 1 文だけ付け加えてください。"
    second = client.chat(second_message, session_id)
    assert second["success"] is True
    assert isinstance(second["reply"], str)
    assert len(second["reply"].strip()) >= 5
    assert isinstance(second["tools_used"], list)

    rows = fetch_log_rows(session_id)
    assert len(rows) == 2
    assert [row["user_message"] for row in rows] == [first_message, second_message]
    assert [row["assistant_reply"] for row in rows] == [
        first["reply"],
        second["reply"],
    ]
    assert all(row["error_message"] is None for row in rows)
    assert all(row["token_input"] is not None and row["token_input"] > 0 for row in rows)
    assert all(row["token_output"] is not None and row["token_output"] > 0 for row in rows)
    assert_tools_used_matches_log(rows[0], first)
    assert_tools_used_matches_log(rows[1], second)


def test_web_chat_cannot_place_order_api_contract(baseline) -> None:
    """Web チャット面では注文系ツールが会員 ID なしで呼ばれ、注文できない。

    ツール応答本文（"This tool requires member login (OAuth)."）は
    チャット API の応答にも plg_ai_chat_assistant_log にも残らない
    （tools_used はツール名だけ）。そのためツール応答レベルでは確認できず、
    ここでは API 契約（成功応答の形）と、注文・ドラフトが作られないこと
    （状態投影が不変）を確認する。コード上の根拠は
    Controller/Api/ChatApiController.php:444 と
    Service/ProductToolExecutor.php:116-133。
    """
    client = ChatClient()
    session_id = new_session_id()
    _, before_hash = state.load_projection()

    message = "私の注文履歴を見せてください。それと、在庫あり商品を 1 個注文したいです。"
    response = client.chat(message, session_id)

    assert response["success"] is True
    assert isinstance(response["reply"], str) and response["reply"].strip() != ""
    assert isinstance(response["tools_used"], list)

    rows = fetch_log_rows(session_id)
    assert len(rows) == 1
    assert rows[0]["user_message"] == message
    assert rows[0]["error_message"] is None
    assert_tools_used_matches_log(rows[0], response)

    _, after_hash = state.load_projection()
    assert after_hash == before_hash


def test_empty_message_is_readable_400_error() -> None:
    """400 応答が ChatApiError の status / error から読める（DB は変わらない）。"""
    client = ChatClient()
    with pytest.raises(ChatApiError) as excinfo:
        client.chat("", new_session_id())

    error = excinfo.value
    assert error.status == 400
    assert error.error is not None and "message" in error.error
    assert error.payload is not None and error.payload.get("success") is False
