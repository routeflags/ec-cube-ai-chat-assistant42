from __future__ import annotations

import math

import pytest

from esci import scoring


QRELS = {"d1": "E", "d2": "S", "d3": "C", "d4": "I"}


def reference_ndcg(qrels, ranked, scheme, *, k=None):
    """pytrec_eval（trec_eval の C 実装）で参照値を出す。

    pytrec_eval の rel は整数のみなので、gain を 10000 倍して渡す（比は不変）。
    run は順位を保つため大きい差のスコアを付ける。
    """
    pytrec_eval = pytest.importorskip("pytrec_eval")
    ref_qrels = {"q": scoring.trec_eval_gain_qrels(qrels, scheme)}
    run = {"q": scoring.trec_eval_scaled_run(ranked)}
    measure = "ndcg" if k is None else f"ndcg_cut_{k}"
    evaluator = pytrec_eval.RelevanceEvaluator(ref_qrels, {measure})
    return evaluator.evaluate(run)["q"][measure]


class TestGainSchemes:
    def test_two_schemes_differ_in_S_and_C_weights(self):
        assert scoring.ESCI_REPO_NDCG.gains == {"E": 1.0, "C": 0.1, "S": 0.01, "I": 0.0}
        assert scoring.ESCI_CHALLENGE_NDCG.gains == {"E": 1.0, "S": 0.1, "C": 0.01, "I": 0.0}
        # S を上位に置いたランキングでは両方式の差が出る
        ranking = ["d2", "d1", "d3", "d4"]
        repo = scoring.ndcg(ranking, QRELS, scoring.ESCI_REPO_NDCG)
        challenge = scoring.ndcg(ranking, QRELS, scoring.ESCI_CHALLENGE_NDCG)
        assert repo != challenge
        assert repo < challenge  # challenge は S=0.1 なので S を上に置くと得


class TestNdcgFormula:
    def test_hand_computed_example(self):
        qrels = {"d1": "E", "d2": "S"}
        ranked = ["d2", "d1"]
        scheme = scoring.ESCI_REPO_NDCG
        dcg = 0.01 / math.log2(2) + 1.0 / math.log2(3)
        idcg = 1.0 / math.log2(2) + 0.01 / math.log2(3)
        assert scoring.ndcg(ranked, qrels, scheme) == pytest.approx(dcg / idcg)

    def test_perfect_order_is_one(self):
        # esci_repo の理想順は E(1) → C(0.1) → S(0.01) → I(0)
        assert scoring.ndcg(["d1", "d3", "d2", "d4"], QRELS, scoring.ESCI_REPO_NDCG) == pytest.approx(1.0)
        # esci_challenge の理想順は E → S → C → I
        assert scoring.ndcg(["d1", "d2", "d3", "d4"], QRELS, scoring.ESCI_CHALLENGE_NDCG) == pytest.approx(1.0)

    def test_zero_relevant_query_scores_zero(self):
        qrels = {"d1": "I", "d2": "I"}
        assert scoring.ndcg(["d1", "d2"], qrels, scoring.ESCI_REPO_NDCG) == 0.0
        assert scoring.ndcg([], {}, scoring.ESCI_REPO_NDCG) == 0.0

    def test_missing_rank_positions_do_not_shift_unjudged(self):
        # d1 (E) を 1 位に、d2 (S) を結果に含めない。IDCG は qrels 全体のまま。
        qrels = {"d1": "E", "d2": "S"}
        ndcg = scoring.ndcg(["d1"], qrels, scoring.ESCI_REPO_NDCG)
        assert ndcg == pytest.approx(1.0 / (1.0 + 0.01 / math.log2(3)))

    def test_nonexistent_ids_consume_rank_slots(self):
        qrels = {"d1": "E"}
        with_junk = scoring.ndcg(["zzz", "d1"], qrels, scoring.ESCI_REPO_NDCG)
        without = scoring.ndcg(["d1"], qrels, scoring.ESCI_REPO_NDCG)
        assert with_junk == pytest.approx(1.0 / math.log2(3))
        assert with_junk < without

    def test_duplicates_are_dropped_and_keep_first(self):
        qrels = {"d1": "E", "d2": "S"}
        ndcg = scoring.ndcg(["d2", "d2", "d1"], qrels, scoring.ESCI_REPO_NDCG)
        assert ndcg == pytest.approx(scoring.ndcg(["d2", "d1"], qrels, scoring.ESCI_REPO_NDCG))

    def test_ties_preserve_given_order(self):
        # 同じ rel の同点は、与えられた順のまま採点される
        qrels = {"a": "E", "b": "E"}
        assert scoring.ndcg(["a", "b"], qrels, scoring.ESCI_REPO_NDCG) == pytest.approx(1.0)
        assert scoring.ndcg(["b", "a"], qrels, scoring.ESCI_REPO_NDCG) == pytest.approx(1.0)

    def test_ndcg_at_10_uses_ideal_top_10(self):
        # 12 文書: 10 件が E、2 件が S。逆順にすると全体 nDCG は下がるが、
        # 上位 10 件はすべて E なので nDCG@10 は 1.0。
        qrels = {f"e{i}": "E" for i in range(10)} | {"s0": "S", "s1": "S"}
        ranked = ["s0", "s1", *[f"e{i}" for i in range(9, -1, -1)]]
        full = scoring.ndcg(ranked, qrels, scoring.ESCI_REPO_NDCG)
        cut = scoring.ndcg(ranked, qrels, scoring.ESCI_REPO_NDCG, k=10)
        assert full < 1.0
        assert cut < 1.0
        assert cut != full
        # 上位 10 件が理想（10 件の E）なら nDCG@10 は 1.0
        assert scoring.ndcg(["e0", "e1", "e2", "e3", "e4", "e5", "e6", "e7", "e8", "e9", "s0", "s1"], qrels, scoring.ESCI_REPO_NDCG, k=10) == pytest.approx(1.0)


