from __future__ import annotations

import importlib.util
import json
from pathlib import Path

import numpy as np
import pytest

from esci import baselines, dataset


def _load_script():
    path = Path(__file__).resolve().parents[1] / "esci" / "scripts" / "offline_search_eval.py"
    spec = importlib.util.spec_from_file_location("esci_offline_search_eval", path)
    module = importlib.util.module_from_spec(spec)
    assert spec.loader is not None
    spec.loader.exec_module(module)
    return module


offline = _load_script()


def _make_queries() -> dict[str, dataset.QueryRecord]:
    products = [
        ("p01", "E", "ワイヤレスイヤホン Bluetooth"),
        ("p02", "S", "有線イヤホン カナル型"),
        ("p03", "I", "イヤホン 収納ケース"),
        ("p04", "I", "ロードシューズ ランニング"),
        ("p05", "E", "ロードバイク ヘルメット"),
        ("p06", "I", "100%ジュース"),
        ("p07", "I", "100Xジュース"),
        ("p08", "I", "a_bナッツ"),
        ("p09", "I", "aXbナッツ"),
        ("p10", "I", "コーヒー メーカー"),
        ("p11", "I", "折りたたみ傘 軽量"),
        ("p12", "I", "コーヒー メーカー"),
        ("p13", "I", "コーヒー メーカー ステンレス"),
    ]
    candidates = {
        pid: dataset.Candidate(product_id=pid, esci_label=label, title=title)
        for pid, label, title in products
    }
    return {
        "q1": dataset.QueryRecord(query_id="q1", query="イヤホン", candidates=dict(candidates)),
        "q2": dataset.QueryRecord(
            query_id="q2", query="存在しない語xyz", candidates=dict(candidates)
        ),
    }


@pytest.fixture(scope="module")
def evaluator():
    return offline.SearchEvaluator(_make_queries())


class TestNormalization:
    def test_nfkc_and_lower(self):
        assert offline.nfkc_lower("ＡＢＣ　１２３") == "abc 123"
        assert offline.nfkc_lower("Bluetooth") == "bluetooth"
        assert offline.nfkc_lower("") == ""

    def test_kana_fold_keeps_long_vowel_and_middle_dot(self):
        assert offline.norm_kana("コーヒー・メーカー") == "こーひー・めーかー"


class TestSplitting:
    def test_script_boundaries(self):
        assert offline.split_script("Bluetooth イヤホン") == ["bluetooth", "イヤホン"]
        assert offline.split_script("折りたたみ傘") == ["折", "りたたみ", "傘"]
        assert offline.split_script("ＡＢＣ・１２３") == ["abc", "123"]

    def test_like_metacharacters_stay_in_ascii_tokens(self):
        # EC-CUBE の既存テスト（100% と a_b のリテラル一致）を保つ。
        assert offline.split_script("100%") == ["100%"]
        assert offline.split_script("a_b") == ["a_b"]
        assert offline.split_script("a-b") == ["a", "b"]

    def test_whitespace(self):
        assert offline.split_whitespace("ＡＢＣ　１２３ テスト") == ["abc", "123", "テスト"]


class TestCatalog:
    def test_build_catalog_rule(self):
        long_title = "あ" * 300
        candidates = {
            "p2": dataset.Candidate("p2", "I", title=long_title),
            "p1": dataset.Candidate("p1", "E", title="商品1"),
        }
        queries = {"q1": dataset.QueryRecord("q1", "q", candidates)}
        ids, names, codes = offline.build_catalog(queries)
        assert ids == ["p1", "p2"]
        assert names[0] == "商品1"
        assert names[1] == "あ" * 255
        assert codes == ["ESCI-JP-p1", "ESCI-JP-p2"]

    def test_missing_data_exits_without_writing(self, tmp_path):
        with pytest.raises(SystemExit) as excinfo:
            offline.check_data_available(tmp_path)
        assert "ESCI data is not available" in str(excinfo.value)
        assert not (tmp_path / "cache").exists()


class TestStandardLike:
    def test_substring_and_descending_arbitrary_order(self, evaluator):
        assert evaluator.standard_like("イヤホン", 10) == ["p03", "p02", "p01"]
        assert evaluator.standard_like("イヤホン", 2) == ["p03", "p02"]

    def test_literal_percent_and_underscore(self, evaluator):
        assert evaluator.standard_like("100%", 10) == ["p06"]
        assert evaluator.standard_like("a_b", 10) == ["p08"]

    def test_product_code(self, evaluator):
        assert evaluator.standard_like("ESCI-JP-p05", 10) == ["p05"]

    def test_empty_query_returns_all_descending(self, evaluator):
        assert evaluator.standard_like("", 3) == ["p13", "p12", "p11"]


