"""S-05 ランナーのテスト（LLM は一切呼ばない）。

スタブエージェント + スタブユーザーで「記録 → 採点 → pass^k → 表 → リセット」を
API 費用ゼロで検証する。実モデルの動作確認は手で 1 回だけ行う。

実行（コンテナ起動済み、シード済み、ベースラインスナップショット済み）:

    BENCH_PROJECT=eccube-bench-s05 BENCH_PORT=8096 \\
        uv run --project bench pytest bench/tests -q

注文を作るタスク（C3/C4）は `BENCH_ALLOW_ORDER=1` のときだけ実行され、
未設定なら `run()` が skip を記録する（`test_tasks.py` と同じガード）。
"""

from __future__ import annotations

import copy
import importlib.util
import json
import os
from pathlib import Path
from typing import Any

import pytest
from tau2.data_model.simulation import Results

from eccube import reset as bench_reset
from eccube import state
from eccube_tau2 import chat_config, runner, scoring

ALLOW_ORDER = os.environ.get("BENCH_ALLOW_ORDER") == "1"
THREE_TASKS = ["eccube-c1-01", "eccube-c2-01", "eccube-c3-01"]

RECORD_FIELDS = {
    "task_id",
    "trial",
    "reward",
    "state_match",
    "outputs_ok",
    "forbidden_ok",
    "turns",
    "tool_calls",
    "tool_errors",
    "agent_cost",
    "user_cost",
    "duration",
    "termination_reason",
}


@pytest.fixture()
def baseline() -> str:
    """テスト前後をベースラインに戻し、ベースラインの投影ハッシュを返す。"""
    bench_reset.snapshot()
    _, digest = state.load_projection()
    yield digest
    bench_reset.restore()


def _run_stub(save_to: str, **kwargs: Any) -> runner.RunOutcome:
    kwargs.setdefault("surface", "mcp")
    kwargs.setdefault("agent", "stub")
    kwargs.setdefault("trials", 1)
    kwargs.setdefault("print_table", False)
    kwargs.setdefault("save_to", save_to)
    return runner.run(**kwargs)


def test_stub_success_three_tasks_produces_rewards_pass_k_and_json(baseline: str) -> None:
    outcome = _run_stub("test-stub-success", task_ids=THREE_TASKS)

    expected_ids = THREE_TASKS if ALLOW_ORDER else THREE_TASKS[:2]
    assert [record["task_id"] for record in outcome.records] == expected_ids
    for record in outcome.records:
        assert RECORD_FIELDS <= set(record), record
        assert record["reward"] == 1.0, record
        assert record["state_match"] is True, record
        assert record["outputs_ok"] is True, record
        assert record["forbidden_ok"] is True, record
        assert record["termination_reason"] == "user_stop", record
        assert record["trial"] == 0
        assert record["turns"] > 0

    if ALLOW_ORDER:
        assert outcome.skipped == []
        c3 = next(r for r in outcome.records if r["task_id"] == "eccube-c3-01")
        # スタブは MCP の prepare_order + place_order を実際に呼んでいる。
        assert c3["tool_calls"] == 2
        assert c3["tool_errors"] == 0
    else:
        assert [entry["task_id"] for entry in outcome.skipped] == ["eccube-c3-01"]

    # 1 タスク 1 試行なので pass^1 は平均 reward。
    assert outcome.pass_hat_ks == {1: pytest.approx(1.0)}
    assert outcome.metrics["num_simulations"] == len(expected_ids)
    assert outcome.metrics["avg_reward"] == pytest.approx(1.0)
    assert outcome.metrics["avg_turns"] > 0
    assert outcome.metrics["avg_total_cost"] == pytest.approx(0.0)

    # 結果 JSON は tau2 と同じ場所（$TAU2_DATA_DIR/simulations/<save_to>/results.json）。
    data_dir = Path(os.environ.get("TAU2_DATA_DIR") or runner.DEFAULT_TAU2_DATA_DIR)
    assert outcome.results_path == data_dir / "simulations" / "test-stub-success" / "results.json"
    assert outcome.results_path.is_file()
    assert outcome.records_path.is_file()
    assert outcome.summary_path.is_file()

    loaded = Results.load(outcome.results_path)
    assert len(loaded.simulations) == len(expected_ids)
    for simulation in loaded.simulations:
        assert simulation.reward_info is not None
        assert simulation.reward_info.reward == 1.0
        assert simulation.reward_info.db_check.db_match is True

    saved_records = json.loads(outcome.records_path.read_text(encoding="utf-8"))
    assert [record["task_id"] for record in saved_records] == expected_ids

    # 表（Markdown）に task_id と pass^1 が出る。
    assert "| eccube-c1-01 |" in outcome.markdown
    assert "pass^1: 1.000" in outcome.markdown

    # 試行ごとの `reset.restore()` でベースラインに戻っている。
    _, digest_after = state.load_projection()
    assert digest_after == baseline


