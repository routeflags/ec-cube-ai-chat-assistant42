#!/usr/bin/env python3
"""ESCI Track B（EC-CUBE 商品検索）の関連性チューニング評価（検索のみ・LLM なし）。

T10a 用。`offline_search_eval.py` の評価条件（test 全 3,123 クエリ、カタログ
79,957 件、`scoring.score_query` で全カタログ採点、全クエリ分母）をそのまま使い、
製品実装（案 B: `ProductRepository::search()` + `ProductSearchNormalizer` +
`ProductSearchRanker`）に忠実なモデルの上で次を比較する:

- フィールド重み（name / search_word / product_code）
- 完全一致・前方一致・フレーズ一致・全トークン一致・一致トークン数のボーナス
- BM25 の k1 / b（候補内統計。製品と同じ結合トークン列でクエリを展開）
- 候補上限（500 / 1000 / 2000）と 1 段階目の軽量順位
- OR フォールバックの制限（1 文字語・高 df 語の除外、希少語 N 個に限定）
- トークン上限（4 / 6 / 8 / 10）と OR 実行のトークン上限
- top_k（評価は 10 / 20 / 50 / 100 を同時に出す）

製品との対応:
- 1 段階目 SQL: `LOWER(name/search_word/product_code) LIKE '%token%'` の AND、
  0 件かつトークン数 <= 6 なら OR。ORDER BY 完全一致名 →（OR のとき）一致
  トークン数 → update_date DESC, id DESC、LIMIT 候補上限。
  `search_word` は ESCI fixture では全件空。
- 2 段階目 PHP: 候補内 BM25。文書は `name + ' ' + search_word + ' ' + product_code`
  を `tokenizeBm25()`（`baselines.tokenize` 相当）で分割。クエリは SQL の
  トークン（正規化・重複除去・上限後）をスペースで連結して `tokenizeBm25()`。
  `df` / `avgdl` は候補内。同点は update_date DESC, id DESC。

全件は 1 variant あたり約 20 秒。`--variant-set` で目的別のグループを選ぶ。
結果は `Documents/ESCI_TRACK_B_TUNING.md` にまとめている。
"""

from __future__ import annotations

import argparse
import json
import math
import re
import sys
import time
from collections import Counter
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Callable, Mapping, Sequence

import numpy as np

_SCRIPT_DIR = Path(__file__).resolve().parent
_REPO_ROOT = Path(__file__).resolve().parents[3]
_BENCH_DIR = _REPO_ROOT / "bench"
for _path in (_SCRIPT_DIR, _BENCH_DIR):
    if str(_path) not in sys.path:
        sys.path.insert(0, str(_path))

import offline_search_eval as ose  # noqa: E402
from esci import baselines, dataset, download  # noqa: E402

DEFAULT_SEED = dataset.DEFAULT_SEED
WS_COLLAPSE_RE = re.compile(r"\s+")


def normalize_query_text(text: str) -> str:
    """PHP の `ProductSearchNormalizer::normalize()` 相当（NFKC＋小文字＋空白畳み込み）。"""
    return WS_COLLAPSE_RE.sub(" ", ose.nfkc_lower(text)).strip()


def tokenize_query(query: str, *, max_tokens: int | None = 8, dedupe: bool = True) -> list[str]:
    """PHP の `tokenizeQuery()` 相当（NFKC＋小文字＋スクリプト分割＋重複除去＋上限）。"""
    tokens = [t for t in ose.SCRIPT_RE.findall(ose.nfkc_lower(query)) if t]
    if dedupe:
        tokens = list(dict.fromkeys(tokens))
    if max_tokens is not None:
        tokens = tokens[:max_tokens]
    return tokens


def _member_mask(cands: np.ndarray, sorted_docs: np.ndarray) -> np.ndarray:
    """`cands` の各要素が昇順配列 `sorted_docs` に含まれるかの真偽配列。"""
    if len(cands) == 0:
        return np.zeros(0, dtype=bool)
    if len(sorted_docs) == 0:
        return np.zeros(len(cands), dtype=bool)
    pos = np.searchsorted(sorted_docs, cands)
    valid = pos < len(sorted_docs)
    pos2 = np.minimum(pos, len(sorted_docs) - 1)
    valid &= sorted_docs[pos2] == cands
    return valid