class TestTrecEvalParity:
    """pytrec-eval-terrier（trec_eval の実装）と一致することを固定する。"""

    @pytest.mark.parametrize("scheme", [scoring.ESCI_REPO_NDCG, scoring.ESCI_CHALLENGE_NDCG])
    def test_ndcg_matches_trec_eval(self, scheme):
        rankings = [
            ["d1", "d2", "d3", "d4"],
            ["d2", "d1", "d3", "d4"],
            ["d4", "d3", "d2", "d1"],
            ["d2", "d4", "d1"],
        ]
        for ranked in rankings:
            ours = scoring.ndcg(ranked, QRELS, scheme)
            ref = reference_ndcg(QRELS, ranked, scheme)
            assert ours == pytest.approx(ref, abs=1e-9)

    @pytest.mark.parametrize("scheme", [scoring.ESCI_REPO_NDCG, scoring.ESCI_CHALLENGE_NDCG])
    def test_ndcg_cut_10_matches_trec_eval(self, scheme):
        qrels = {f"d{i}": label for i, label in enumerate(["E", "S", "C", "I", "E", "I", "I", "I", "S", "C", "E", "I"])}
        ranked = ["d6", "d1", "d10", "d2", "d0", "d4", "d9", "d3", "d5", "d7", "d11", "d8"]
        ours = scoring.ndcg(ranked, qrels, scheme, k=10)
        ref = reference_ndcg(qrels, ranked, scheme, k=10)
        assert ours == pytest.approx(ref, abs=1e-9)

    def test_zero_relevant_matches_trec_eval(self):
        qrels = {"d1": "I"}
        assert reference_ndcg(qrels, ["d1"], scoring.ESCI_REPO_NDCG) == 0.0
        assert scoring.ndcg(["d1"], qrels, scoring.ESCI_REPO_NDCG) == 0.0

    def test_missing_result_doc_matches_trec_eval(self):
        qrels = {"d1": "E", "d2": "S"}
        ranked = ["d2"]
        assert scoring.ndcg(ranked, qrels, scoring.ESCI_REPO_NDCG) == pytest.approx(
            reference_ndcg(qrels, ranked, scoring.ESCI_REPO_NDCG), abs=1e-9
        )

    def test_unjudged_result_doc_matches_trec_eval(self):
        # 結果に qrels に無い文書が混ざっても、順位の枠は消費する
        qrels = {"d1": "E", "d2": "S"}
        ranked = ["zzz", "d1", "d2"]
        assert scoring.ndcg(ranked, qrels, scoring.ESCI_REPO_NDCG) == pytest.approx(
            reference_ndcg(qrels, ranked, scoring.ESCI_REPO_NDCG), abs=1e-9
        )


