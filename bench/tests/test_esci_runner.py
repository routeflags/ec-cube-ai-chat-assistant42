from __future__ import annotations

import json
import sys
import types
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

import pytest

from esci import dataset, runner, scoring

from esci_helpers import write_synthetic_dataset


class FakeLlm(runner.LlmClient):
    """スクリプト化された応答を返す LLM。"""

    def __init__(self, responses: list[runner.LlmResponse]):
        self.responses = list(responses)
        self.calls: list[dict[str, Any]] = []

    def complete(self, messages, **kwargs):
        self.calls.append({"messages": [dict(m) for m in messages], **kwargs})
        if not self.responses:
            return runner.LlmResponse(failure_reason="no_more_responses")
        return self.responses.pop(0)


class FakeChat:
    def __init__(self, replies: list[str]):
        self.replies = list(replies)
        self.messages: list[str] = []

    def chat(self, message: str, session_id: str) -> dict[str, Any]:
        self.messages.append(message)
        if not self.replies:
            return {"success": True, "reply": "", "tools_used": []}
        return {"success": True, "reply": self.replies.pop(0), "tools_used": []}


class FakeMcp:
    def __init__(self, tool_responses: list[Any]):
        self.tool_responses = list(tool_responses)
        self.calls: list[tuple[str, dict[str, Any]]] = []

    def call_tool(self, name: str, arguments=None):
        self.calls.append((name, dict(arguments or {})))
        if not self.tool_responses:
            return []
        return self.tool_responses.pop(0)


@pytest.fixture()
def data_dir(tmp_path: Path) -> Path:
    write_synthetic_dataset(tmp_path)
    return tmp_path


def make_config(tmp_path: Path, **overrides) -> runner.RunConfig:
    defaults = dict(
        surface="random",
        split="test",
        queries=2,
        seed=300,
        trials=1,
        data_dir=str(tmp_path),
        run_dir=str(tmp_path / "run"),
    )
    defaults.update(overrides)
    return runner.RunConfig(**defaults)


class TestParse:
    def test_extracts_codes_in_order_without_duplicates(self):
        text = "1. ESCI-JP-p1\n2. ESCI-JP-p2\n1. ESCI-JP-p1\n"
        codes = runner.parse_ranked_codes(text)
        assert codes == ["ESCI-JP-p1", "ESCI-JP-p2"]

    def test_extracts_from_markdown_and_japanese(self):
        text = "おすすめは **ESCI-JP-p5** と `ESCI-JP-p6` です。"
        ids, strategy = runner.extract_ranked_ids(text)
        assert ids == ["p5", "p6"]
        assert strategy == "codes"

    def test_unknown_code_becomes_fabricated_id(self):
        ids, _ = runner.extract_ranked_ids("ESCI-JP-NOTREAL")
        assert ids == ["NOTREAL"]

    def test_no_codes_returns_parse_error_marker(self):
        ids, strategy = runner.extract_ranked_ids("商品はこちらです")
        assert ids == []
        assert strategy == "none"

    def test_name_matching_when_allowed(self):
        names = {"ワイヤレスイヤホン Bluetooth": "p1", "キッチンタオル": "p4"}
        ids, strategy = runner.extract_ranked_ids(
            "おすすめは キッチンタオル と ワイヤレスイヤホン Bluetooth",
            allow_names=True,
            names=names,
        )
        assert ids == ["p4", "p1"]
        assert strategy == "names"

    def test_bare_product_ids_are_accepted(self):
        # 実測: claude-sonnet-5 は ESCI-JP- を付けずに ASIN だけを並べた
        ids, strategy = runner.extract_ranked_ids(
            "B00LN7GTNG\nB014GMLKTM\n",
            known_ids={"B00LN7GTNG", "B014GMLKTM", "B00G99DM7Y"},
        )
        assert ids == ["B00LN7GTNG", "B014GMLKTM"]
        assert strategy == "ids"

    def test_unknown_bare_token_is_ignored(self):
        ids, strategy = runner.extract_ranked_ids("NOT-A-PRODUCT", known_ids={"B00LN7GTNG"})
        assert ids == []
        assert strategy == "none"

    def test_codes_take_precedence_over_names(self):
        names = {"ワイヤレスイヤホン Bluetooth": "p1"}
        ids, strategy = runner.extract_ranked_ids(
            "ワイヤレスイヤホン Bluetooth より ESCI-JP-p2",
            allow_names=True,
            names=names,
        )
        assert ids == ["p2"]
        assert strategy == "codes"


class TestEcIdResolution:
    def test_ec_cube_numeric_id_and_product_url(self):
        ec = {174: "B0REAL01", 146: "B0REAL02"}
        ids, strategy = runner.extract_ranked_ids(
            "1. ESCI-JP-174\n2. http://localhost:8093/products/detail/146",
            ec_id_map=ec,
            known_ids=set(ec.values()),
        )
        assert ids == ["B0REAL01", "B0REAL02"]
        assert strategy == "codes"

    def test_unknown_ec_id_is_left_as_fabricated(self):
        ids, _ = runner.extract_ranked_ids(
            "https://shop/products/detail/999", ec_id_map={174: "B0REAL01"}
        )
        assert ids == ["999"]

    def test_known_esci_numeric_product_id_wins_over_ec_id(self):
        ids, _ = runner.extract_ranked_ids(
            "ESCI-JP-4295402281",
            ec_id_map={4295402281: "WRONG"},
            known_ids={"4295402281"},
        )
        assert ids == ["4295402281"]


class TestPrompt:
    def test_candidates_prompt_has_no_labels_or_eval_terms(self, data_dir: Path):
        queries, _ = dataset.build_dataset("test", root=data_dir)
        record = queries["q1"]
        order = dataset.assign_candidate_order("q1", record.candidate_ids(), seed=300)
        messages = runner.build_candidates_prompt(
            record.query, record.query_id, [record.candidates[p] for p in order], order
        )
        prompt = "\n".join(m["content"] for m in messages)
        assert "q1" not in prompt
        for needle in ("esci_label", "正解", "ラベル", "E/S/C/I"):
            assert needle not in prompt
        assert prompt.count("ESCI-JP-") >= 4
        assert "ワイヤレスイヤホン Bluetooth" in prompt

    def test_title_only_condition_omits_description(self, data_dir: Path):
        queries, _ = dataset.build_dataset("test", root=data_dir)
        record = queries["q1"]
        order = record.candidate_ids()
        messages = runner.build_candidates_prompt(
            record.query, record.query_id, [record.candidates[p] for p in order], order,
            condition="title-only",
        )
        prompt = messages[-1]["content"]
        assert "ノイズキャンセリング" not in prompt

    def test_full_condition_includes_description(self, data_dir: Path):
        queries, _ = dataset.build_dataset("test", root=data_dir)
        record = queries["q1"]
        order = record.candidate_ids()
        messages = runner.build_candidates_prompt(
            record.query, record.query_id, [record.candidates[p] for p in order], order,
            condition="title+full",
        )
        assert "ノイズキャンセリング" in messages[-1]["content"]


class TestBaselineSurfaces:
    @pytest.mark.parametrize("surface", ["random", "bm25-title", "bm25-full"])
    def test_baseline_records_and_determinism(self, data_dir: Path, tmp_path: Path, surface):
        config = make_config(tmp_path, surface=surface)
        first = runner.run(config)
        rows_first = first["records"]
        second = runner.run(config)
        rows_second = second["records"]
        assert len(rows_first) == 2
        for record in rows_first:
            assert record["failure_reason"] is None
            assert record["surface"] == surface
            assert record["track"] == "A"
            assert record["complete_ranking"] is True
            assert sorted(record["ranked_product_ids"]) == list(record["ground_truth"])
            assert record["cost_usd"] == 0.0
            assert "esci_repo_ndcg" in record["metrics"]
        assert [r["ranked_product_ids"] for r in rows_first] == [
            r["ranked_product_ids"] for r in rows_second
        ]

    def test_manifest_records_query_ids_candidates_and_schemes(self, data_dir: Path, tmp_path: Path):
        result = runner.run(make_config(tmp_path, surface="bm25-title"))
        manifest = json.loads((Path(result["run_dir"]) / "manifest.json").read_text(encoding="utf-8"))
        assert manifest["query_ids"] == ["q1", "q2"]
        assert sorted(manifest["candidate_sets"]["q1"]) == ["p1", "p2", "p3", "p4"]
        assert manifest["scoring"]["relevant_labels"] == ["E"]
        assert manifest["run"]["surface"] == "bm25-title"
        assert manifest["product_map"]["p1"] == "ESCI-JP-p1"
        assert manifest["catalog"]["synthetic"]["price"] == 1000

    def test_selection_with_seed_is_recorded(self, data_dir: Path, tmp_path: Path):
        config = make_config(tmp_path, surface="random", queries=1, seed=300)
        result = runner.run(config)
        assert result["manifest"]["query_ids"] == dataset.select_queries(["q1", "q2"], 1, seed=300)