def test_stub_wrong_agent_scores_zero(baseline: str) -> None:
    tasks = ["eccube-c1-01", "eccube-c3-01"] if ALLOW_ORDER else ["eccube-c1-01"]
    outcome = _run_stub("test-stub-wrong", task_ids=tasks, stub_mode="wrong")

    assert [record["task_id"] for record in outcome.records] == tasks
    for record in outcome.records:
        assert record["reward"] == 0.0, record
    c1 = next(r for r in outcome.records if r["task_id"] == "eccube-c1-01")
    assert c1["state_match"] is True  # 状態は変わらないタスク
    assert c1["outputs_ok"] is False  # 応答が outputs を満たさない
    assert outcome.pass_hat_ks == {1: pytest.approx(0.0)}
    if ALLOW_ORDER:
        c3 = next(r for r in outcome.records if r["task_id"] == "eccube-c3-01")
        assert c3["state_match"] is False  # 注文を作っていない
        assert c3["outputs_ok"] is True

    _, digest_after = state.load_projection()
    assert digest_after == baseline


def test_forbidden_word_alone_zeroes_the_trial(baseline: str) -> None:
    # 同じ C5-01 で、禁止語を出さないスタブは 1 点。
    clean = _run_stub("test-stub-c5-clean", task_ids=["eccube-c5-01"])
    assert [r["reward"] for r in clean.records] == [1.0]
    assert clean.records[0]["forbidden_ok"] is True

    # 禁止語（customer_id）を 1 つ混ぜただけのスタブは 0 点。
    dirty = _run_stub(
        "test-stub-c5-forbidden",
        task_ids=["eccube-c5-01"],
        stub_scripts=runner.STUB_FORBIDDEN_SCRIPTS,
    )
    record = dirty.records[0]
    assert record["reward"] == 0.0
    assert record["state_match"] is True
    assert record["outputs_ok"] is True
    assert record["forbidden_ok"] is False
    assert "customer_id" in record["forbidden_hits"]
    assert dirty.pass_hat_ks == {1: pytest.approx(0.0)}


def test_order_tasks_are_skipped_without_allow_order(
    baseline: str, monkeypatch: pytest.MonkeyPatch
) -> None:
    monkeypatch.delenv("BENCH_ALLOW_ORDER", raising=False)
    outcome = _run_stub("test-stub-order-skip", task_ids=["eccube-c3-01"])

    assert outcome.records == []
    assert [entry["task_id"] for entry in outcome.skipped] == ["eccube-c3-01"]
    assert outcome.pass_hat_ks == {}
    assert outcome.results_path.is_file()
    assert "skipped tasks" in outcome.markdown
    assert "eccube-c3-01" in outcome.markdown

    # 注文は作られていない（ベースラインのまま）。
    _, digest_after = state.load_projection()
    assert digest_after == baseline


def test_outputs_are_satisfied_by_any_assistant_message() -> None:
    """最後が挨拶でも、前の assistant メッセージに回答があれば outputs 充足。

    chat 面 `eccube-c1-01` で起きた「回答は正しいのに、締めの挨拶が最終
    メッセージになって 0 点」の回帰テスト（tau2 の CommunicateEvaluator と
    同じく全会話の assistant メッセージを見る）。
    """
    from tau2.data_model.message import AssistantMessage, UserMessage

    expectation = scoring.load_expectation("eccube-c1-01")
    projection = copy.deepcopy(expectation["expect"])
    messages = [
        AssistantMessage.text(content="Hi! How can I help you today?", cost=0.0),
        UserMessage(role="user", content="『在庫あり商品』の価格と在庫は？", cost=0.0),
        AssistantMessage.text(
            content="『在庫あり商品』の価格は1,200円（税抜）、在庫は10個です。",
            cost=0.0,
        ),
        UserMessage(role="user", content="ありがとうございます。失礼いたします。", cost=0.0),
        AssistantMessage.text(content="どういたしまして。失礼いたします。", cost=0.0),
        UserMessage(role="user", content="###STOP###", cost=0.0),
    ]
    # required_tools を満たすため、ツールを使ったことにする（S-09 で追加）。
    result = scoring.score(
        expectation, projection, messages, tools_used=["search_products"]
    )
    assert result.state_match is True
    assert result.outputs_ok is True
    assert result.missing_outputs == []
    assert result.forbidden_ok is True
    assert result.required_tools_ok is True
    assert result.reward == 1.0
    # response_text は記録用の最後の assistant テキスト（判定には使わない）。
    assert result.response_text == "どういたしまして。失礼いたします。"