class FieldTokenIndex:
    """1 フィールド分の BM25 用転置（`baselines.tokenize` 相当、文書長も保持）。"""

    def __init__(self, texts: Sequence[str]) -> None:
        self.postings: dict[str, tuple[np.ndarray, np.ndarray]] = {}
        lengths = np.zeros(len(texts), dtype=np.int32)
        docs_by_term: dict[str, list[int]] = {}
        tfs_by_term: dict[str, list[int]] = {}
        for index, text in enumerate(texts):
            tokens = baselines.tokenize(text)
            lengths[index] = len(tokens)
            if not tokens:
                continue
            for term, tf in Counter(tokens).items():
                docs_by_term.setdefault(term, []).append(index)
                tfs_by_term.setdefault(term, []).append(tf)
        self.lengths = lengths
        for term, docs in docs_by_term.items():
            self.postings[term] = (
                np.asarray(docs, dtype=np.int32),
                np.asarray(tfs_by_term[term], dtype=np.float64),
            )


@dataclass(frozen=True)
class TuningConfig:
    """検索 1 方式分のパラメータ。すべて PHP にそのまま移植できる形にしている。"""

    max_tokens: int | None = 8
    dedupe: bool = True
    fallback_or: bool = True
    fallback_max_tokens: int | None = 6
    or_min_len: int = 1
    or_max_df: float | None = None
    or_rarest: int | None = None
    or_fallback_unfiltered: bool = False
    match_code: bool = True
    stage1: str = "product"  # product | name_hits | arbitrary
    candidate_limit: int | None = 1000
    doc_weights: tuple[float, float, float] = (1.0, 1.0, 1.0)  # name, search_word, code
    query_mode: str = "joined"  # joined（製品） | raw_query（旧オフライン）
    k1: float = 1.2
    b: float = 0.75
    bonus_exact: float = 0.0
    bonus_prefix: float = 0.0
    bonus_phrase: float = 0.0
    bonus_all_tokens: float = 0.0
    bonus_matched_token: float = 0.0