class TestLlmCandidateSurface:
    def test_parses_response_and_records_metrics(self, data_dir: Path, tmp_path: Path):
        fake = FakeLlm(
            [
                runner.LlmResponse(text="ESCI-JP-p1\nESCI-JP-p3\nESCI-JP-p2\nESCI-JP-p4", input_tokens=100, output_tokens=20, cost_usd=0.01),
                runner.LlmResponse(text="ESCI-JP-p5\nESCI-JP-p6", input_tokens=80, output_tokens=10, cost_usd=0.008),
            ]
        )
        config = make_config(tmp_path, surface="llm-candidates", model="openai/gpt-4o", queries=2)
        result = runner.run(config, context=runner.RunContext(llm=fake))
        records = result["records"]
        assert len(records) == 2
        assert records[0]["failure_reason"] is None
        assert records[0]["metrics"]["esci_repo_ndcg"] == pytest.approx(1.0)
        assert records[0]["tokens"] == {"input": 100, "output": 20}
        assert records[0]["cost_usd"] == pytest.approx(0.01)
        assert records[0]["model"] == "openai/gpt-4o"
        assert fake.calls[0]["model"] == "openai/gpt-4o"
        assert fake.calls[0]["seed"] == 300

    def test_two_trials_record_trial_index(self, data_dir: Path, tmp_path: Path):
        response = runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2 ESCI-JP-p3 ESCI-JP-p4")
        fake = FakeLlm([response, response, response, response])
        config = make_config(tmp_path, surface="llm-candidates", queries=2, trials=2)
        result = runner.run(config, context=runner.RunContext(llm=fake))
        assert sorted((r["query_id"], r["trial"]) for r in result["records"]) == [
            ("q1", 0),
            ("q1", 1),
            ("q2", 0),
            ("q2", 1),
        ]

    def test_api_failure_scores_zero_and_is_in_denominator(self, data_dir: Path, tmp_path: Path):
        fake = FakeLlm(
            [
                runner.LlmResponse(failure_reason="api_error: Timeout"),
                runner.LlmResponse(text="ESCI-JP-p5\nESCI-JP-p6"),
            ]
        )
        config = make_config(tmp_path, surface="llm-candidates", queries=2)
        result = runner.run(config, context=runner.RunContext(llm=fake))
        failed = next(r for r in result["records"] if r["query_id"] == "q1")
        ok = next(r for r in result["records"] if r["query_id"] == "q2")
        assert failed["failure_reason"].startswith("api_error")
        assert failed["metrics"]["esci_repo_ndcg"] == 0.0
        assert ok["metrics"]["esci_repo_ndcg"] == pytest.approx(1.0)
        row = next(r for r in result["summary"] if r["surface"] == "llm-candidates")
        assert row["n_records"] == 2
        assert row["n_failed"] == 1
        assert row["all.esci_repo_ndcg"] == pytest.approx(0.5)
        assert row["completed.esci_repo_ndcg"] == pytest.approx(1.0)

    def test_parse_error_is_recorded(self, data_dir: Path, tmp_path: Path):
        fake = FakeLlm([runner.LlmResponse(text="商品はこちらです"), runner.LlmResponse(text="")])
        config = make_config(tmp_path, surface="llm-candidates", queries=2)
        result = runner.run(config, context=runner.RunContext(llm=fake))
        assert {r["failure_reason"] for r in result["records"]} == {"empty_ranking", "empty_output"}
        assert all(r["metrics"]["esci_repo_ndcg"] == 0.0 for r in result["records"])

    def test_raw_logs_are_saved_locally(self, data_dir: Path, tmp_path: Path):
        fake = FakeLlm([runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2 ESCI-JP-p3 ESCI-JP-p4")])
        config = make_config(tmp_path, surface="llm-candidates", queries=1)
        result = runner.run(config, context=runner.RunContext(llm=fake))
        raw_files = list((Path(result["run_dir"]) / "raw").glob("*.json"))
        assert len(raw_files) == 1
        payload = json.loads(raw_files[0].read_text(encoding="utf-8"))
        assert payload[0]["query_id"] == result["records"][0]["query_id"]


class TestTrackBSurfaces:
    def _context(self, **kwargs):
        # 合成データの p1..p6 に EC-CUBE の商品 ID を振る
        ec_map = {101: "p1", 102: "p2", 103: "p3", 104: "p4", 105: "p5", 106: "p6"}
        return runner.RunContext(ec_id_map=ec_map, **kwargs)

    def test_ec_cube_standard_maps_ec_ids_to_product_ids(self, data_dir: Path, tmp_path: Path):
        mcp = FakeMcp(
            [
                [{"id": 102, "name": "x"}, {"id": 101, "name": "y"}],
                [{"id": 105, "name": "z"}],
            ]
        )
        config = make_config(tmp_path, surface="ec-cube-standard", queries=2, seed_fixtures=False)
        result = runner.run(config, context=self._context(mcp_client=mcp))
        q1 = next(r for r in result["records"] if r["query_id"] == "q1")
        assert q1["ranked_product_ids"] == ["p2", "p1"]
        assert q1["track"] == "B"
        assert q1["tool_calls"] == 1
        assert q1["tool_call_names"] == ["search_products"]
        assert q1["metrics"]["unjudged_rate"] == 0.0
        assert mcp.calls[0][0] == "search_products"
        assert mcp.calls[0][1]["keyword"] == "ワイヤレス イヤホン"

    def test_track_b_unjudged_rate_is_not_treated_as_I(self, data_dir: Path, tmp_path: Path):
        # q1 の検索が p1 (E) と p5（カタログ内だが q1 では未注釈）を返した。
        mcp = FakeMcp([[{"id": 101}, {"id": 105}], []])
        config = make_config(tmp_path, surface="ec-cube-standard", queries=2, seed_fixtures=False)
        result = runner.run(config, context=self._context(mcp_client=mcp))
        q1 = next(r for r in result["records"] if r["query_id"] == "q1")
        # Track B の candidate_ids はカタログ全体（p1..p6）なので p5 は未判定（I ではない）
        assert q1["metrics"]["unjudged_rate"] == pytest.approx(0.5)
        assert q1["metrics"]["fabricated_id_rate"] == 0.0
        assert q1["metrics"]["esci_repo_ndcg"] > 0.9  # p5 は I 扱いで減点されない

    def test_ec_cube_standard_mcp_error_is_recorded(self, data_dir: Path, tmp_path: Path):
        mcp = FakeMcp([{"error": "unauthorized"}, {"error": "unauthorized"}])
        config = make_config(tmp_path, surface="ec-cube-standard", queries=2, seed_fixtures=False)
        result = runner.run(config, context=self._context(mcp_client=mcp))
        assert all(r["failure_reason"].startswith("mcp_error") for r in result["records"])

    def test_mcp_llm_tool_loop(self, data_dir: Path, tmp_path: Path):
        tool_calls = [
            {"id": "c1", "name": "search_products", "arguments": {"keyword": "ワイヤレス イヤホン"}}
        ]
        fake = FakeLlm(
            [
                runner.LlmResponse(text="", tool_calls=tool_calls, input_tokens=50, output_tokens=5, cost_usd=0.001),
                runner.LlmResponse(text="ESCI-JP-p1\nESCI-JP-p2\nESCI-JP-p3\nESCI-JP-p4", input_tokens=80, output_tokens=20, cost_usd=0.002),
                runner.LlmResponse(text="ESCI-JP-p5\nESCI-JP-p6", input_tokens=60, output_tokens=10, cost_usd=0.001),
            ]
        )
        mcp = FakeMcp([[{"id": 101, "name": "ワイヤレスイヤホン"}], []])
        tools = [
            {"name": "search_products", "description": "search", "inputSchema": {"type": "object", "properties": {"keyword": {"type": "string"}}}},
            {"name": "place_order", "description": "order", "inputSchema": {"type": "object", "properties": {}}},
        ]
        context = self._context(llm=fake, mcp_client=mcp, mcp_tools=tools)
        config = make_config(tmp_path, surface="mcp+llm", queries=2, seed_fixtures=False)
        result = runner.run(config, context=context)
        q1 = next(r for r in result["records"] if r["query_id"] == "q1")
        assert q1["failure_reason"] is None
        assert q1["tool_calls"] == 1
        assert q1["tool_call_names"] == ["search_products"]
        assert q1["tokens"] == {"input": 130, "output": 25}
        assert q1["cost_usd"] == pytest.approx(0.003)
        # 注文系ツールは litellm に渡さない
        sent_tools = fake.calls[0]["tools"]
        assert [t["function"]["name"] for t in sent_tools] == ["search_products"]

    def test_mcp_llm_without_mcp_tools_is_a_failure(self, data_dir: Path, tmp_path: Path):
        # tools/list が空のまま進むと「ツールなしの LLM」を測ってしまう（実測の事故）。
        # 黙って測らず、失敗として記録する。
        fake = FakeLlm([])
        context = self._context(llm=fake, mcp_client=FakeMcp([]), mcp_tools=[])
        config = make_config(tmp_path, surface="mcp+llm", queries=2, seed_fixtures=False)
        result = runner.run(config, context=context)
        assert all(r["failure_reason"] == "no_mcp_tools" for r in result["records"])
        assert all(r["tool_calls"] == 0 for r in result["records"])
        assert fake.calls == []

    def test_mcp_llm_without_tool_call_returns_text_ranking(self, data_dir: Path, tmp_path: Path):
        fake = FakeLlm([
            runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2 ESCI-JP-p3 ESCI-JP-p4"),
            runner.LlmResponse(text="ESCI-JP-p5 ESCI-JP-p6"),
        ])
        tools = [{"name": "search_products", "description": "search", "inputSchema": {"type": "object"}}]
        context = self._context(llm=fake, mcp_client=FakeMcp([]), mcp_tools=tools)
        config = make_config(tmp_path, surface="mcp+llm", queries=2, seed_fixtures=False)
        result = runner.run(config, context=context)
        assert all(r["failure_reason"] is None for r in result["records"])
        assert all(r["tool_calls"] == 0 for r in result["records"])

    def test_malformed_repeated_code_does_not_crash_run(self, data_dir: Path, tmp_path: Path):
        # 実測: モデルが "ESCI-JP-ESCI-JP-..." を出力し、2460 文字のコードとして
        # records 生成で ValueError → run 全体が落ちた（S4）。抽出側で長さを制限し、
        # 記録生成の失敗でも記録を残す。
        fake = FakeLlm([
            runner.LlmResponse(text="ESCI-JP-" * 300),
            runner.LlmResponse(text="ESCI-JP-p1"),
        ])
        config = make_config(tmp_path, surface="llm-candidates", queries=2, seed_fixtures=False)
        result = runner.run(config, context=runner.RunContext(llm=fake))
        assert len(result["records"]) == 2
        assert all(len(c) <= 80 for r in result["records"] for c in r["ranked_product_codes"])
        assert all("record_error" not in (r["failure_reason"] or "") for r in result["records"])

    def test_mcp_llm_rejects_disallowed_tool_without_calling_mcp(
        self, data_dir: Path, tmp_path: Path
    ):
        # モデルが許可外の注文系ツールを返しても実 MCP は呼ばない（回帰）。
        fake = FakeLlm(
            [
                runner.LlmResponse(
                    text="",
                    tool_calls=[{"id": "c1", "name": "place_order", "arguments": {}}],
                )
            ]
        )
        mcp = FakeMcp([])
        tools = [
            {"name": "search_products", "description": "search", "inputSchema": {"type": "object"}},
            {"name": "place_order", "description": "order", "inputSchema": {"type": "object"}},
        ]
        context = self._context(llm=fake, mcp_client=mcp, mcp_tools=tools)
        config = make_config(tmp_path, surface="mcp+llm", queries=1, seed_fixtures=False)
        result = runner.run(config, context=context)
        record = result["records"][0]
        assert mcp.calls == []
        assert record["failure_reason"] == "disallowed_tool: place_order"
        assert record["tool_call_names"] == ["place_order"]
        assert record["metrics"]["esci_repo_ndcg"] == 0.0

    def test_mcp_llm_uses_same_call_id_and_copies_raw_messages(
        self, data_dir: Path, tmp_path: Path
    ):
        # call.id が無いときも assistant と tool で同じ ID を使い、raw ログは
        # ステップ時点の messages をスナップショットする。
        fake = FakeLlm(
            [
                runner.LlmResponse(
                    text="",
                    tool_calls=[{"name": "search_products", "arguments": {"keyword": "x"}}],
                ),
                runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2 ESCI-JP-p3 ESCI-JP-p4"),
            ]
        )
        mcp = FakeMcp([[{"id": 101}]])
        tools = [{"name": "search_products", "description": "search", "inputSchema": {"type": "object"}}]
        context = self._context(llm=fake, mcp_client=mcp, mcp_tools=tools)
        config = make_config(tmp_path, surface="mcp+llm", queries=1, seed_fixtures=False)
        result = runner.run(config, context=context)
        assert result["records"][0]["failure_reason"] is None
        second_messages = fake.calls[1]["messages"]
        assistant = next(m for m in second_messages if m.get("role") == "assistant")
        tool = next(m for m in second_messages if m.get("role") == "tool")
        assert assistant["tool_calls"][0]["id"] == tool["tool_call_id"]
        raw_files = list((Path(result["run_dir"]) / "raw").glob("*.json"))
        payload = json.loads(raw_files[0].read_text(encoding="utf-8"))
        assert len(payload) == 2
        assert len(payload[0]["messages"]) == 2  # system + user（tool 応答前）
        assert len(payload[1]["messages"]) == 4  # + assistant + tool

    def test_chat_llm_parses_codes_then_names(self, data_dir: Path, tmp_path: Path):
        chat = FakeChat(
            [
                "おすすめ順です:\nESCI-JP-p2\nESCI-JP-p1",
                "おすすめは ロードシューズ ランニング です。",
            ]
        )
        config = make_config(tmp_path, surface="chat+llm", queries=2, seed_fixtures=False)
        result = runner.run(config, context=self._context(chat_client=chat))
        q1 = next(r for r in result["records"] if r["query_id"] == "q1")
        q2 = next(r for r in result["records"] if r["query_id"] == "q2")
        assert q1["ranked_product_ids"] == ["p2", "p1"]
        assert q1["parse_strategy"] == "codes"
        assert q2["ranked_product_ids"] == ["p5"]
        assert q2["parse_strategy"] == "names"
        assert "検索クエリ: ワイヤレス イヤホン" in chat.messages[0]

    def test_chat_error_is_recorded(self, data_dir: Path, tmp_path: Path):
        class BrokenChat:
            def chat(self, message, session_id):
                raise RuntimeError("HTTP 500")

        config = make_config(tmp_path, surface="chat+llm", queries=2, seed_fixtures=False)
        result = runner.run(config, context=self._context(chat_client=BrokenChat()))
        assert all(r["failure_reason"].startswith("chat_error") for r in result["records"])


class TestReporting:
    def test_summary_files_and_report_command(self, data_dir: Path, tmp_path: Path):
        config = make_config(tmp_path, surface="random")
        result = runner.run(config)
        run_dir = Path(result["run_dir"])
        for name in ("manifest.json", "records.jsonl", "summary.csv", "summary.md", "summary.json"):
            assert (run_dir / name).is_file(), name
        records = runner.load_records(run_dir)
        assert len(records) == 2
        # 再集計しても同じ件数
        assert runner.main(["report", "--run-dir", str(run_dir)]) == 0
        summary = json.loads((run_dir / "summary.json").read_text(encoding="utf-8"))
        assert summary[0]["n_records"] == 2
        assert summary[0]["surface"] == "random"

    def test_summarize_groups_by_surface_model_condition(self):
        base = {
            "track": "A",
            "surface": "llm-candidates",
            "model": "openai/gpt-4o",
            "condition": "title-only",
            "failure_reason": None,
            "metrics": {"esci_repo_ndcg": 1.0},
        }
        other = {**base, "model": "gemini/gemini-3.6-flash"}
        rows = runner.summarize_records([base, other])
        assert len(rows) == 2
        assert {row["model"] for row in rows} == {"openai/gpt-4o", "gemini/gemini-3.6-flash"}

    def test_empty_records_do_not_crash(self, tmp_path: Path):
        rows = runner.write_summary(tmp_path, [])
        assert rows == []
        assert (tmp_path / "summary.md").is_file()


class TestQualityMetrics:
    _TOOLS = [
        {
            "name": "search_products",
            "description": "search",
            "inputSchema": {"type": "object", "properties": {"keyword": {"type": "string"}}},
        }
    ]

    @staticmethod
    def _ec_context(**kwargs):
        ec_map = {101: "p1", 102: "p2", 103: "p3", 104: "p4", 105: "p5", 106: "p6"}
        return runner.RunContext(ec_id_map=ec_map, **kwargs)

    @staticmethod
    def _tool_call(call_id: str = "c1") -> runner.LlmResponse:
        return runner.LlmResponse(
            text="",
            tool_calls=[
                {"id": call_id, "name": "search_products", "arguments": {"keyword": "x"}}
            ],
        )

    def test_summarize_records_latency_cost_and_ranked_counts(self):
        base = {
            "track": "B",
            "surface": "mcp+llm",
            "model": "openai/gpt-6-luna",
            "condition": "title-only",
            "failure_reason": None,
        }
        records = [
            {**base, "duration_ms": 100, "cost_usd": 0.01, "n_ranked": 4},
            {**base, "duration_ms": 200, "cost_usd": 0.02, "n_ranked": 0},
            {**base, "duration_ms": 300, "cost_usd": 0.0, "n_ranked": 2},
            {**base, "duration_ms": 400, "cost_usd": 0.01, "n_ranked": 0},
        ]
        rows = runner.summarize_records(records)
        assert len(rows) == 1
        row = rows[0]
        assert row["n_records"] == 4
        assert row["duration_ms_mean"] == pytest.approx(250.0)
        assert row["duration_ms_p50"] == pytest.approx(250.0)
        assert row["duration_ms_p95"] == pytest.approx(385.0)
        assert row["cost_usd_total"] == pytest.approx(0.04)
        assert row["cost_per_query"] == pytest.approx(0.01)
        assert row["ranked_count_mean"] == pytest.approx(1.5)
        assert row["ranked_count_median"] == pytest.approx(1.0)
        assert row["ranked_count_zero_rate"] == pytest.approx(0.5)
        assert row["first_search_n"] == 0
        assert row["first_search_ndcg"] is None

    def test_failures_are_included_in_latency_and_cost_denominator(self):
        base = {"track": "B", "surface": "chat+llm", "model": "m", "condition": "c"}
        records = [
            {**base, "duration_ms": 1000, "cost_usd": 0.03, "n_ranked": 3, "failure_reason": None},
            {**base, "duration_ms": 9000, "cost_usd": 0.0, "n_ranked": 0, "failure_reason": "timeout"},
        ]
        row = runner.summarize_records(records)[0]
        assert row["n_failed"] == 1
        assert row["duration_ms_mean"] == pytest.approx(5000.0)
        assert row["cost_usd_total"] == pytest.approx(0.03)
        assert row["cost_per_query"] == pytest.approx(0.015)
        assert row["ranked_count_zero_rate"] == pytest.approx(0.5)

    def test_mcp_llm_first_search_ndcg(self, data_dir: Path, tmp_path: Path):
        fake = FakeLlm(
            [
                self._tool_call(),
                runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2"),
                self._tool_call(),
                runner.LlmResponse(text="ESCI-JP-p5"),
            ]
        )
        # q1 は `id`（EC-CUBE 商品 ID）、q2 は `product_code` から解決する
        mcp = FakeMcp([[{"id": 102}, {"id": 101}, {"id": 103}], [{"product_code": "ESCI-JP-p5"}]])
        context = self._ec_context(llm=fake, mcp_client=mcp, mcp_tools=self._TOOLS)
        config = make_config(tmp_path, surface="mcp+llm", queries=2, seed_fixtures=False)
        result = runner.run(config, context=context)
        q1 = next(r for r in result["records"] if r["query_id"] == "q1")
        q2 = next(r for r in result["records"] if r["query_id"] == "q2")
        qrels_q1 = {"p1": "E", "p2": "S", "p3": "C", "p4": "I"}
        expected = scoring.ndcg(["p2", "p1", "p3"], qrels_q1, scoring.ESCI_REPO_NDCG)
        assert q1["first_search_product_ids"] == ["p2", "p1", "p3"]
        assert q1["first_search_ndcg"] == pytest.approx(expected)
        assert q2["first_search_product_ids"] == ["p5"]
        assert q2["first_search_ndcg"] == pytest.approx(1.0)
        row = result["summary"][0]
        assert row["first_search_n"] == 2
        assert row["first_search_ndcg"] == pytest.approx((expected + 1.0) / 2)
        # 既存の採点（最終回答の順位）は変わらない
        assert q1["metrics"]["esci_repo_ndcg"] == pytest.approx(
            scoring.ndcg(["p1", "p2"], qrels_q1, scoring.ESCI_REPO_NDCG)
        )

    def test_mcp_llm_first_search_zero_then_three_is_null(self, data_dir: Path, tmp_path: Path):
        # 初回の成功した検索が 0 件なら null（2 回目に 3 件返っても採用しない）
        fake = FakeLlm(
            [
                self._tool_call("c1"),
                self._tool_call("c2"),
                runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2"),
                self._tool_call("c1"),
                self._tool_call("c2"),
                runner.LlmResponse(text="ESCI-JP-p5"),
            ]
        )
        mcp = FakeMcp(
            [
                [],
                [{"id": 101}, {"id": 102}, {"id": 103}],
                [],
                [{"id": 105}],
            ]
        )
        context = self._ec_context(llm=fake, mcp_client=mcp, mcp_tools=self._TOOLS)
        config = make_config(tmp_path, surface="mcp+llm", queries=2, seed_fixtures=False)
        result = runner.run(config, context=context)
        for record in result["records"]:
            assert record["failure_reason"] is None
            assert record["tool_calls"] == 2
            assert record["first_search_product_ids"] == []
            assert record["first_search_ndcg"] is None
        row = result["summary"][0]
        assert row["first_search_n"] == 0
        assert row["first_search_ndcg"] is None

    def test_mcp_llm_first_search_skips_error_response(self, data_dir: Path, tmp_path: Path):
        fake = FakeLlm(
            [
                self._tool_call("c1"),
                self._tool_call("c2"),
                runner.LlmResponse(text="ESCI-JP-p1"),
                self._tool_call("c1"),
                self._tool_call("c2"),
                runner.LlmResponse(text="ESCI-JP-p5"),
            ]
        )
        mcp = FakeMcp(
            [
                {"error": "temporary"},
                [{"product_id": "p1"}],
                {"error": "temporary"},
                [{"id": 105}],
            ]
        )
        context = self._ec_context(llm=fake, mcp_client=mcp, mcp_tools=self._TOOLS)
        config = make_config(tmp_path, surface="mcp+llm", queries=2, seed_fixtures=False)
        result = runner.run(config, context=context)
        q1 = next(r for r in result["records"] if r["query_id"] == "q1")
        q2 = next(r for r in result["records"] if r["query_id"] == "q2")
        qrels_q1 = {"p1": "E", "p2": "S", "p3": "C", "p4": "I"}
        assert q1["first_search_product_ids"] == ["p1"]
        assert q1["first_search_ndcg"] == pytest.approx(
            scoring.ndcg(["p1"], qrels_q1, scoring.ESCI_REPO_NDCG)
        )
        assert q2["first_search_product_ids"] == ["p5"]
        assert q2["first_search_ndcg"] == pytest.approx(1.0)
        assert result["summary"][0]["first_search_n"] == 2

    def test_track_b_judged_only_and_summary_sections(self, data_dir: Path, tmp_path: Path):
        # q1 は未判定 p5 を 1 位に置いてから p1(E) を返す。
        mcp = FakeMcp([[{"id": 105}, {"id": 101}], [{"id": 105}]])
        config = make_config(tmp_path, surface="ec-cube-standard", queries=2, seed_fixtures=False)
        result = runner.run(config, context=self._ec_context(mcp_client=mcp))
        q1 = next(r for r in result["records"] if r["query_id"] == "q1")
        assert q1["ranked_product_ids"] == ["p5", "p1"]
        qrels_q1 = {"p1": "E", "p2": "S", "p3": "C", "p4": "I"}
        regular_q1 = scoring.ndcg(["p5", "p1"], qrels_q1, scoring.ESCI_REPO_NDCG)
        judged_q1 = scoring.ndcg(["p1"], qrels_q1, scoring.ESCI_REPO_NDCG)
        assert regular_q1 < judged_q1 < 1.0
        assert q1["metrics"]["esci_repo_ndcg"] == pytest.approx(regular_q1)
        assert q1["metrics"]["judged_only.esci_repo_ndcg"] == pytest.approx(judged_q1)
        assert q1["metrics"]["judged_only.esci_challenge_ndcg"] == pytest.approx(
            scoring.ndcg(["p1"], qrels_q1, scoring.ESCI_CHALLENGE_NDCG)
        )
        # first_search は mcp+llm のみ。ec-cube-standard は未計測（null）
        assert q1["first_search_product_ids"] is None
        assert q1["first_search_ndcg"] is None
        run_dir = Path(result["run_dir"])
        summary = json.loads((run_dir / "summary.json").read_text(encoding="utf-8"))
        row = summary[0]
        assert row["all.esci_repo_ndcg"] == pytest.approx((regular_q1 + 1.0) / 2)
        assert row["all.judged_only.esci_repo_ndcg"] == pytest.approx((judged_q1 + 1.0) / 2)
        qrels_q2 = {"p5": "E", "p6": "I"}
        challenge_mean = (
            scoring.ndcg(["p1"], qrels_q1, scoring.ESCI_CHALLENGE_NDCG)
            + scoring.ndcg(["p5"], qrels_q2, scoring.ESCI_CHALLENGE_NDCG)
        ) / 2
        assert row["all.judged_only.esci_challenge_ndcg"] == pytest.approx(challenge_mean)
        md = (run_dir / "summary.md").read_text(encoding="utf-8")
        assert "| track | surface | model | condition | n | 失敗 | ESCI repo nDCG |" in md
        assert "judged-only repo nDCG" in md
        assert "初回検索 nDCG" in md
        csv_header = (run_dir / "summary.csv").read_text(encoding="utf-8").splitlines()[0]
        assert csv_header.startswith(
            "track,surface,model,condition,n_records,n_completed,n_failed,all.esci_repo_ndcg"
        )
        assert "all.judged_only.esci_repo_ndcg" in csv_header
        assert "duration_ms_p95" in csv_header
        assert "first_search_ndcg" in csv_header

    def test_random_run_writes_quality_metrics_to_summary_files(
        self, data_dir: Path, tmp_path: Path
    ):
        result = runner.run(make_config(tmp_path, surface="random"))
        run_dir = Path(result["run_dir"])
        row = json.loads((run_dir / "summary.json").read_text(encoding="utf-8"))[0]
        assert row["cost_usd_total"] == 0.0
        assert row["cost_per_query"] == 0.0
        assert row["duration_ms_p50"] is not None
        assert row["duration_ms_p95"] >= row["duration_ms_p50"]
        # q1=4 件、q2=2 件（乱数順は全候補を返す）
        assert row["ranked_count_mean"] == pytest.approx(3.0)
        assert row["ranked_count_median"] == pytest.approx(3.0)
        assert row["ranked_count_zero_rate"] == 0.0
        assert row["first_search_n"] == 0
        assert row["all.judged_only.esci_repo_ndcg"] is not None
        md = (run_dir / "summary.md").read_text(encoding="utf-8")
        assert "所要 p50 ms" in md
        assert "費用合計 $" in md

    def test_chat_surface_first_search_is_null(self, data_dir: Path, tmp_path: Path):
        chat = FakeChat(["ESCI-JP-p1\nESCI-JP-p2", "ESCI-JP-p5"])
        config = make_config(tmp_path, surface="chat+llm", queries=2, seed_fixtures=False)
        result = runner.run(config, context=self._ec_context(chat_client=chat))
        for record in result["records"]:
            assert record["first_search_product_ids"] is None
            assert record["first_search_ndcg"] is None
        row = result["summary"][0]
        assert row["first_search_n"] == 0
        assert row["first_search_ndcg"] is None


class TestAppend:
    def test_append_merges_surfaces_and_overwrites_same_key(self, data_dir: Path, tmp_path: Path):
        first = runner.run(make_config(tmp_path, surface="random"))
        second = runner.run(make_config(tmp_path, surface="bm25-title", append=True))
        records = runner.load_records(Path(second["run_dir"]))
        assert len(records) == 4
        assert {r["surface"] for r in records} == {"random", "bm25-title"}
        # 同じキー（同一面）を追記すると上書きされる
        runner.run(make_config(tmp_path, surface="random", append=True))
        records = runner.load_records(Path(first["run_dir"]))
        assert len(records) == 4


class FakeEnv:
    """EC-CUBE 環境のうち runner が使う部分だけの偽物。"""

    def __init__(self, *, tokens=(120, 30), provider_models=None, id_map=None):
        self.applied: list[tuple[str, str]] = []
        self.override_written = 0
        self.tokens = tokens
        self.provider_models = provider_models
        self.id_map = id_map or {"ESCI-JP-p1": 101, "ESCI-JP-p2": 102, "ESCI-JP-p3": 103,
                                  "ESCI-JP-p4": 104, "ESCI-JP-p5": 105, "ESCI-JP-p6": 106}

    def write_ai_models_override(self):
        self.override_written += 1
        return Path("/tmp/ai_models.json")

    def set_chat_model(self, provider, model_id):
        self.applied.append((provider, model_id))
        return {"provider": provider, "model": model_id}

    def seed(self, path):  # noqa: ARG002
        return "seed ok"

    def snapshot(self):
        return "snap"

    def product_id_map(self):
        return dict(self.id_map)

    def chat_log_for_session(self, session_id):
        if self.provider_models is None:
            return {"calls": 0, "token_input": 0, "token_output": 0, "provider_models": []}
        return {
            "calls": 1,
            "token_input": self.tokens[0],
            "token_output": self.tokens[1],
            "provider_models": self.provider_models,
        }


class TestGpt6ModelSettings:
    def test_manifest_records_gpt6_settings(self, data_dir: Path, tmp_path: Path):
        fake = FakeLlm([runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2 ESCI-JP-p3 ESCI-JP-p4")])
        config = make_config(
            tmp_path,
            surface="llm-candidates",
            model="openai/gpt-6-luna",
            queries=1,
            max_tokens=400,
            reasoning_effort="none",
            budget_usd=5.0,
        )
        result = runner.run(config, context=runner.RunContext(llm=fake))
        settings = result["manifest"]["model_settings"]
        assert settings["max_tokens_param"] == "max_completion_tokens"
        assert settings["temperature_applied"] is None
        assert settings["temperature_requested"] == 0.0
        assert settings["seed_applied"] == 300
        assert settings["reasoning_effort"] == "none"
        assert settings["max_tokens"] == 400
        assert settings["concurrency"] == 1

    def test_gpt6_price_is_used_for_cost_estimate(self):
        assert runner.estimate_cost("openai/gpt-6-luna", 1_000_000, 1_000_000) == pytest.approx(0.60)

    def test_non_gpt6_settings_do_not_claim_reasoning_or_chat_fields(
        self, data_dir: Path, tmp_path: Path
    ):
        fake = FakeLlm([runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2 ESCI-JP-p3 ESCI-JP-p4")])
        config = make_config(
            tmp_path,
            surface="llm-candidates",
            model="openai/gpt-4o",
            queries=1,
            max_tokens=400,
            reasoning_effort="none",
        )
        result = runner.run(config, context=runner.RunContext(llm=fake))
        settings = result["manifest"]["model_settings"]
        assert settings["max_tokens_param"] == "max_tokens"
        assert settings["max_tokens"] == 400
        assert settings["reasoning_effort"] is None
        assert settings["seed_applied"] == 300
        assert settings["temperature_applied"] == 0.0

    def test_chat_model_validation(self):
        from esci import fixtures

        assert fixtures.parse_chat_model("openai/gpt-6-luna") == ("openai", "gpt-6-luna")
        with pytest.raises(ValueError):
            fixtures.parse_chat_model("openai/not-a-model")
        with pytest.raises(ValueError):
            fixtures.parse_chat_model("gpt-6-luna")


class TestChatModelAndTokens:
    def test_chat_model_applied_and_tokens_collected(self, data_dir: Path, tmp_path: Path):
        env = FakeEnv(tokens=(120, 30), provider_models=[("openai", "gpt-6-luna")])
        chat = FakeChat(["おすすめ: ESCI-JP-p2\nESCI-JP-p1"])
        config = make_config(
            tmp_path,
            surface="chat+llm",
            model="openai/gpt-6-luna",
            queries=1,
            seed_fixtures=False,
        )
        context = runner.RunContext(chat_client=chat, env=env)
        result = runner.run(config, context=context)
        assert env.applied == [("openai", "gpt-6-luna")]
        record = result["records"][0]
        assert record["tokens"] == {"input": 120, "output": 30}
        assert record["cost_usd"] == pytest.approx((120 * 0.10 + 30 * 0.50) / 1_000_000, abs=1e-9)
        assert record["tokens"] != {"input": 0, "output": 0}

    def test_chat_model_mismatch_in_log_is_a_failure(self, data_dir: Path, tmp_path: Path):
        env = FakeEnv(provider_models=[("openai", "gpt-4o")])
        chat = FakeChat(["ESCI-JP-p1"])
        config = make_config(
            tmp_path, surface="chat+llm", model="openai/gpt-6-luna", queries=1, seed_fixtures=False
        )
        result = runner.run(config, context=runner.RunContext(chat_client=chat, env=env))
        record = result["records"][0]
        assert record["failure_reason"].startswith("model_mismatch")
        assert record["metrics"]["esci_repo_ndcg"] == 0.0

    def test_chat_surface_records_product_defaults_and_writes_override(
        self, data_dir: Path, tmp_path: Path
    ):
        env = FakeEnv(tokens=(120, 30), provider_models=[("openai", "gpt-6-luna")])
        chat = FakeChat(["ESCI-JP-p1"])
        config = make_config(
            tmp_path,
            surface="chat+llm",
            model="openai/gpt-6-luna",
            queries=1,
            seed_fixtures=False,
            max_tokens=1200,
        )
        result = runner.run(config, context=runner.RunContext(chat_client=chat, env=env))
        settings = result["manifest"]["model_settings"]
        assert settings["max_tokens"] is None
        assert settings["max_tokens_param"] is None
        assert "4096" in settings["max_tokens_note"]
        assert settings["seed_applied"] is None
        assert settings["temperature_applied"] is None
        assert settings["reasoning_effort"] is None
        # --no-seed-fixtures でも ai_models.json の上書きは配置する
        assert env.override_written == 1
        assert env.applied == [("openai", "gpt-6-luna")]


class TestConcurrencyAndBudget:
    def test_parallel_matches_sequential(self, data_dir: Path, tmp_path: Path):
        config = make_config(tmp_path, surface="random", queries=2, trials=2, concurrency=4)
        result = runner.run(config)
        assert len(result["records"]) == 4
        assert sorted((r["query_id"], r["trial"]) for r in result["records"]) == [
            ("q1", 0), ("q1", 1), ("q2", 0), ("q2", 1)
        ]
        assert all(r["failure_reason"] is None for r in result["records"])

    def test_parallel_llm_surface_with_fake_client(self, data_dir: Path, tmp_path: Path):
        fake = FakeLlm(
            [runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2 ESCI-JP-p3 ESCI-JP-p4")] * 2
        )
        config = make_config(
            tmp_path, surface="llm-candidates", queries=2, trials=1, concurrency=2
        )
        result = runner.run(config, context=runner.RunContext(llm=fake))
        assert len(result["records"]) == 2
        assert all(r["failure_reason"] is None for r in result["records"])

    def test_budget_stops_further_episodes(self, data_dir: Path, tmp_path: Path):
        fake = FakeLlm(
            [
                runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2 ESCI-JP-p3 ESCI-JP-p4", cost_usd=1.0),
                runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2 ESCI-JP-p3 ESCI-JP-p4", cost_usd=1.0),
            ]
        )
        config = make_config(
            tmp_path,
            surface="llm-candidates",
            queries=2,
            trials=1,
            budget_usd=0.5,
        )
        result = runner.run(config, context=runner.RunContext(llm=fake))
        assert result["budget_exceeded"] is True
        assert len(result["records"]) == 2
        assert result["manifest"]["budget_exceeded"] is True
        failed = next(r for r in result["records"] if r["failure_reason"] == "budget_exceeded")
        assert failed["metrics"]["esci_repo_ndcg"] == 0.0
        row = result["summary"][0]
        assert row["n_records"] == 2
        assert row["n_failed"] == 1
        assert row["failures"] == {"budget_exceeded": 1}

    def test_parallel_budget_keeps_denominator(self, data_dir: Path, tmp_path: Path):
        responses = [
            runner.LlmResponse(text="ESCI-JP-p1 ESCI-JP-p2 ESCI-JP-p3 ESCI-JP-p4", cost_usd=1.0)
            for _ in range(4)
        ]
        fake = FakeLlm(responses)
        config = make_config(
            tmp_path,
            surface="llm-candidates",
            queries=2,
            trials=2,
            concurrency=2,
            budget_usd=0.5,
        )
        result = runner.run(config, context=runner.RunContext(llm=fake))
        assert len(result["records"]) == 4
        assert sorted((r["query_id"], r["trial"]) for r in result["records"]) == [
            ("q1", 0), ("q1", 1), ("q2", 0), ("q2", 1)
        ]
        skipped = [r for r in result["records"] if r["failure_reason"] == "budget_exceeded"]
        assert skipped
        assert all(r["metrics"]["esci_repo_ndcg"] == 0.0 for r in skipped)
        assert result["budget_exceeded"] is True
        assert result["summary"][0]["n_records"] == 4

    def test_budget_with_unpriced_model_raises(self, data_dir: Path, tmp_path: Path):
        config = make_config(
            tmp_path,
            surface="llm-candidates",
            model="openai/unknown-model",
            budget_usd=1.0,
        )
        with pytest.raises(ValueError, match="MODEL_PRICES_PER_MILLION"):
            runner.run(config, context=runner.RunContext(llm=FakeLlm([])))


class TestConfig:
    def test_unknown_surface_raises(self, data_dir: Path, tmp_path: Path):
        with pytest.raises(ValueError):
            runner.run(make_config(tmp_path, surface="nope"))

    def test_unknown_query_ids_raise(self, data_dir: Path, tmp_path: Path):
        with pytest.raises(ValueError):
            runner.run(make_config(tmp_path, query_ids=["nope"]))

    def test_track_b_saves_fixture_json(self, data_dir: Path, tmp_path: Path):
        config = make_config(tmp_path, surface="chat+llm", queries=2, seed_fixtures=False)
        result = runner.run(config, context=runner.RunContext(chat_client=FakeChat([])))
        fixture_path = Path(result["run_dir"]) / "esci_fixture.json"
        assert fixture_path.is_file()
        fixture = json.loads(fixture_path.read_text(encoding="utf-8"))
        assert fixture["count"] == 6
        assert fixture["synthetic"]["price"] == 1000


class TestLitellmClientKwargs:
    def _run(self, monkeypatch, model: str, **kwargs) -> tuple[dict[str, Any], runner.LlmResponse]:
        captured: dict[str, Any] = {}

        class FakeResp:
            def __init__(self):
                self.choices = [
                    types.SimpleNamespace(
                        message=types.SimpleNamespace(content="ok", tool_calls=[])
                    )
                ]
                self.usage = types.SimpleNamespace(prompt_tokens=3, completion_tokens=4)

        def completion(**call_kwargs):
            captured.update(call_kwargs)
            return FakeResp()

        fake_litellm = types.SimpleNamespace(completion=completion, drop_params=False)
        monkeypatch.setitem(sys.modules, "litellm", fake_litellm)
        response = runner.LitellmClient().complete(
            [{"role": "user", "content": "hi"}], model=model, **kwargs
        )
        return captured, response

    def test_gpt6_uses_max_completion_tokens_and_extra_body(self, monkeypatch):
        captured, response = self._run(
            monkeypatch,
            "openai/gpt-6-luna",
            max_tokens=400,
            seed=300,
            reasoning_effort="none",
        )
        assert response.failure_reason is None
        assert captured["max_completion_tokens"] == 400
        assert "max_tokens" not in captured
        assert "temperature" not in captured
        assert captured["seed"] == 300
        assert captured["extra_body"] == {"reasoning_effort": "none"}

    def test_gpt4o_uses_max_tokens_and_does_not_send_reasoning(self, monkeypatch):
        captured, response = self._run(
            monkeypatch,
            "openai/gpt-4o",
            max_tokens=400,
            seed=300,
            reasoning_effort="none",
        )
        assert response.failure_reason is None
        assert captured["max_tokens"] == 400
        assert "max_completion_tokens" not in captured
        assert captured["temperature"] == 0.0
        assert captured["seed"] == 300
        assert "extra_body" not in captured

    def test_anthropic_sends_neither_seed_nor_reasoning(self, monkeypatch):
        captured, response = self._run(
            monkeypatch,
            "anthropic/claude-sonnet-5",
            max_tokens=400,
            seed=300,
            reasoning_effort="none",
        )
        assert response.failure_reason is None
        assert captured["max_tokens"] == 400
        assert "max_completion_tokens" not in captured
        assert captured["temperature"] == 0.0
        assert "seed" not in captured
        assert "extra_body" not in captured


class TestLimiterAndPacedMcpClient:
    def test_limiter_spaces_acquires(self, monkeypatch):
        clock = [0.0]
        sleeps: list[float] = []
        monkeypatch.setattr(runner.time, "monotonic", lambda: clock[0])

        def fake_sleep(seconds: float) -> None:
            sleeps.append(seconds)
            clock[0] += seconds

        monkeypatch.setattr(runner.time, "sleep", fake_sleep)
        limiter = runner._Limiter(600)
        assert limiter.interval == pytest.approx(0.1)
        limiter.acquire()
        limiter.acquire()
        limiter.acquire()
        assert sleeps == [pytest.approx(0.1), pytest.approx(0.1)]
        assert clock[0] == pytest.approx(0.2)

    def test_limiter_disabled_without_rate(self):
        limiter = runner._Limiter(None)
        assert limiter.interval == 0.0
        limiter.acquire()

    def test_paced_client_acquires_before_call_and_proxies(self):
        order: list[Any] = []
        limiter = runner._Limiter(0)
        monkeypatch_acquire = lambda: order.append("acquire")
        limiter.acquire = monkeypatch_acquire  # type: ignore[method-assign]

        class Client:
            last_error = "none"

            def call_tool(self, name: str, arguments=None):
                order.append(("call", name, arguments))
                return {"ok": True}

        paced = runner._PacedMcpClient(Client(), limiter)
        assert paced.last_error == "none"
        assert paced.call_tool("search_products", {"keyword": "x"}) == {"ok": True}
        assert order == ["acquire", ("call", "search_products", {"keyword": "x"})]


class TestMcpContext:
    class _Probe:
        def __init__(self, tools_sequence):
            self.tools_sequence = list(tools_sequence)
            self.calls = 0
            self.last_error = None

        def list_tools(self):
            self.calls += 1
            if len(self.tools_sequence) > 1:
                return self.tools_sequence.pop(0)
            return self.tools_sequence[0]

    def _patch_env(self, monkeypatch):
        class Env:
            base_url = "http://localhost:8093"

        monkeypatch.setattr(runner.esci_fixtures, "EsciEccubeEnv", Env)

    def test_build_context_retries_until_tools_are_fetched(self, monkeypatch):
        tools = [{"name": "search_products", "description": "search", "inputSchema": {}}]
        probe = self._Probe([[], [], tools])
        connects: list[int] = []
        sleeps: list[float] = []

        def fake_connect(base_url, customer_index=0):
            connects.append(customer_index)
            return probe

        monkeypatch.setattr(runner, "_connect_mcp", fake_connect)
        monkeypatch.setattr(runner.time, "sleep", lambda seconds: sleeps.append(seconds))
        self._patch_env(monkeypatch)
        context = runner._build_context(runner.RunConfig(surface="mcp+llm", concurrency=1), offline=False)
        assert connects == [0, 0, 0]
        assert probe.calls == 3
        assert sleeps == [10, 10]
        assert context.mcp_tools == tools
        assert isinstance(context.mcp_client, runner._PacedMcpClient)

    def test_build_context_rotates_customers_in_parallel(self, monkeypatch):
        tools = [{"name": "search_products", "description": "search", "inputSchema": {}}]
        indexes: list[int] = []

        def fake_connect(base_url, customer_index=0):
            indexes.append(customer_index)
            return self._Probe([tools])

        monkeypatch.setattr(runner, "_connect_mcp", fake_connect)
        self._patch_env(monkeypatch)
        context = runner._build_context(runner.RunConfig(surface="mcp+llm", concurrency=2), offline=False)
        assert context.mcp_client is None
        assert context.mcp_factory is not None
        clients = [context.mcp_factory() for _ in range(12)]
        assert all(isinstance(client, runner._PacedMcpClient) for client in clients)
        assert indexes == [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 0]


MCP_TOOLS = [
    {
        "name": "search_products",
        "description": "search",
        "inputSchema": {"type": "object", "properties": {"keyword": {"type": "string"}}},
    }
]


def _mcp_context(**kwargs):
    return runner.RunContext(
        ec_id_map={101: "p1", 102: "p2", 103: "p3", 104: "p4", 105: "p5", 106: "p6"},
        **kwargs,
    )


def _huge_products(count: int = 200) -> dict[str, Any]:
    return {
        "total": count,
        "products": [
            {"id": 100 + index, "name": f"商品名-{index}-" + "あ" * 40}
            for index in range(count)
        ],
    }


class TestToolResultSerialization:
    def test_zero_is_unlimited_and_keeps_full_json(self):
        result = _huge_products()
        text, truncated = runner.serialize_tool_result(result, 0)
        assert truncated is False
        assert len(text) > 4000
        assert json.loads(text) == result

    def test_positive_limit_returns_valid_json_with_marker(self):
        result = _huge_products()
        text, truncated = runner.serialize_tool_result(result, 4000)
        assert truncated is True
        assert len(text) <= 4000
        parsed = json.loads(text)
        assert parsed["_truncated"] is True
        assert parsed["_original_items"] == 200
        assert parsed["_kept_items"] == len(parsed["products"])
        assert 0 < parsed["_kept_items"] < 200
        assert parsed["_original_chars"] == len(json.dumps(result, ensure_ascii=False))
        # 商品リスト以外のフィールドは保持する
        assert parsed["total"] == 200

    def test_top_level_list_is_wrapped_in_a_valid_object(self):
        result = [{"id": index, "name": "x" * 30} for index in range(50)]
        text, truncated = runner.serialize_tool_result(result, 300)
        assert truncated is True
        parsed = json.loads(text)
        assert parsed["_truncated"] is True
        assert parsed["products"] == result[: parsed["_kept_items"]]
        assert parsed["_kept_items"] < 50

    def test_mapping_without_a_list_returns_marker(self):
        result = {"error": "x" * 500}
        text, truncated = runner.serialize_tool_result(result, 100)
        assert truncated is True
        parsed = json.loads(text)
        assert parsed == {"_truncated": True, "_original_chars": len(json.dumps(result))}

    def test_tiny_limit_still_returns_valid_json(self):
        result = {"products": [{"id": 1}], "note": "y" * 100}
        text, truncated = runner.serialize_tool_result(result, 5)
        assert truncated is True
        assert json.loads(text)["_truncated"] is True


class TestMcpToolResultTruncationInRun:
    def _run(
        self,
        data_dir: Path,
        tmp_path: Path,
        *,
        max_chars: int,
        result: dict[str, Any] | list[Any],
    ):
        fake = FakeLlm(
            [
                runner.LlmResponse(
                    text="",
                    tool_calls=[
                        {
                            "id": "c1",
                            "name": "search_products",
                            "arguments": {"keyword": "query", "limit": 20},
                        }
                    ],
                ),
                runner.LlmResponse(text="ESCI-JP-p1"),
            ]
        )
        mcp = FakeMcp([result])
        context = _mcp_context(llm=fake, mcp_client=mcp, mcp_tools=MCP_TOOLS)
        config = make_config(
            tmp_path,
            surface="mcp+llm",
            queries=1,
            seed_fixtures=False,
            max_tool_result_chars=max_chars,
        )
        result_data = runner.run(config, context=context)
        tool_message = next(
            message
            for message in fake.calls[1]["messages"]
            if message.get("role") == "tool"
        )
        return result_data, tool_message["content"]

    def test_default_keeps_full_tool_result_and_records_unlimited(
        self, data_dir: Path, tmp_path: Path
    ):
        result = _huge_products()
        run_result, content = self._run(
            data_dir, tmp_path, max_chars=runner.DEFAULT_MAX_TOOL_RESULT_CHARS, result=result
        )
        assert json.loads(content) == result
        record = run_result["records"][0]
        assert record["failure_reason"] is None
        assert record["tool_result_truncations"] == 0
        assert run_result["manifest"]["tool_result"] == {
            "max_chars": 0,
            "truncation": "unlimited",
        }
        assert run_result["manifest"]["run"]["max_tool_result_chars"] == 0

    def test_4000_limit_truncates_without_breaking_json(self, data_dir: Path, tmp_path: Path):
        run_result, content = self._run(
            data_dir, tmp_path, max_chars=4000, result=_huge_products()
        )
        assert len(content) <= 4000
        parsed = json.loads(content)
        assert parsed["_truncated"] is True
        assert len(parsed["products"]) == parsed["_kept_items"]
        record = run_result["records"][0]
        assert record["failure_reason"] is None
        assert record["tool_result_truncations"] == 1
        assert run_result["manifest"]["tool_result"] == {
            "max_chars": 4000,
            "truncation": "structured_json",
        }


class TestFinalAnswerTurn:
    def _tool_call_response(self, index: int) -> runner.LlmResponse:
        return runner.LlmResponse(
            text="",
            tool_calls=[
                {
                    "id": f"c{index}",
                    "name": "search_products",
                    "arguments": {"keyword": f"q{index}"},
                }
            ],
            input_tokens=10,
            output_tokens=2,
            cost_usd=0.001,
        )

    def _run(self, data_dir: Path, tmp_path: Path, responses: list[runner.LlmResponse], **overrides):
        fake = FakeLlm(responses)
        mcp = FakeMcp([[{"id": 101}] for _ in range(20)])
        context = _mcp_context(llm=fake, mcp_client=mcp, mcp_tools=MCP_TOOLS)
        config = make_config(
            tmp_path,
            surface="mcp+llm",
            queries=1,
            seed_fixtures=False,
            max_tool_calls=8,
            **overrides,
        )
        return runner.run(config, context=context), fake, mcp

    def test_final_text_after_eight_tool_calls_is_success(self, data_dir: Path, tmp_path: Path):
        responses = [self._tool_call_response(index) for index in range(8)]
        responses.append(
            runner.LlmResponse(text="ESCI-JP-p1", input_tokens=20, output_tokens=5, cost_usd=0.002)
        )
        result, fake, mcp = self._run(data_dir, tmp_path, responses)
        record = result["records"][0]
        assert record["failure_reason"] is None
        assert record["ranked_product_ids"] == ["p1"]
        assert record["tool_calls"] == 8
        # 8 回のツール応答後に最終回答用の LLM 呼び出しが 1 回だけ入る
        assert len(fake.calls) == 9
        assert all(call["tools"] is not None for call in fake.calls[:8])
        assert fake.calls[-1]["tools"] is None
        assert len(mcp.calls) == 8
        assert record["tokens"] == {"input": 10 * 8 + 20, "output": 2 * 8 + 5}
        assert record["cost_usd"] == pytest.approx(0.008 + 0.002)

    def test_empty_output_only_when_final_turn_is_empty(self, data_dir: Path, tmp_path: Path):
        responses = [self._tool_call_response(index) for index in range(8)]
        responses.append(runner.LlmResponse(text=""))
        result, fake, mcp = self._run(data_dir, tmp_path, responses)
        record = result["records"][0]
        assert record["failure_reason"] == "empty_output"
        assert record["tool_calls"] == 8
        assert len(fake.calls) == 9
        assert fake.calls[-1]["tools"] is None
        assert len(mcp.calls) == 8

    def test_final_turn_is_requested_only_once(self, data_dir: Path, tmp_path: Path):
        responses = [self._tool_call_response(index) for index in range(8)]
        # 最終ターンでモデルが再びツールコールを返しても、追加の LLM 呼び出しはしない
        responses.append(self._tool_call_response(8))
        result, fake, _mcp = self._run(data_dir, tmp_path, responses)
        record = result["records"][0]
        assert record["failure_reason"] == "empty_output"
        assert len(fake.calls) == 9
        assert fake.calls[-1]["tools"] is None

    def test_calls_beyond_limit_in_one_response_are_answered_without_execution(
        self, data_dir: Path, tmp_path: Path
    ):
        fake = FakeLlm(
            [
                runner.LlmResponse(
                    text="",
                    tool_calls=[
                        {"id": f"c{i}", "name": "search_products", "arguments": {}}
                        for i in range(3)
                    ],
                ),
                runner.LlmResponse(text="ESCI-JP-p1"),
            ]
        )
        mcp = FakeMcp([[{"id": 101}] for _ in range(10)])
        context = _mcp_context(llm=fake, mcp_client=mcp, mcp_tools=MCP_TOOLS)
        config = make_config(
            tmp_path,
            surface="mcp+llm",
            queries=1,
            seed_fixtures=False,
            max_tool_calls=2,
        )
        result = runner.run(config, context=context)
        record = result["records"][0]
        assert record["failure_reason"] is None
        assert record["tool_calls"] == 2
        assert len(mcp.calls) == 2
        assert len(fake.calls) == 2
        assert fake.calls[-1]["tools"] is None
        final_messages = fake.calls[-1]["messages"]
        assistant = [m for m in final_messages if m.get("role") == "assistant"][-1]
        tool_messages = [m for m in final_messages if m.get("role") == "tool"]
        assert {m["tool_call_id"] for m in tool_messages} == {
            call["id"] for call in assistant["tool_calls"]
        }
        assert any("tool_call_limit_reached" in m["content"] for m in tool_messages)


class TestNonLlmSurfaceManifest:
    @pytest.mark.parametrize("surface", ["random", "bm25-title", "bm25-full"])
    def test_baseline_surfaces_record_not_applicable_model_settings(
        self, data_dir: Path, tmp_path: Path, surface: str
    ):
        # 非 LLM 面は --model の未登録チェックをかけない（foo + budget でも例外にしない）
        config = make_config(
            tmp_path, surface=surface, model="foo", budget_usd=1.0, queries=1
        )
        result = runner.run(config)
        settings = result["manifest"]["model_settings"]
        assert settings["surface_calls_llm"] is False
        assert settings["model"] is None
        for key in (
            "temperature_applied",
            "seed_applied",
            "reasoning_effort",
            "max_tokens",
            "max_tokens_param",
        ):
            assert settings[key] is None, key
        for key in (
            "temperature_note",
            "seed_note",
            "reasoning_effort_note",
            "max_tokens_note",
        ):
            assert "not_applicable" in settings[key], key
        assert result["records"][0]["model"] == ""

    def test_ec_cube_standard_has_no_model_settings_or_budget_check(
        self, data_dir: Path, tmp_path: Path
    ):
        mcp = FakeMcp([[{"id": 101}]])
        config = make_config(
            tmp_path,
            surface="ec-cube-standard",
            model="foo",
            budget_usd=1.0,
            queries=1,
            seed_fixtures=False,
        )
        result = runner.run(config, context=_mcp_context(mcp_client=mcp))
        settings = result["manifest"]["model_settings"]
        assert settings["surface_calls_llm"] is False
        assert settings["temperature_applied"] is None
        assert settings["seed_applied"] is None
        assert settings["max_tokens"] is None
        assert settings["reasoning_effort"] is None
        assert "not_applicable" in settings["max_tokens_note"]
        assert result["records"][0]["failure_reason"] is None

    def test_llm_surface_keeps_model_settings_and_budget_check(self, data_dir: Path, tmp_path: Path):
        config = make_config(
            tmp_path,
            surface="llm-candidates",
            model="openai/unknown-model",
            budget_usd=1.0,
            queries=1,
        )
        with pytest.raises(ValueError, match="MODEL_PRICES_PER_MILLION"):
            runner.run(config, context=runner.RunContext(llm=FakeLlm([])))


class TestCatalogRecordAndWarning:
    def test_catalog_counts_are_in_manifest_and_summary_warns_mismatch(
        self, data_dir: Path, tmp_path: Path
    ):
        env = FakeEnv(tokens=(10, 5), provider_models=[("openai", "gpt-6-luna")])
        config = make_config(
            tmp_path,
            surface="chat+llm",
            model="openai/gpt-6-luna",
            queries=1,
            seed_fixtures=False,
        )
        result = runner.run(config, context=runner.RunContext(chat_client=FakeChat(["ESCI-JP-p1"]), env=env))
        catalog = result["manifest"]["catalog"]
        assert catalog["ec_products"] == 6
        assert catalog["count"] == 4  # q1 の候補和集合 p1..p4
        # 既存カタログ（6 件）を採点候補に含める（S3-lite で未判定/架空を正しく数える）
        assert catalog["scoring_candidates"] == 6
        assert catalog["seeded"] is False
        assert catalog["expected_full_catalog"] == runner.S4_FULL_CATALOG_COUNT
        assert any("catalog_count_mismatch" in w for w in catalog["warnings"])
        summary_md = (Path(result["run_dir"]) / "summary.md").read_text(encoding="utf-8")
        assert "カタログ警告" in summary_md
        assert str(runner.S4_FULL_CATALOG_COUNT) in summary_md

    def test_full_catalog_matching_expected_has_no_warning(
        self, data_dir: Path, tmp_path: Path, monkeypatch
    ):
        monkeypatch.setattr(runner, "S4_FULL_CATALOG_COUNT", 6)
        env = FakeEnv(tokens=(10, 5), provider_models=[("openai", "gpt-6-luna")])
        config = make_config(
            tmp_path,
            surface="chat+llm",
            model="openai/gpt-6-luna",
            queries=1,
            seed_fixtures=False,
        )
        result = runner.run(config, context=runner.RunContext(chat_client=FakeChat(["ESCI-JP-p1"]), env=env))
        assert result["manifest"]["catalog"]["warnings"] == []
        summary_md = (Path(result["run_dir"]) / "summary.md").read_text(encoding="utf-8")
        assert "カタログ警告" not in summary_md


class TestCliOptions:
    def test_max_tool_result_chars_defaults_to_zero(self):
        args = runner._parse_args(["run", "--surface", "random"])
        assert args.max_tool_result_chars == 0
        assert runner.RunConfig(surface="random").max_tool_result_chars == 0

    def test_max_tool_result_chars_can_be_set(self):
        args = runner._parse_args(
            ["run", "--surface", "mcp+llm", "--max-tool-result-chars", "4000"]
        )
        assert args.max_tool_result_chars == 4000
