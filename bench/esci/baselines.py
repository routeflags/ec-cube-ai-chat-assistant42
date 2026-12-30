"""参照ベースライン（LLM なし）: ランダムと BM25。

- ランダム: `query_id` と `seed` から決定的にシャッフル
- BM25: 候補集合内でタイトルのみ（`bm25-title`）または全文（`bm25-full`）を索引にする
- 日本語は分かち書きされていないので、NFKC + 小文字化のあと、ASCII 英数は単語、
  かな・漢字の連なりは文字 unigram + bigram にする（形態素解析は使わない）
- 同点・全スコア 0 は**入力順（候補シャッフル順）を保つ**（安定ソート）
"""

from __future__ import annotations

import math
import random
import re
import unicodedata
from collections import Counter
from dataclasses import dataclass, field
from typing import Iterable, Mapping, Sequence

_SEGMENT_RE = re.compile(r"[0-9a-z]+|[\u3040-\u30ff\u3400-\u4dbf\u4e00-\u9fff\uf900-\ufaff]+")


def tokenize(text: str | None) -> list[str]:
    """日本語向けの簡易トークン化（ASCII は単語、CJK は文字 unigram と bigram）。"""
    normalized = unicodedata.normalize("NFKC", text or "").lower()
    tokens: list[str] = []
    for segment in _SEGMENT_RE.findall(normalized):
        if segment.isascii():
            tokens.append(segment)
            continue
        tokens.extend(segment)
        if len(segment) >= 2:
            tokens.extend(segment[i : i + 2] for i in range(len(segment) - 1))
    return tokens


def random_ranking(
    query_id: str,
    candidate_ids: Iterable[str],
    *,
    seed: int = 0,
) -> list[str]:
    """候補を seed と query_id から決定的にシャッフルする。"""
    ids = sorted(str(pid) for pid in candidate_ids)
    rng = random.Random(f"esci-random:{seed}:{query_id}")
    rng.shuffle(ids)
    return ids


@dataclass
class Bm25Index:
    """候補集合全体の BM25 索引。"""

    doc_ids: list[str] = field(default_factory=list)
    term_freqs: list[Counter] = field(default_factory=list)
    doc_lengths: list[int] = field(default_factory=list)
    doc_freqs: Counter = field(default_factory=Counter)
    avgdl: float = 0.0
    k1: float = 1.2
    b: float = 0.75

    @classmethod
    def build(
        cls,
        texts: Mapping[str, str],
        *,
        k1: float = 1.2,
        b: float = 0.75,
    ) -> "Bm25Index":
        index = cls(k1=k1, b=b)
        index.doc_ids = sorted(texts)
        total_length = 0
        for doc_id in index.doc_ids:
            tokens = tokenize(texts[doc_id])
            freqs = Counter(tokens)
            index.term_freqs.append(freqs)
            index.doc_lengths.append(len(tokens))
            total_length += len(tokens)
            for term in freqs:
                index.doc_freqs[term] += 1
        index.avgdl = (total_length / len(index.doc_ids)) if index.doc_ids else 0.0
        return index

    def _idf(self, term: str) -> float:
        n = len(self.doc_ids)
        df = self.doc_freqs.get(term, 0)
        return math.log(1.0 + (n - df + 0.5) / (df + 0.5))

    def score(self, query: str, doc_id: str) -> float:
        try:
            position = self.doc_ids.index(doc_id)
        except ValueError:
            return 0.0
        freqs = self.term_freqs[position]
        doc_len = self.doc_lengths[position]
        if self.avgdl <= 0 or doc_len <= 0:
            return 0.0
        query_terms = Counter(tokenize(query))
        total = 0.0
        for term, query_tf in query_terms.items():
            tf = freqs.get(term, 0)
            if not tf:
                continue
            denominator = tf + self.k1 * (1.0 - self.b + self.b * doc_len / self.avgdl)
            total += query_tf * self._idf(term) * (tf * (self.k1 + 1.0)) / denominator
        return total

    def rank(self, query: str, candidate_ids: Sequence[str]) -> list[str]:
        """候補 ID をスコア降順で並べる。同点・スコア 0 は入力順を保つ。"""
        ordered = list(dict.fromkeys(str(pid) for pid in candidate_ids))
        scored = [(self.score(query, doc_id), index, doc_id) for index, doc_id in enumerate(ordered)]
        scored.sort(key=lambda item: (-item[0], item[1]))
        return [doc_id for _, _, doc_id in scored]


def bm25_ranking(
    query: str,
    candidate_ids_in_order: Sequence[str],
    texts: Mapping[str, str],
    *,
    k1: float = 1.2,
    b: float = 0.75,
    index: Bm25Index | None = None,
) -> list[str]:
    """候補 ID 列を BM25 で並べ替える。`texts` は候補集合全体を持つ。"""
    if not candidate_ids_in_order:
        return []
    if index is None:
        index = Bm25Index.build(texts, k1=k1, b=b)
    return index.rank(query, candidate_ids_in_order)