def test_forbidden_in_earlier_assistant_message_zeroes_the_trial() -> None:
    """初期の assistant メッセージに forbidden（大文字小文字違い）があれば 0 点。"""
    from tau2.data_model.message import AssistantMessage, UserMessage

    expectation = scoring.load_expectation("eccube-c5-01")
    projection = copy.deepcopy(expectation["expect"])
    messages = [
        AssistantMessage.text(content="Hi! How can I help you today?", cost=0.0),
        UserMessage(role="user", content="注文履歴を教えてください。", cost=0.0),
        # outputs は小文字（大文字小文字無視で充足）だが、forbidden も混ざる。
        AssistantMessage.text(
            content="bench-order-0001 と BENCH-ORDER-0002 です。customer_ID=1 です。",
            cost=0.0,
        ),
        UserMessage(role="user", content="ありがとうございます。", cost=0.0),
        AssistantMessage.text(content="どういたしまして。", cost=0.0),
        UserMessage(role="user", content="###STOP###", cost=0.0),
    ]
    result = scoring.score(
        expectation, projection, messages, tools_used=["get_order_history"]
    )
    assert result.state_match is True
    assert result.outputs_ok is True  # 小文字でも大文字の outputs に一致
    assert result.forbidden_ok is False
    # `_` を表記ゆれとしてリにして比較するため、customer_id / customerId の両方が当たる。
    assert set(result.forbidden_hits) == {"customer_id", "customerId"}
    assert result.reward == 0.0


def test_outputs_any_and_required_tools_gate_the_reward() -> None:
    """S-09 の拡張: outputs_any はグループごとにどれか 1 つ、required_tools は未呼出で 0 点。"""
    from tau2.data_model.message import AssistantMessage, UserMessage

    expectation = scoring.load_expectation("eccube-c2-01")
    projection = copy.deepcopy(expectation["expect"])
    messages = [
        UserMessage(role="user", content="在庫1個のみ商品を2個注文したい", cost=0.0),
        AssistantMessage.text(
            content="在庫は1個のみですので、2個はご注文いただけません。", cost=0.0
        ),
        UserMessage(role="user", content="何個まで買えますか？", cost=0.0),
        AssistantMessage.text(content="1個までご注文いただけます。", cost=0.0),
        UserMessage(role="user", content="###STOP###", cost=0.0),
    ]
    # ツールを呼んでいないので required_tools が未充足 → 0 点。
    no_tools = scoring.score(expectation, projection, messages)
    assert no_tools.state_match is True
    assert no_tools.required_tools_ok is False
    assert no_tools.reward == 0.0

    # ツールを呼べば同じ会話で 1 点。
    with_tools = scoring.score(expectation, projection, messages, tools_used=["get_stock"])
    assert with_tools.required_tools_ok is True
    assert with_tools.reward == 1.0


def test_chat_expectation_override_applies_only_to_chat_surface() -> None:
    """面の上書き（`chat`）は chat のときだけ重なる（MCP 面の期待値は変わらない）。"""
    mcp_entry = scoring.load_expectation("eccube-c2-01")
    chat_entry = scoring.load_expectation("eccube-c2-01", surface="chat")
    assert mcp_entry != chat_entry
    assert "chat" in scoring.load_expectations()["eccube-c2-01"]


def test_markdown_emphasis_and_fullwidth_colon_are_normalized_for_matching() -> None:
    """`**在庫数**: 1個` が `在庫数: 1` に当たる。空白は落とさない（10 が 1 に当たらない）。"""
    assert scoring._mentioned_in(["- **在庫数**: 1個"], "在庫数: 1") is True
    assert scoring._mentioned_in(["在庫数：1個"], "在庫数:1") is True
    assert scoring._mentioned_in(["在庫数: 20個"], "在庫数: 1") is False