class TuningSearchEvaluator:
    """製品実装（案 B）に忠実な検索シミュレータ。"""

    def __init__(
        self,
        queries: Mapping[str, dataset.QueryRecord],
        *,
        search_words: Sequence[str] | None = None,
    ) -> None:
        self.queries = queries
        self.all_ids, self.raw_names, self.raw_codes = ose.build_catalog(queries)
        self.n_docs = len(self.all_ids)
        self.index_of = {pid: i for i, pid in enumerate(self.all_ids)}
        self.catalog_ids = frozenset(self.all_ids)
        if search_words is None:
            self.raw_search_words = [""] * self.n_docs
        else:
            if len(search_words) != self.n_docs:
                raise ValueError("search_words must align with the catalogue")
            self.raw_search_words = [str(word or "") for word in search_words]

        self.names_lower = [name.lower() for name in self.raw_names]
        self.codes_lower = [code.lower() for code in self.raw_codes]
        self.words_lower = [word.lower() for word in self.raw_search_words]
        self.names_norm = [normalize_query_text(name) for name in self.raw_names]

        self.name_lookup = ose.make_substring_lookup(
            self.names_lower, *ose.build_char_index(self.names_lower)
        )
        self.code_lookup = ose.make_substring_lookup(
            self.codes_lower, *ose.build_char_index(self.codes_lower)
        )
        if any(self.words_lower):
            self.word_lookup = ose.make_substring_lookup(
                self.words_lower, *ose.build_char_index(self.words_lower)
            )
        else:
            self.word_lookup = None
        self._no_code_lookup = self._make_union_lookup((self.name_lookup, self.word_lookup))
        self._combined_lookup = self._make_union_lookup(
            (self.name_lookup, self.word_lookup, self.code_lookup)
        )

        # BM25 用のフィールド別索引（文書長は重み付きで後から合成する）。
        self.field_indexes = [
            FieldTokenIndex(self.raw_names),
            FieldTokenIndex(self.raw_search_words),
            FieldTokenIndex(self.raw_codes),
        ]

        self._exact_lower_map: dict[str, np.ndarray] | None = None
        self._exact_norm_map: dict[str, np.ndarray] | None = None

    @staticmethod
    def _make_union_lookup(lookups: Sequence[Any]) -> Callable[[str], np.ndarray]:
        active = [lookup for lookup in lookups if lookup is not None]
        cache: dict[str, np.ndarray] = {}
        empty = np.empty(0, dtype=np.int32)

        def lookup(token: str) -> np.ndarray:
            cached = cache.get(token)
            if cached is not None:
                return cached
            arrays = [arr for arr in (field(token) for field in active) if len(arr)]
            if not arrays:
                result = empty
            elif len(arrays) == 1:
                result = arrays[0]
            else:
                result = np.unique(np.concatenate(arrays)).astype(np.int32)
            cache[token] = result
            return result

        return lookup

    def _build_exact_map(self, values: Sequence[str]) -> dict[str, np.ndarray]:
        buckets: dict[str, list[int]] = {}
        for index, value in enumerate(values):
            buckets.setdefault(value, []).append(index)
        return {key: np.asarray(docs, dtype=np.int32) for key, docs in buckets.items()}

    @property
    def exact_lower_map(self) -> dict[str, np.ndarray]:
        if self._exact_lower_map is None:
            self._exact_lower_map = self._build_exact_map(self.names_lower)
        return self._exact_lower_map

    @property
    def exact_norm_map(self) -> dict[str, np.ndarray]:
        if self._exact_norm_map is None:
            self._exact_norm_map = self._build_exact_map(self.names_norm)
        return self._exact_norm_map

    # --- 候補取得 ---
    def _lookup_for(self, cfg: TuningConfig):
        return self._combined_lookup if cfg.match_code else self._no_code_lookup

    @staticmethod
    def _match_and(tokens: Sequence[str], lookup) -> np.ndarray:
        if not tokens:
            return np.empty(0, dtype=np.int32)
        current = lookup(tokens[0])
        for token in tokens[1:]:
            if len(current) == 0:
                return np.empty(0, dtype=np.int32)
            current = np.intersect1d(current, lookup(token), assume_unique=True)
        return current

    @staticmethod
    def _match_or(tokens: Sequence[str], lookup) -> np.ndarray:
        arrays = [lookup(token) for token in tokens if token]
        arrays = [arr for arr in arrays if len(arr)]
        if not arrays:
            return np.empty(0, dtype=np.int32)
        if len(arrays) == 1:
            return arrays[0]
        return np.unique(np.concatenate(arrays))

    def _filter_or_tokens(self, tokens: Sequence[str], lookup, cfg: TuningConfig) -> list[str]:
        if cfg.or_min_len <= 1 and cfg.or_max_df is None and cfg.or_rarest is None:
            return list(tokens)
        original = list(tokens)
        selected = original
        if cfg.or_min_len > 1:
            selected = [t for t in selected if len(t) >= cfg.or_min_len]
        if cfg.or_max_df is not None or cfg.or_rarest is not None:
            df = {t: len(lookup(t)) for t in selected}
            # カタログに 1 件も無いトークンは一致し得ないので除く。
            selected = [t for t in selected if df[t] > 0]
            if cfg.or_max_df is not None:
                raw = float(cfg.or_max_df)
                threshold = raw if raw >= 1.0 else raw * self.n_docs
                selected = [t for t in selected if df[t] <= threshold]
            if cfg.or_rarest is not None and len(selected) > cfg.or_rarest:
                ranked = sorted(selected, key=lambda t: df[t])
                keep = set(ranked[: cfg.or_rarest])
                selected = [t for t in selected if t in keep]
        if not selected and cfg.or_fallback_unfiltered:
            return original
        return selected

    def _truncate_candidates(
        self,
        cands: np.ndarray,
        tokens: Sequence[str],
        query_norm: str,
        *,
        is_or: bool,
        lookup,
        cfg: TuningConfig,
    ) -> np.ndarray:
        if cfg.candidate_limit is None or len(cands) <= cfg.candidate_limit:
            return cands
        limit = cfg.candidate_limit
        if cfg.stage1 == "arbitrary":
            return cands[::-1][:limit]
        if cfg.stage1 not in ("product", "name_hits"):
            raise ValueError(f"unknown stage1: {cfg.stage1}")

        exact = np.zeros(len(cands), dtype=np.int8)
        exact_docs = self.exact_lower_map.get(query_norm)
        if exact_docs is not None:
            exact = _member_mask(cands, exact_docs).astype(np.int8)

        hits = np.zeros(len(cands), dtype=np.int32)
        if is_or or cfg.stage1 == "name_hits":
            token_lookup = self.name_lookup if cfg.stage1 == "name_hits" else lookup
            for token in tokens:
                posting = token_lookup(token)
                if len(posting):
                    hits += _member_mask(cands, posting)
        # 並び: 完全一致名優先 → 一致トークン数 DESC → product_id DESC（update_date, id 相当）。
        order = np.lexsort((-cands, -hits, -exact))
        return cands[order[:limit]]

    # --- 2 段階目: 候補内 BM25（フィールド重み付き） ---
    def _local_scores(
        self,
        cands: np.ndarray,
        query_terms: Mapping[str, int],
        cfg: TuningConfig,
    ) -> np.ndarray:
        if len(cands) == 0:
            return np.empty(0, dtype=np.float64)
        order = np.argsort(cands)
        sorted_c = cands[order]
        n_local = len(sorted_c)
        scores_sorted = np.zeros(n_local, dtype=np.float64)

        weights = cfg.doc_weights
        dl_sorted = np.zeros(n_local, dtype=np.float64)
        for index, weight in enumerate(weights):
            if weight:
                dl_sorted += weight * self.field_indexes[index].lengths[sorted_c]
        if n_local == 0:
            return np.empty(0, dtype=np.float64)
        avgdl = float(dl_sorted.mean())
        if avgdl <= 0.0:
            scores_orig = np.empty_like(scores_sorted)
            scores_orig[order] = scores_sorted
            return scores_orig

        k1 = cfg.k1
        b = cfg.b
        for term, query_tf in query_terms.items():
            tf_sorted = np.zeros(n_local, dtype=np.float64)
            found = False
            for index, weight in enumerate(weights):
                if not weight:
                    continue
                posting = self.field_indexes[index].postings.get(term)
                if posting is None:
                    continue
                docs, tfs = posting
                pos = np.searchsorted(sorted_c, docs)
                valid = pos < n_local
                pos2 = np.minimum(pos, n_local - 1)
                valid &= sorted_c[pos2] == docs
                if not valid.any():
                    continue
                tf_sorted[pos[valid]] += weight * tfs[valid]
                found = True
            if not found:
                continue
            matched = np.flatnonzero(tf_sorted > 0.0)
            if len(matched) == 0:
                continue
            df = len(matched)
            idf = math.log(1.0 + (n_local - df + 0.5) / (df + 0.5))
            tf = tf_sorted[matched]
            dl = dl_sorted[matched]
            denominator = tf + k1 * (1.0 - b + b * dl / avgdl)
            scores_sorted[matched] += (
                query_tf * idf * (tf * (k1 + 1.0)) / denominator
            )
        scores_orig = np.empty_like(scores_sorted)
        scores_orig[order] = scores_sorted
        return scores_orig

    def _bonus_scores(
        self,
        cands: np.ndarray,
        tokens: Sequence[str],
        query_norm: str,
        cfg: TuningConfig,
    ) -> np.ndarray:
        bonus = np.zeros(len(cands), dtype=np.float64)
        if len(cands) == 0:
            return bonus
        if query_norm and cfg.bonus_exact:
            docs = self.exact_norm_map.get(query_norm)
            if docs is not None:
                bonus += cfg.bonus_exact * _member_mask(cands, docs)
        if query_norm and (cfg.bonus_prefix or cfg.bonus_phrase):
            names = self.names_norm
            if cfg.bonus_prefix:
                prefix = np.fromiter(
                    (1.0 if names[int(doc)].startswith(query_norm) else 0.0 for doc in cands),
                    dtype=np.float64,
                    count=len(cands),
                )
                bonus += cfg.bonus_prefix * prefix
            if cfg.bonus_phrase:
                phrase = np.fromiter(
                    (1.0 if query_norm in names[int(doc)] else 0.0 for doc in cands),
                    dtype=np.float64,
                    count=len(cands),
                )
                bonus += cfg.bonus_phrase * phrase
        if tokens and (cfg.bonus_all_tokens or cfg.bonus_matched_token):
            matched = np.zeros(len(cands), dtype=np.int32)
            for token in tokens:
                posting = self.name_lookup(token)
                if len(posting):
                    matched += _member_mask(cands, posting)
            if cfg.bonus_matched_token:
                bonus += cfg.bonus_matched_token * matched
            if cfg.bonus_all_tokens:
                bonus += cfg.bonus_all_tokens * (matched == len(tokens))
        return bonus

    def rank(self, query: str, top_k: int, cfg: TuningConfig) -> list[str]:
        tokens = tokenize_query(query, max_tokens=cfg.max_tokens, dedupe=cfg.dedupe)
        if not tokens:
            return []
        query_norm = normalize_query_text(query)
        lookup = self._lookup_for(cfg)
        cands = self._match_and(tokens, lookup)
        is_or = False
        used_tokens: Sequence[str] = tokens
        if (
            len(cands) == 0
            and cfg.fallback_or
            and (cfg.fallback_max_tokens is None or len(tokens) <= cfg.fallback_max_tokens)
        ):
            or_tokens = self._filter_or_tokens(tokens, lookup, cfg)
            if or_tokens:
                cands = self._match_or(or_tokens, lookup)
                is_or = True
                used_tokens = or_tokens
        if len(cands) == 0:
            return []
        cands = self._truncate_candidates(
            cands, used_tokens, query_norm, is_or=is_or, lookup=lookup, cfg=cfg
        )

        if cfg.query_mode == "joined":
            query_terms = Counter(baselines.tokenize(" ".join(tokens)))
        elif cfg.query_mode == "raw_query":
            query_terms = Counter(baselines.tokenize(query))
        else:
            raise ValueError(f"unknown query_mode: {cfg.query_mode}")

        scores = self._local_scores(cands, query_terms, cfg)
        scores = scores + self._bonus_scores(cands, tokens, query_norm, cfg)
        order = np.lexsort((-cands, -scores))
        ordered = cands[order]
        return [self.all_ids[int(index)] for index in ordered[:top_k]]

    def variant(self, name: str) -> Callable[[str, int], list[str]]:
        if name not in TUNING_VARIANTS:
            raise ValueError(f"unknown tuning variant: {name}")
        cfg = TUNING_VARIANTS[name]
        return lambda query, top_k: self.rank(query, top_k, cfg)


