from __future__ import annotations

import pytest

from esci import baselines


class TestTokenize:
    def test_ascii_and_cjk(self):
        tokens = baselines.tokenize("Bluetooth イヤホン")
        assert "bluetooth" in tokens
        assert "イヤ" in tokens
        assert "イヤホン" in tokens or "ヤホ" in tokens

    def test_nfkc_and_lower(self):
        assert baselines.tokenize("ＡＢＣ　１２３") == ["abc", "123"]

    def test_empty(self):
        assert baselines.tokenize("") == []
        assert baselines.tokenize(None) == []


class TestRandomBaseline:
    def test_deterministic_and_permutation(self):
        ids = [f"p{i}" for i in range(20)]
        first = baselines.random_ranking("q1", ids, seed=300)
        second = baselines.random_ranking("q1", list(reversed(ids)), seed=300)
        assert first == second
        assert sorted(first) == sorted(ids)

    def test_seed_and_query_change_order(self):
        ids = [f"p{i}" for i in range(20)]
        assert baselines.random_ranking("q1", ids, seed=300) != baselines.random_ranking("q1", ids, seed=301)
        assert baselines.random_ranking("q1", ids, seed=300) != baselines.random_ranking("q2", ids, seed=300)


class TestBm25:
    TEXTS = {
        "p1": "ワイヤレスイヤホン Bluetooth ノイズキャンセリング",
        "p2": "有線イヤホン カナル型",
        "p3": "キッチンタオル 吸水",
        "p4": "ロードシューズ ランニング",
    }

    def test_relevant_doc_ranks_first(self):
        index = baselines.Bm25Index.build(self.TEXTS)
        ranked = index.rank("ワイヤレス イヤホン", list(self.TEXTS))
        assert ranked[0] == "p1"

    def test_output_is_permutation_of_candidates(self):
        index = baselines.Bm25Index.build(self.TEXTS)
        candidate_ids = ["p3", "p1", "p2"]
        ranked = index.rank("イヤホン", candidate_ids)
        assert sorted(ranked) == sorted(candidate_ids)
        assert set(ranked[:2]) == {"p1", "p2"}

    def test_no_match_keeps_input_order(self):
        index = baselines.Bm25Index.build(self.TEXTS)
        candidate_ids = ["p4", "p1", "p3"]
        ranked = index.rank("存在しない語", candidate_ids)
        assert ranked == candidate_ids

    def test_ties_keep_input_order(self):
        texts = {"a": "イヤホン", "b": "イヤホン", "c": "イヤホン"}
        index = baselines.Bm25Index.build(texts)
        assert index.rank("イヤホン", ["c", "a", "b"]) == ["c", "a", "b"]

    def test_empty_candidates(self):
        assert baselines.bm25_ranking("x", [], self.TEXTS) == []

    def test_unknown_doc_id_scores_zero(self):
        index = baselines.Bm25Index.build(self.TEXTS)
        assert index.score("イヤホン", "missing") == 0.0