class TestTokenSearch:
    def test_and_matches_all_tokens(self, evaluator):
        result = evaluator.token_search(
            "ロード ヘルメット",
            10,
            splitter=offline.split_whitespace,
            normalizer=offline.nfkc_lower,
            lookup=evaluator.lookup_norm,
            names=evaluator.names_norm,
            fallback_or=False,
            ranker="arbitrary",
        )
        assert result == ["p05"]

    def test_and_then_or_fallback(self, evaluator):
        kwargs = dict(
            splitter=offline.split_whitespace,
            normalizer=offline.nfkc_lower,
            lookup=evaluator.lookup_norm,
            names=evaluator.names_norm,
            ranker="arbitrary",
        )
        assert evaluator.token_search("ロード メーカー", 10, fallback_or=False, **kwargs) == []
        assert evaluator.token_search("ロード メーカー", 10, fallback_or=True, **kwargs) == [
            "p13",
            "p12",
            "p10",
            "p05",
            "p04",
        ]

    def test_script_split_matches_across_script_boundaries(self, evaluator):
        result = evaluator.token_search(
            "ワイヤレスBluetooth",
            10,
            splitter=offline.split_script,
            normalizer=offline.nfkc_lower,
            lookup=evaluator.lookup_norm,
            names=evaluator.names_norm,
            fallback_or=False,
            ranker="arbitrary",
        )
        assert result == ["p01"]

    def test_script_split_and_across_kanji_hiragana(self, evaluator):
        result = evaluator.token_search(
            "折りたたみ傘",
            10,
            splitter=offline.split_script,
            normalizer=offline.nfkc_lower,
            lookup=evaluator.lookup_norm,
            names=evaluator.names_norm,
            fallback_or=False,
            ranker="arbitrary",
        )
        assert result == ["p11"]

    def test_light_score_prefers_exact_name(self, evaluator):
        result = evaluator.token_search(
            "コーヒー メーカー",
            10,
            splitter=offline.split_whitespace,
            normalizer=offline.nfkc_lower,
            lookup=evaluator.lookup_norm,
            names=evaluator.names_norm,
            fallback_or=True,
            ranker="light",
        )
        # 任意順（降順）なら p13, p12, p10 になるが、完全一致の p12/p10 を優先する。
        assert result[:2] == ["p12", "p10"]
        assert "p13" in result

    def test_light_score_prefers_more_matched_tokens(self, evaluator):
        result = evaluator.token_search(
            "コーヒー ステンレス イヤホン",
            10,
            splitter=offline.split_whitespace,
            normalizer=offline.nfkc_lower,
            lookup=evaluator.lookup_norm,
            names=evaluator.names_norm,
            fallback_or=True,
            ranker="light",
        )
        # AND は 0 件（イヤホン と コーヒー/ステンレス を両方持つ商品が無い）。
        # OR 候補のうち p13 は 2 トークン一致、他は 1 トークン一致。
        assert result[0] == "p13"
        assert "p01" in result
        assert "p10" in result

    def test_two_stage_limits_candidates_before_bm25(self, evaluator):
        kwargs = dict(
            splitter=offline.split_whitespace,
            normalizer=offline.nfkc_lower,
            lookup=evaluator.lookup_norm,
            names=evaluator.names_norm,
            fallback_or=True,
            ranker="bm25",
        )
        limited = evaluator.token_search("コーヒー ステンレス イヤホン", 10, stage1_limit=1, **kwargs)
        assert limited == ["p13"]

    def test_fallback_max_tokens_skips_or_for_long_queries(self, evaluator):
        kwargs = dict(
            splitter=offline.split_whitespace,
            normalizer=offline.nfkc_lower,
            lookup=evaluator.lookup_norm,
            names=evaluator.names_norm,
            fallback_or=True,
            ranker="arbitrary",
        )
        query = "ロード メーカー イヤホン ジュース"  # 4 トークン・AND は 0 件
        assert evaluator.token_search(query, 10, fallback_max_tokens=4, **kwargs) != []
        assert evaluator.token_search(query, 10, fallback_max_tokens=3, **kwargs) == []

    def test_max_tokens_caps_query_tokens(self, evaluator):
        base = dict(
            splitter=offline.split_whitespace,
            normalizer=offline.nfkc_lower,
            lookup=evaluator.lookup_norm,
            names=evaluator.names_norm,
            fallback_or=False,
            ranker="arbitrary",
        )
        assert evaluator.token_search("ロード ヘルメット", 10, **base) == ["p05"]
        assert evaluator.token_search("ロード ヘルメット", 10, max_tokens=1, **base) == [
            "p05",
            "p04",
        ]

    def test_all_variants_are_callable(self, evaluator):
        assert set(offline.VARIANT_NAMES) >= {"standard_like", "tok_script_andor_bm25"}
        for name in offline.VARIANT_NAMES:
            ranked = evaluator.variant(name)("イヤホン", 5)
            assert isinstance(ranked, list)
            assert len(ranked) <= 5