# --- 比較する方式（単独効果を測るため、基準から 1 点だけ変える） ---
BASELINE = TuningConfig()

TUNING_VARIANTS: dict[str, TuningConfig] = {
    # 製品（T6b 案 B）に忠実な基準
    "baseline_product": BASELINE,
    # 旧オフライン評価（名前のみ照合・BM25 は元クエリ展開・code なし）の再現
    "baseline_legacy_sim": TuningConfig(
        match_code=False,
        doc_weights=(1.0, 0.0, 0.0),
        query_mode="raw_query",
    ),
    # フィールド重み
    "name2": TuningConfig(doc_weights=(2.0, 1.0, 1.0)),
    "name3": TuningConfig(doc_weights=(3.0, 1.0, 1.0)),
    "code05": TuningConfig(doc_weights=(1.0, 1.0, 0.5)),
    "code025": TuningConfig(doc_weights=(1.0, 1.0, 0.25)),
    "name_only_bm25": TuningConfig(doc_weights=(1.0, 1.0, 0.0)),
    "name2_code05": TuningConfig(doc_weights=(2.0, 1.0, 0.5)),
    "name2_code0": TuningConfig(doc_weights=(2.0, 1.0, 0.0)),
    # ボーナス（BM25 スコアに加算）
    "bonus_exact5": TuningConfig(bonus_exact=5.0),
    "bonus_exact10": TuningConfig(bonus_exact=10.0),
    "bonus_exact20": TuningConfig(bonus_exact=20.0),
    "bonus_prefix5": TuningConfig(bonus_prefix=5.0),
    "bonus_prefix10": TuningConfig(bonus_prefix=10.0),
    "bonus_phrase5": TuningConfig(bonus_phrase=5.0),
    "bonus_phrase10": TuningConfig(bonus_phrase=10.0),
    "bonus_alltokens5": TuningConfig(bonus_all_tokens=5.0),
    "bonus_alltokens10": TuningConfig(bonus_all_tokens=10.0),
    "bonus_matched1": TuningConfig(bonus_matched_token=1.0),
    "bonus_matched2": TuningConfig(bonus_matched_token=2.0),
    "bonus_matched3": TuningConfig(bonus_matched_token=3.0),
    "bonus_matched4": TuningConfig(bonus_matched_token=4.0),
    "bonus_matched5": TuningConfig(bonus_matched_token=5.0),
    "bonus_matched8": TuningConfig(bonus_matched_token=8.0),
    "bonus_matched10": TuningConfig(bonus_matched_token=10.0),
    "bonus_prefix20": TuningConfig(bonus_prefix=20.0),
    "bonus_prefix50": TuningConfig(bonus_prefix=50.0),
    "bonus_phrase20": TuningConfig(bonus_phrase=20.0),
    "bonus_phrase50": TuningConfig(bonus_phrase=50.0),
    # BM25 パラメータ
    "k1_10": TuningConfig(k1=1.0),
    "k1_15": TuningConfig(k1=1.5),
    "k1_20": TuningConfig(k1=2.0),
    "b_05": TuningConfig(b=0.5),
    "b_03": TuningConfig(b=0.3),
    "k1_15_b_05": TuningConfig(k1=1.5, b=0.5),
    "k1_20_b_05": TuningConfig(k1=2.0, b=0.5),
    "b_085": TuningConfig(b=0.85),
    "b_10": TuningConfig(b=1.0),
    "b_12": TuningConfig(b=1.2),
    # 候補数・1 段階順位
    "cand500": TuningConfig(candidate_limit=500),
    "cand2000": TuningConfig(candidate_limit=2000),
    "stage1_namehits": TuningConfig(stage1="name_hits"),
    "cand2000_stage1_namehits": TuningConfig(candidate_limit=2000, stage1="name_hits"),
    # OR フォールバックの制限
    "or_len2": TuningConfig(or_min_len=2),
    "or_len2_fb": TuningConfig(or_min_len=2, or_fallback_unfiltered=True),
    "or_df500": TuningConfig(or_max_df=500),
    "or_df1000": TuningConfig(or_max_df=1000),
    "or_df2000": TuningConfig(or_max_df=2000),
    "or_df5000": TuningConfig(or_max_df=5000),
    "or_df_frac02": TuningConfig(or_max_df=0.02),
    "or_df500_fb": TuningConfig(or_max_df=500, or_fallback_unfiltered=True),
    "or_df1000_fb": TuningConfig(or_max_df=1000, or_fallback_unfiltered=True),
    "or_df2000_fb": TuningConfig(or_max_df=2000, or_fallback_unfiltered=True),
    "or_rarest1": TuningConfig(or_rarest=1),
    "or_rarest2": TuningConfig(or_rarest=2),
    "or_rarest3": TuningConfig(or_rarest=3),
    "or_rarest2_fb": TuningConfig(or_rarest=2, or_fallback_unfiltered=True),
    "or_len2_rarest2": TuningConfig(or_min_len=2, or_rarest=2),
    "or_len2_rarest2_fb": TuningConfig(or_min_len=2, or_rarest=2, or_fallback_unfiltered=True),
    # トークン上限・OR 実行の語数上限
    "cap4": TuningConfig(max_tokens=4),
    "cap6": TuningConfig(max_tokens=6),
    "cap10": TuningConfig(max_tokens=10),
    "or_max4": TuningConfig(fallback_max_tokens=4),
    "or_max8": TuningConfig(fallback_max_tokens=8),
    # 組み合わせ（単独効果の大きい matched ボーナス・OR 上限 8・前方一致・候補数）
    "combo_matched2_or8": TuningConfig(
        fallback_max_tokens=8, bonus_matched_token=2.0
    ),
    "combo_matched2_or8_prefix5": TuningConfig(
        fallback_max_tokens=8, bonus_matched_token=2.0, bonus_prefix=5.0
    ),
    "combo_matched2_or8_prefix10": TuningConfig(
        fallback_max_tokens=8, bonus_matched_token=2.0, bonus_prefix=10.0
    ),
    "combo_matched2_or8_prefix20": TuningConfig(
        fallback_max_tokens=8, bonus_matched_token=2.0, bonus_prefix=20.0
    ),
    "combo_matched3_or8_prefix10": TuningConfig(
        fallback_max_tokens=8, bonus_matched_token=3.0, bonus_prefix=10.0
    ),
    "combo_matched5_or8_prefix10": TuningConfig(
        fallback_max_tokens=8, bonus_matched_token=5.0, bonus_prefix=10.0
    ),
    "combo_matched2_or8_cand2000": TuningConfig(
        fallback_max_tokens=8, bonus_matched_token=2.0, candidate_limit=2000
    ),
    "combo_matched2_or8_cap6": TuningConfig(
        fallback_max_tokens=8, bonus_matched_token=2.0, max_tokens=6
    ),
    "combo_matched2_or8_prefix10_cand2000": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=2.0,
        bonus_prefix=10.0,
        candidate_limit=2000,
    ),
    "combo_matched2_or8_prefix10_cand2000_code05": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=2.0,
        bonus_prefix=10.0,
        candidate_limit=2000,
        doc_weights=(2.0, 1.0, 0.5),
    ),
    "combo_matched2_or8_prefix10_or1000fb": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=2.0,
        bonus_prefix=10.0,
        or_max_df=1000,
        or_fallback_unfiltered=True,
    ),
    # 最終候補（単独効果の積み上げ）
    "combo_final_base": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=5.0,
        bonus_prefix=5.0,
        candidate_limit=2000,
    ),
    "combo_final_b10": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=5.0,
        bonus_prefix=5.0,
        candidate_limit=2000,
        b=1.0,
    ),
    "combo_final_or1000fb": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=5.0,
        bonus_prefix=5.0,
        candidate_limit=2000,
        or_max_df=1000,
        or_fallback_unfiltered=True,
    ),
    "combo_final_b10_or1000fb": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=5.0,
        bonus_prefix=5.0,
        candidate_limit=2000,
        b=1.0,
        or_max_df=1000,
        or_fallback_unfiltered=True,
    ),
    "combo_final_b10_matched8": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=8.0,
        bonus_prefix=5.0,
        candidate_limit=2000,
        b=1.0,
    ),
    "combo_final_b10_code05": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=5.0,
        bonus_prefix=5.0,
        candidate_limit=2000,
        b=1.0,
        doc_weights=(2.0, 1.0, 0.5),
    ),
    "combo_final_b10_cand1000": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=5.0,
        bonus_prefix=5.0,
        candidate_limit=1000,
        b=1.0,
    ),
    # 軽量案（候補数・BM25 パラメータは現行のまま）
    "combo_light_or8_matched5": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=5.0,
    ),
    "combo_light_or8_matched5_prefix5": TuningConfig(
        fallback_max_tokens=8,
        bonus_matched_token=5.0,
        bonus_prefix=5.0,
    ),
}