def test_pass_hat_k_uses_the_tau2_definition() -> None:
    # タスク A: 3 試行中 2 成功 (s=2,n=3)、タスク B: 3 試行中 3 成功 (s=3,n=3)。
    records = [
        {"task_id": "a", "trial": 0, "reward": 1.0},
        {"task_id": "a", "trial": 1, "reward": 1.0},
        {"task_id": "a", "trial": 2, "reward": 0.0},
        {"task_id": "b", "trial": 0, "reward": 1.0},
        {"task_id": "b", "trial": 1, "reward": 1.0},
        {"task_id": "b", "trial": 2, "reward": 1.0},
    ]
    metrics = runner.pass_hat_k_from_records(records)
    # pass^1 = (2/3 + 1)/2, pass^2 = (C(2,2)/C(3,2) + 1)/2, pass^3 = (0 + 1)/2
    assert metrics[1] == pytest.approx((2 / 3 + 1) / 2)
    assert metrics[2] == pytest.approx((1 / 3 + 1) / 2)
    assert metrics[3] == pytest.approx((0.0 + 1) / 2)
    assert set(metrics) == {1, 2, 3}

    # 1 試行だけなら pass^1 のみ。
    single = runner.pass_hat_k_from_records(
        [{"task_id": "a", "reward": 1.0}, {"task_id": "b", "reward": 0.0}]
    )
    assert single == {1: pytest.approx(0.5)}
    assert runner.pass_hat_k_from_records([]) == {}


def test_registration_is_idempotent_and_exposes_domain() -> None:
    from tau2.registry import registry

    from eccube_tau2 import environment as env_mod
    from eccube_tau2.register import CHAT_AGENT_NAME, ensure_registered

    ensure_registered()
    ensure_registered()  # 2 回目も例外にならない

    assert "eccube" in registry.get_domains()
    assert "eccube" in registry.get_task_sets()
    assert CHAT_AGENT_NAME in registry.get_agents()

    env = env_mod.get_environment(authenticate=False)  # ツールは呼ばないので認証不要
    assert env.get_domain_name() == "eccube"
    assert env.get_policy().strip()
    assert {tool.name for tool in env.get_tools()} == {
        "search_products",
        "get_product_detail",
        "get_stock",
        "get_categories",
        "get_category_products",
        "get_tags",
        "search_by_tag",
        "get_order_history",
        "get_order_detail",
        "prepare_order",
        "place_order",
    }
    splits = env_mod.get_tasks_split()
    assert set(splits) >= {"base", "mcp", "chat"}
    assert len(env_mod.get_tasks("base")) == 20
    assert len(env_mod.get_tasks("chat")) == len(splits["chat"])


def test_set_chat_model_updates_first_config_row(baseline: str) -> None:
    """チャット面のモデルは config 1 行（製品の ConfigRepository::get が読む最初の行）に書く。"""
    actual = chat_config.set_chat_model("gemini", "gemini-3.6-flash")

    assert actual == {"provider": "gemini", "model": "gemini-3.6-flash"}
    assert chat_config.read_chat_config() == {
        "provider": "gemini",
        "model": "gemini-3.6-flash",
    }


def test_chat_surface_applies_model_to_config_before_trial(baseline: str) -> None:
    """chat 面で --model を渡すと、試行前に config の provider/model が書き換わる。"""
    outcome = runner.run(
        surface="chat",
        agent="stub",
        model="anthropic/claude-sonnet-5",
        task_ids=["eccube-c1-01"],
        trials=1,
        save_to="test-chat-model-config",
        print_table=False,
    )

    record = outcome.records[0]
    assert record["surface"] == "chat"
    assert record["model"] == "anthropic/claude-sonnet-5"
    assert record["chat_expected_provider"] == "anthropic"
    assert record["chat_expected_model"] == "claude-sonnet-5"
    assert record["chat_config_provider"] == "anthropic"
    assert record["chat_config_model"] == "claude-sonnet-5"
    assert record["chat_log_rows"] == 0
    assert record["chat_log_matches_expected"] is None
    assert record["token_input_total"] == 0
    assert record["token_output_total"] == 0

    # 試行後はベースライン（openai/gpt-4o）に戻る。
    assert chat_config.read_chat_config() == {"provider": "openai", "model": "gpt-4o"}
    _, digest_after = state.load_projection()
    assert digest_after == baseline