class TestScoreQuery:
    def test_metrics_cover_both_schemes_and_auxiliary(self):
        # ESCI repo は E,C,S,I の順が理想なので d1,d3,d2,d4 が完全順
        result = scoring.score_query(["d1", "d3", "d2", "d4"], QRELS, candidate_ids=set(QRELS))
        metrics = result["metrics"]
        assert metrics["esci_repo_ndcg"] == pytest.approx(1.0)
        assert metrics["esci_challenge_ndcg"] < 1.0  # challenge は S を C より上に置く
        assert metrics["esci_challenge_ndcg"] == pytest.approx(0.9889675542360993)
        assert metrics["exact@1"] == 1.0
        assert metrics["precision@10"] == pytest.approx(0.1)  # E のみ = 1/10
        assert metrics["recall@10"] == pytest.approx(1.0)
        assert result["complete_ranking"] is True
        assert result["zero_relevant"] is False

    def test_failure_is_zero_and_counted(self):
        result = scoring.score_query(None, QRELS, candidate_ids=set(QRELS), failure_reason="api_error: Timeout")
        assert result["failed"] is True
        assert result["failure_reason"] == "api_error: Timeout"
        assert all(value == 0.0 for value in result["metrics"].values())
        assert result["complete_ranking"] is False

    def test_fabricated_and_unjudged_are_counted_separately(self):
        # Track B: candidate_ids はカタログ全体（d1,d2,d99）、qrels は d1 のみ
        result = scoring.score_query(
            ["d1", "d99", "BRAND-NEW"],
            {"d1": "E"},
            candidate_ids={"d1", "d2", "d99"},
        )
        assert result["unjudged_count"] == 1  # d99（カタログ内、未注釈）
        assert result["fabricated_id_count"] == 1  # BRAND-NEW
        assert result["unjudged_rate"] == pytest.approx(1 / 3)
        assert result["metrics"]["fabricated_id_rate"] == pytest.approx(1 / 3)

    def test_empty_candidate_set_marks_unknown_as_fabricated(self):
        # candidate_ids を空集合で明示した場合、qrels 外の ID は候補外 = 架空 ID。
        result = scoring.score_query(["x"], {"d1": "E"}, candidate_ids=set())
        assert result["fabricated_id_count"] == 1
        assert result["unjudged_count"] == 0
        assert result["metrics"]["fabricated_id_rate"] == pytest.approx(1.0)

    def test_unknown_candidates_without_filter_are_unjudged(self):
        # candidate_ids 未指定で qrels も空なら候補集合が不明なので未判定に残す。
        result = scoring.score_query(["x"], {}, candidate_ids=None)
        assert result["fabricated_id_count"] == 0
        assert result["unjudged_count"] == 1

    def test_duplicate_rate_and_complete_ranking(self):
        result = scoring.score_query(["d1", "d1", "d2"], {"d1": "E", "d2": "S"}, candidate_ids={"d1", "d2"})
        assert result["duplicate_id_count"] == 1
        assert result["complete_ranking"] is False
        assert result["metrics"]["duplicate_id_rate"] == pytest.approx(1 / 3)

    def test_incomplete_ranking_is_not_complete(self):
        result = scoring.score_query(["d1"], {"d1": "E", "d2": "S"}, candidate_ids={"d1", "d2"})
        assert result["complete_ranking"] is False
        assert result["metrics"]["recall@10"] == pytest.approx(1.0)

    def test_zero_relevant_flag(self):
        result = scoring.score_query(["d4"], {"d4": "I"}, candidate_ids={"d4"})
        assert result["zero_relevant"] is True

    def test_custom_relevant_labels_change_precision(self):
        result = scoring.score_query(
            ["d1", "d2"],
            QRELS,
            candidate_ids=set(QRELS),
            relevant_labels=("E", "S"),
        )
        assert result["metrics"]["precision@10"] == pytest.approx(0.2)