VARIANT_SETS: dict[str, list[str]] = {
    "reference": ["baseline_product", "baseline_legacy_sim"],
    "field": [
        "baseline_product",
        "name2",
        "name3",
        "code05",
        "code025",
        "name_only_bm25",
        "name2_code05",
        "name2_code0",
    ],
    "bonus": [
        "baseline_product",
        "bonus_exact5",
        "bonus_exact10",
        "bonus_exact20",
        "bonus_prefix5",
        "bonus_prefix10",
        "bonus_prefix20",
        "bonus_prefix50",
        "bonus_phrase5",
        "bonus_phrase10",
        "bonus_phrase20",
        "bonus_phrase50",
        "bonus_alltokens5",
        "bonus_alltokens10",
        "bonus_matched1",
        "bonus_matched2",
        "bonus_matched3",
        "bonus_matched4",
        "bonus_matched5",
        "bonus_matched8",
        "bonus_matched10",
    ],
    "bm25": [
        "baseline_product",
        "k1_10",
        "k1_15",
        "k1_20",
        "b_03",
        "b_05",
        "b_085",
        "b_10",
        "b_12",
        "k1_15_b_05",
        "k1_20_b_05",
    ],
    "candidates": [
        "baseline_product",
        "cand500",
        "cand2000",
        "stage1_namehits",
        "cand2000_stage1_namehits",
    ],
    "or": [
        "baseline_product",
        "or_len2",
        "or_len2_fb",
        "or_df500",
        "or_df1000",
        "or_df2000",
        "or_df5000",
        "or_df_frac02",
        "or_df500_fb",
        "or_df1000_fb",
        "or_df2000_fb",
        "or_rarest1",
        "or_rarest2",
        "or_rarest3",
        "or_rarest2_fb",
        "or_len2_rarest2",
        "or_len2_rarest2_fb",
    ],
    "tokens": [
        "baseline_product",
        "cap4",
        "cap6",
        "cap10",
        "or_max4",
        "or_max8",
    ],
    "combo": [
        "baseline_product",
        "bonus_matched2",
        "bonus_matched3",
        "bonus_matched4",
        "bonus_matched5",
        "combo_matched2_or8",
        "combo_matched2_or8_prefix5",
        "combo_matched2_or8_prefix10",
        "combo_matched2_or8_prefix20",
        "combo_matched3_or8_prefix10",
        "combo_matched5_or8_prefix10",
        "combo_matched2_or8_cand2000",
        "combo_matched2_or8_cap6",
        "combo_matched2_or8_prefix10_cand2000",
        "combo_matched2_or8_prefix10_cand2000_code05",
        "combo_matched2_or8_prefix10_or1000fb",
    ],
    "final": [
        "baseline_product",
        "or_max8",
        "bonus_matched5",
        "bonus_prefix5",
        "cand2000",
        "combo_final_base",
        "combo_final_b10",
        "combo_final_or1000fb",
        "combo_final_b10_or1000fb",
        "combo_final_b10_matched8",
        "combo_final_b10_code05",
        "combo_final_b10_cand1000",
        "combo_light_or8_matched5",
        "combo_light_or8_matched5_prefix5",
    ],
}
VARIANT_SETS["all"] = list(TUNING_VARIANTS)