class TestBm25Parity:
    def test_scores_match_baselines(self):
        texts = {
            "a": "ワイヤレスイヤホン Bluetooth ノイズキャンセリング",
            "b": "有線イヤホン カナル型",
            "c": "ロードシューズ ランニング",
            "d": "キッチン タオル",
        }
        scorer = offline.Bm25Scorer([texts[key] for key in sorted(texts)])
        reference = baselines.Bm25Index.build(texts)
        query = "ワイヤレス イヤホン"
        scores = scorer.scores(query)
        for index, doc_id in enumerate(sorted(texts)):
            assert scores[index] == pytest.approx(reference.score(query, doc_id), rel=1e-4, abs=1e-6)
        ranked = [sorted(texts)[int(i)] for i in np.argsort(-scores, kind="stable")]
        assert ranked[0] == "a"
        # 全件を候補にした local_scores はグローバル BM25 と一致する。
        all_indices = np.arange(len(texts), dtype=np.int32)
        local = scorer.local_scores(all_indices, query)
        assert np.allclose(local, scores, rtol=1e-4, atol=1e-6)
        # 部分集合でも計算できる（スコアは有限）。
        subset = np.asarray([0, 2], dtype=np.int32)
        subset_scores = scorer.local_scores(subset, query)
        assert subset_scores.shape == (2,)
        assert np.isfinite(subset_scores).all()


class TestEvaluateQueries:
    def test_metrics_and_distribution_fields(self, evaluator):
        results = offline.evaluate_queries(
            evaluator,
            ["q1", "q2"],
            ["standard_like", "tok_script_andor_bm25"],
            [10],
        )
        row = results["standard_like"][10]
        assert row["n"] == 2
        for key in (
            "ndcg",
            "ndcg_median",
            "ndcg_p25",
            "ndcg_p75",
            "ndcg_p90",
            "ndcg_zero_rate",
            "ndcg_ge_0_6_rate",
            "ndcg@10",
            "zero_rate",
            "e_rate",
            "unjudged_rate",
        ):
            assert key in row
            assert 0.0 <= row[key] <= 1.0
        # q1（イヤホン）はヒットに E を含む、q2 は 0 件
        assert row["e_rate"] == pytest.approx(0.5)
        assert row["zero_rate"] == pytest.approx(0.5)
        assert row["ndcg"] > 0.0
        assert results["tok_script_andor_bm25"][10]["n"] == 2


class TestS4CalibrationHelpers:
    def test_read_s4_standard_records(self, tmp_path):
        records = [
            {
                "query_id": "q1",
                "surface": "ec-cube-standard",
                "failure_reason": None,
                "n_ranked": 2,
                "ranked_product_ids": ["p01", "p02"],
                "metrics": {"esci_repo_ndcg": 0.5},
            },
            {
                "query_id": "q1",
                "surface": "ec-cube-standard",
                "failure_reason": "mcp_error",
                "n_ranked": 0,
                "ranked_product_ids": [],
                "metrics": {"esci_repo_ndcg": 0.0},
            },
            {
                "query_id": "q1",
                "surface": "ec-cube-standard",
                "failure_reason": None,
                "n_ranked": 2,
                "ranked_product_ids": ["p01", "p02"],
                "metrics": {"esci_repo_ndcg": 0.5},
            },
            {
                "query_id": "q1",
                "surface": "bm25-title",
                "failure_reason": None,
                "n_ranked": 1,
                "ranked_product_ids": ["p01"],
                "metrics": {"esci_repo_ndcg": 1.0},
            },
        ]
        path = tmp_path / "records.jsonl"
        path.write_text("\n".join(json.dumps(r) for r in records) + "\n", encoding="utf-8")
        summary = offline.read_s4_standard_records(path)
        assert summary["records"] == 3
        assert summary["failed"] == 1
        assert summary["success"] == 2
        assert summary["success_zero_rate"] == 0.0
        assert summary["all_ndcg_mean"] == pytest.approx((0.5 + 0.0 + 0.5) / 3)
        assert summary["success_ndcg_mean"] == pytest.approx(0.5)
        entry = summary["by_query"]["q1"]
        assert entry["majority"] == ("p01", "p02")
        assert entry["mean_all"] == pytest.approx((0.5 + 0.0 + 0.5) / 3)

    def test_s4_seed_order_returns_none_without_fixtures(self, tmp_path):
        assert offline.s4_seed_order_ids({}, tmp_path) is None

    def test_calibrate_missing_records_reports_error(self, evaluator, tmp_path):
        result = offline.calibrate_s4(evaluator, evaluator.queries, tmp_path, tmp_path / "missing.jsonl")
        assert "error" in result