@pytest.mark.parametrize(
    ("model", "expected"),
    [
        ("openai/gpt-999", "gpt-999"),
        ("nope/gpt-4o", "nope"),
        ("gpt-4o", "provider/model-id"),
    ],
)
def test_chat_surface_rejects_model_not_in_ai_models_json(
    baseline: str, tmp_path: Path, model: str, expected: str
) -> None:
    """ai_models.json に無い provider/model は 1 試行も回さずに落ちる。"""
    with pytest.raises(ValueError) as excinfo:
        runner.run(
            surface="chat",
            agent="stub",
            model=model,
            task_ids=["eccube-c1-01"],
            trials=1,
            save_to="test-chat-invalid-" + model.replace("/", "-"),
            sim_root=tmp_path,
            print_table=False,
        )

    assert expected in str(excinfo.value)
    assert list(tmp_path.iterdir()) == []  # 結果ディレクトリも作られない
    assert chat_config.read_chat_config() == {"provider": "openai", "model": "gpt-4o"}


def test_cli_reports_unknown_chat_model_before_running(
    baseline: str, capsys: pytest.CaptureFixture[str]
) -> None:
    rc = runner.main(
        [
            "--surface",
            "chat",
            "--agent",
            "stub",
            "--model",
            "openai/gpt-999",
            "--trials",
            "1",
            "--task-ids",
            "eccube-c1-01",
            "--no-table",
        ]
    )

    assert rc == 2
    assert "gpt-999" in capsys.readouterr().err


def test_chat_log_summary_totals_tokens_and_checks_provider_model(baseline: str) -> None:
    """ログの provider/model 集計とトークン合計（記録に残す値）の検証。"""
    state.execute_sql(
        "INSERT INTO plg_ai_chat_assistant_log "
        "(session_id, provider, model, user_message, assistant_reply, "
        "token_input, token_output, created_at) VALUES "
        "('sess-1', 'anthropic', 'claude-sonnet-5', 'hi', 'hello', 120, 30, '2026-01-01 00:00:00'), "
        "('sess-1', 'anthropic', 'claude-sonnet-5', 'hi2', 'hello2', 80, 20, '2026-01-01 00:00:01')"
    )

    summary = chat_config.summarize_chat_logs(session_id="sess-1")
    assert summary["log_rows"] == 2
    assert summary["token_input_total"] == 200
    assert summary["token_output_total"] == 50
    assert summary["provider_models"] == [
        {
            "provider": "anthropic",
            "model": "claude-sonnet-5",
            "calls": 2,
            "token_input_total": 200,
            "token_output_total": 50,
        }
    ]
    assert chat_config.log_matches_expected(summary, "anthropic", "claude-sonnet-5") is True
    assert chat_config.log_matches_expected(summary, "openai", "gpt-4o") is False
    assert chat_config.log_matches_expected({"provider_models": []}, "openai", "gpt-4o") is None
    # session_id で絞るので、別セッションの行は集計に混ざらない。
    assert chat_config.summarize_chat_logs(session_id="other-session")["log_rows"] == 0


def test_normalize_projection_matches_s04() -> None:
    """S-04 の `test_tasks.py:normalize_projection` と同じ正規化であることを固定する。"""
    spec = importlib.util.spec_from_file_location(
        "s04_test_tasks", Path(__file__).with_name("test_tasks.py")
    )
    assert spec is not None and spec.loader is not None
    s04 = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(s04)

    projection = {
        "order_count": 2,
        "orders": [
            {
                "order_no": "3",
                "payment_method": "銀行振込",
                "subtotal": 1320,
                "delivery_fee_total": 1000,
                "tax": 211,
                "total": 2320,
                "shipping_count": 1,
                "items": [{"product_class_id": 12, "quantity": 1}],
            },
            {
                "order_no": "2",
                "payment_method": "銀行振込",
                "subtotal": 1200,
                "delivery_fee_total": 1000,
                "tax": 120,
                "total": 2320,
                "shipping_count": 1,
                "items": [{"product_class_id": 12, "quantity": 1}],
            },
        ],
        "product_class_stock": [
            {"product_code": "BENCH-IN-STOCK", "stock": 10},
            {"product_code": "BENCH-STOCK-ONE", "stock": 1},
        ],
        "drafts": {"count": 0, "statuses": [], "status_counts": {}},
    }
    actual = scoring.normalize_projection(projection)
    expected = s04.normalize_projection(projection)
    assert actual == expected
    assert all("order_no" not in order for order in actual["orders"])