def evaluate_tuning(
    evaluator: TuningSearchEvaluator,
    query_ids: Sequence[str],
    variants: Sequence[str],
    top_ks: Sequence[int],
) -> dict[str, dict[str, dict[str, float]]]:
    """`offline_search_eval.evaluate_queries` と同じ指標・同じ採点で集計する。"""
    return ose.evaluate_queries(evaluator, query_ids, variants, top_ks)


def parse_args(argv: Sequence[str] | None = None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="ESCI Track B 検索チューニング評価（検索のみ・LLM なし）")
    parser.add_argument("--queries", type=int, default=None, help="dataset.select_queries で選ぶクエリ数（既定: 全件）")
    parser.add_argument("--limit-queries", type=int, default=None, help="選んだクエリの先頭 N 件だけ評価（軽い確認用）")
    parser.add_argument("--seed", type=int, default=DEFAULT_SEED)
    parser.add_argument("--top-k", type=int, nargs="+", default=[10, 20, 50])
    parser.add_argument(
        "--variant-set",
        choices=sorted(VARIANT_SETS),
        default=None,
        help="目的別の variant グループ（--variants より優先されない）",
    )
    parser.add_argument("--variants", nargs="+", default=None, choices=list(TUNING_VARIANTS))
    parser.add_argument("--json-out", type=Path, default=None)
    parser.add_argument("--list-variants", action="store_true")
    parser.add_argument("--list-sets", action="store_true")
    return parser.parse_args(argv)