class TestJudgedOnly:
    def test_unjudged_ids_are_removed_from_positions(self):
        qrels = {"d1": "E", "d2": "S"}
        ranked = ["zzz", "d1", "d2"]
        result = scoring.score_query(ranked, qrels, candidate_ids={"d1", "d2", "zzz"})
        # 既存の全カタログ採点は未判定 ID が順位の枠を消費する
        assert result["metrics"]["esci_repo_ndcg"] == pytest.approx(
            scoring.ndcg(ranked, qrels, scoring.ESCI_REPO_NDCG)
        )
        assert result["metrics"]["esci_repo_ndcg"] < 1.0
        # judged-only は qrels 外を除いた順位で採点するので完全順になる
        assert result["metrics"]["judged_only.esci_repo_ndcg"] == pytest.approx(1.0)
        assert result["metrics"]["judged_only.esci_challenge_ndcg"] == pytest.approx(1.0)

    def test_catalog_unjudged_ids_are_also_removed(self):
        qrels = {"d1": "E"}
        ranked = ["d99", "d1"]
        result = scoring.score_query(ranked, qrels, candidate_ids={"d1", "d99"})
        assert result["unjudged_count"] == 1
        assert result["metrics"]["esci_repo_ndcg"] == pytest.approx(1.0 / math.log2(3))
        assert result["metrics"]["judged_only.esci_repo_ndcg"] == pytest.approx(1.0)

    def test_judged_only_preserves_order_among_judged_ids(self):
        qrels = {"d1": "E", "d2": "S"}
        ranked = ["zzz", "d2", "d1"]
        result = scoring.score_query(ranked, qrels, candidate_ids={"d1", "d2", "zzz"})
        expected = scoring.ndcg(["d2", "d1"], qrels, scoring.ESCI_REPO_NDCG)
        assert result["metrics"]["judged_only.esci_repo_ndcg"] == pytest.approx(expected)
        assert expected < 1.0

    def test_failure_scores_zero(self):
        result = scoring.score_query(None, QRELS, candidate_ids=set(QRELS), failure_reason="timeout")
        assert result["metrics"]["judged_only.esci_repo_ndcg"] == 0.0
        assert result["metrics"]["judged_only.esci_challenge_ndcg"] == 0.0


class TestSummarize:
    def test_failures_are_in_all_denominator_but_not_completed(self):
        good = scoring.score_query(["d1", "d3", "d2", "d4"], QRELS, candidate_ids=set(QRELS))
        bad = scoring.score_query(None, QRELS, candidate_ids=set(QRELS), failure_reason="timeout")
        records = [
            {"metrics": good["metrics"], "failure_reason": None},
            {"metrics": bad["metrics"], "failure_reason": "timeout"},
        ]
        summary = scoring.summarize(records)
        assert summary["n_records"] == 2
        assert summary["n_completed"] == 1
        assert summary["n_failed"] == 1
        assert summary["failures"] == {"timeout": 1}
        assert summary["all"]["esci_repo_ndcg"] == pytest.approx(0.5)
        assert summary["completed"]["esci_repo_ndcg"] == pytest.approx(1.0)
        assert summary["all"]["judged_only.esci_repo_ndcg"] == pytest.approx(0.5)
        assert summary["completed"]["judged_only.esci_repo_ndcg"] == pytest.approx(1.0)

    def test_empty_records_return_none(self):
        summary = scoring.summarize([])
        assert summary["n_records"] == 0
        assert summary["all"]["esci_repo_ndcg"] is None

    def test_missing_ranking_without_failure_reason_is_not_completed(self):
        # score_query(None, ...) は failed=True だが failure_reason は None。
        # failure_reason の有無だけで完了扱いにしてはいけない。
        result = scoring.score_query(None, QRELS, candidate_ids=set(QRELS))
        assert result["failure_reason"] is None
        assert result["failed"] is True
        summary = scoring.summarize([result])
        assert summary["n_records"] == 1
        assert summary["n_completed"] == 0
        assert summary["n_failed"] == 1
        assert summary["failures"] == {"failed_without_reason": 1}
        assert summary["completed"]["esci_repo_ndcg"] is None

    def test_ranked_none_record_without_failure_reason_is_failed(self):
        record = {
            "metrics": scoring.score_query("", QRELS, candidate_ids=set(QRELS))["metrics"],
            "failure_reason": None,
            "ranked_product_ids": None,
        }
        summary = scoring.summarize([record])
        assert summary["n_completed"] == 0
        assert summary["n_failed"] == 1