def main(argv: Sequence[str] | None = None) -> int:
    args = parse_args(argv)
    if args.list_variants:
        for name in TUNING_VARIANTS:
            print(name)
        return 0
    if args.list_sets:
        for name, members in VARIANT_SETS.items():
            print(f"{name}: {' '.join(members)}")
        return 0

    root = download.data_dir()
    started = time.time()
    queries, _ = ose.load_dataset(root)
    print(
        f"[esci-tuning] dataset: queries={len(queries)} data_dir={root} ({time.time() - started:.1f}s)",
        flush=True,
    )
    evaluator = TuningSearchEvaluator(queries)
    print(
        f"[esci-tuning] catalog: {evaluator.n_docs} products ({time.time() - started:.1f}s)",
        flush=True,
    )
    selected = dataset.select_queries(
        sorted(queries),
        args.queries if args.queries is not None else len(queries),
        seed=args.seed,
    )
    if args.limit_queries is not None:
        selected = selected[: args.limit_queries]
    if args.variants:
        variants = list(args.variants)
    elif args.variant_set:
        variants = list(VARIANT_SETS[args.variant_set])
    else:
        variants = list(TUNING_VARIANTS)

    results = evaluate_tuning(evaluator, selected, variants, args.top_k)
    for name in variants:
        cfg = TUNING_VARIANTS[name]
        print(f"\n## {name}  weights={cfg.doc_weights} k1={cfg.k1} b={cfg.b}")
        print("| top_k | n | repo nDCG | median | nDCG@10 | 0件率 | E含有率 | 未判定率 |")
        print("| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |")
        for k in args.top_k:
            row = results[name][k]
            print(
                f"| {k} | {row['n']} | {row['ndcg']:.4f} | {row['ndcg_median']:.4f} | "
                f"{row['ndcg@10']:.4f} | {row['zero_rate']:.4f} | {row['e_rate']:.4f} | "
                f"{row['unjudged_rate']:.4f} |"
            )
    if args.json_out:
        payload = {
            "top_k": list(args.top_k),
            "queries": len(selected),
            "seed": args.seed,
            "variants": results,
        }
        args.json_out.write_text(
            json.dumps(payload, ensure_ascii=False, indent=2, sort_keys=True) + "\n",
            encoding="utf-8",
        )
    print(f"\n[esci-tuning] done in {time.time() - started:.1f}s", flush=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
