#!/usr/bin/env python3
"""ESCI Track B（EC-CUBE 商品検索）のオフライン評価（検索のみ・LLM なし）。

`ESCI_DATA_DIR` の raw / cache から test split（jp, small_version=1）を読み、
`cache/products_jp.parquet` が無い場合は書き込まずにエラー終了する。

- カタログは S4 と同じ規則（79,957 件、`name=title[:255]`、`search_word=""`、
  `product_code=ESCI-JP-<product_id>`）で復元する。
- EC-CUBE 標準検索（クエリ全体 LIKE、任意順 = product_id 降順、top_k）、
  NFKC＋小文字化の全体 LIKE、空白／スクリプト境界のトークン分割（AND→OR）、
  BM25（`baselines.tokenize` 相当の全体統計／候補内統計）／軽量スコア
  （完全一致優先＋一致トークン数）、2 段階（候補上限 200/500/1000 → BM25）、
  カナ→ひらがな畳み込み、カタログ LOWER のみ等の variant を比較する。
- 採点は `scoring.score_query(..., candidate_ids=catalog_ids)`（全カタログ、0 件は 0 点、
  全クエリ分母）を使う。
- `--s4-check` で S4 実測の `ec-cube-standard` レコードと突き合わせる（純粋な
  product_id 降順と、S4 の二段階シード順の両方）。
- 結果は `Documents/ESCI_TRACK_B_OFFLINE_EVAL.md` にまとめている。

全 29 variant + S4 検算で約 12 分、`--queries 100` で軽く確認できる。
"""

from __future__ import annotations

import argparse
import json
import math
import re
import sys
import time
import unicodedata
from collections import Counter
from pathlib import Path
from typing import Any, Callable, Mapping, Sequence

import numpy as np

_REPO_ROOT = Path(__file__).resolve().parents[3]
_BENCH_DIR = _REPO_ROOT / "bench"
if str(_BENCH_DIR) not in sys.path:
    sys.path.insert(0, str(_BENCH_DIR))

from esci import baselines, dataset, download, scoring  # noqa: E402

DEFAULT_SEED = dataset.DEFAULT_SEED
SCRIPT_RE = re.compile(
    # スクリプト境界（ASCII 英数＋T6b 互換のため `_` `%` はトークン内に保持 /
    # ひらがな / カタカナ（ー含む。中点・は区切り） / 漢字）
    r"[0-9a-z_%]+|[\u3040-\u309f]+|[\u30a0-\u30fa\u30fc-\u30ff]+|[\u4e00-\u9fff]+"
)
WS_RE = re.compile(r"\S+")
KATA_TO_HIRA = {ord(c): ord(c) - 0x60 for c in map(chr, range(0x30A1, 0x30F7))}


def nfkc_lower(text: str) -> str:
    return unicodedata.normalize("NFKC", text or "").lower()


def norm_kana(text: str) -> str:
    """NFKC＋小文字化＋カタカナ→ひらがな（比較用の実験条件）。"""
    return nfkc_lower(text).translate(KATA_TO_HIRA)


def split_script(query: str, normalizer: Callable[[str], str] = nfkc_lower) -> list[str]:
    return [t for t in SCRIPT_RE.findall(normalizer(query)) if t]


def split_whitespace(query: str, normalizer: Callable[[str], str] = nfkc_lower) -> list[str]:
    return [t for t in WS_RE.findall(normalizer(query)) if t]


def check_data_available(root: Path) -> None:
    """読むだけ（`cache` を作らない）。足りなければ分かりやすく終了する。"""
    examples = download.raw_dir(root) / download.FILES["examples"].name
    products = download.raw_dir(root) / download.FILES["products"].name
    cache = download.cache_dir(root) / f"products_{dataset.LOCALE}.parquet"
    stamp = cache.with_suffix(".sha256")
    missing: list[str] = []
    if not examples.is_file():
        missing.append(str(examples))
    if not products.is_file():
        missing.append(str(products))
    expected = download.FILES["products"].sha256
    if not cache.is_file() or not stamp.is_file() or stamp.read_text(encoding="utf-8").strip() != expected:
        missing.append(f"{cache} (cache sha256 must be {expected})")
    if missing:
        raise SystemExit(
            "ESCI data is not available. Set ESCI_DATA_DIR to a prepared data directory "
            "(run `make bench-esci-data`): missing " + ", ".join(missing)
        )


def load_dataset(root: Path) -> tuple[dict[str, dataset.QueryRecord], Path]:
    """既存 dataset.py の読み方で test split を読む（dedupe・ラベル検証も同じ）。"""
    check_data_available(root)
    queries, stats = dataset.build_dataset("test", root=root)
    if stats.queries != dataset.EXPECTED_COUNTS["test"]["queries"] or stats.judgements != dataset.EXPECTED_COUNTS["test"]["judgements"]:
        raise SystemExit(
            f"unexpected test split counts: queries={stats.queries} judgements={stats.judgements}"
        )
    return queries, root


def build_catalog(queries: Mapping[str, dataset.QueryRecord]) -> tuple[list[str], list[str], list[str]]:
    """fixture と同じ規則でカタログ（79,957 件）を復元する。

    戻り値は product_id 昇順の (ids, names, codes)。
    `name=title[:255]`, `search_word=""`, `product_code=ESCI-JP-<product_id>`。
    """
    titles: dict[str, str] = {}
    for record in queries.values():
        for pid, candidate in record.candidates.items():
            if pid not in titles:
                titles[pid] = candidate.title or ""
    ids = sorted(titles)
    names = [titles[pid][:255] for pid in ids]
    codes = [dataset.product_code(pid) for pid in ids]
    return ids, names, codes


def build_char_index(names: Sequence[str]) -> tuple[dict[str, np.ndarray], dict[str, np.ndarray]]:
    """部分文字列検索用の文字 unigram / bigram 転置（doc index 昇順）。"""
    uni: dict[str, list[int]] = {}
    bi: dict[str, list[int]] = {}
    for index, text in enumerate(names):
        for ch in set(text):
            uni.setdefault(ch, []).append(index)
        seen: set[str] = set()
        for left, right in zip(text, text[1:]):
            gram = left + right
            if gram not in seen:
                seen.add(gram)
                bi.setdefault(gram, []).append(index)
    return (
        {key: np.asarray(value, dtype=np.int32) for key, value in uni.items()},
        {key: np.asarray(value, dtype=np.int32) for key, value in bi.items()},
    )


def make_substring_lookup(names: Sequence[str], uni: Mapping[str, np.ndarray], bi: Mapping[str, np.ndarray]):
    cache: dict[str, np.ndarray] = {}
    empty = np.empty(0, dtype=np.int32)

    def lookup(token: str) -> np.ndarray:
        cached = cache.get(token)
        if cached is not None:
            return cached
        if not token:
            result = empty
        elif len(token) == 1:
            result = uni.get(token, empty)
        else:
            best: np.ndarray | None = None
            impossible = False
            for i in range(len(token) - 1):
                posting = bi.get(token[i : i + 2])
                if posting is None or len(posting) == 0:
                    impossible = True
                    break
                if best is None or len(posting) < len(best):
                    best = posting
            if impossible:
                result = empty
            elif best is None:
                result = empty
            else:
                hits = [int(doc) for doc in best if token in names[int(doc)]]
                result = np.asarray(hits, dtype=np.int32)
        cache[token] = result
        return result

    return lookup


class Bm25Scorer:
    """baselines.Bm25Index と同じ式（NFKC・小文字・CJK unigram/bigram）を全件で高速化したもの。"""

    def __init__(self, raw_names: Sequence[str], *, k1: float = 1.2, b: float = 0.75) -> None:
        self.n_docs = len(raw_names)
        self.k1 = k1
        self.b = b
        doc_tokens = [baselines.tokenize(name) for name in raw_names]
        doc_len = np.asarray([len(tokens) for tokens in doc_tokens], dtype=np.float64)
        self.avgdl = float(doc_len.mean()) if self.n_docs else 0.0
        docs_by_term: dict[str, list[int]] = {}
        tfs_by_term: dict[str, list[int]] = {}
        for index, tokens in enumerate(doc_tokens):
            for term, tf in Counter(tokens).items():
                docs_by_term.setdefault(term, []).append(index)
                tfs_by_term.setdefault(term, []).append(tf)
        self.doc_len = doc_len
        self.postings: dict[str, tuple[np.ndarray, np.ndarray, np.ndarray]] = {}
        for term, docs in docs_by_term.items():
            doc_arr = np.asarray(docs, dtype=np.int32)
            tfs = np.asarray(tfs_by_term[term], dtype=np.float64)
            df = len(docs)
            idf = math.log(1.0 + (self.n_docs - df + 0.5) / (df + 0.5))
            weights = idf * (tfs * (k1 + 1.0)) / (
                tfs + k1 * (1.0 - b + b * doc_len[doc_arr] / self.avgdl)
            )
            self.postings[term] = (
                doc_arr,
                weights.astype(np.float32),
                np.asarray(tfs_by_term[term], dtype=np.int32),
            )

    def scores(self, query: str) -> np.ndarray:
        result = np.zeros(self.n_docs, dtype=np.float32)
        for term, query_tf in Counter(baselines.tokenize(query)).items():
            posting = self.postings.get(term)
            if posting is not None:
                docs, weights, _tfs = posting
                result[docs] += weights * query_tf
        return result

    def local_scores(self, cands: np.ndarray, query: str) -> np.ndarray:
        """候補集合だけを母集団にした BM25（df / avgdl を候補内で計算）。"""
        if len(cands) == 0:
            return np.empty(0, dtype=np.float64)
        order = np.argsort(cands)
        sorted_c = cands[order]
        n_local = len(sorted_c)
        doc_len_c = self.doc_len[sorted_c]
        avgdl_local = float(doc_len_c.mean())
        scores_sorted = np.zeros(n_local, dtype=np.float64)
        if avgdl_local <= 0:
            return scores_sorted
        for term, query_tf in Counter(baselines.tokenize(query)).items():
            posting = self.postings.get(term)
            if posting is None:
                continue
            docs, _weights, tfs = posting
            pos = np.searchsorted(sorted_c, docs)
            valid = pos < n_local
            pos2 = np.minimum(pos, n_local - 1)
            valid &= sorted_c[pos2] == docs
            if not valid.any():
                continue
            cpos = pos[valid]
            tf = tfs[valid].astype(np.float64)
            df = len(cpos)
            idf = math.log(1.0 + (n_local - df + 0.5) / (df + 0.5))
            dl = doc_len_c[cpos]
            contrib = idf * (tf * (self.k1 + 1.0)) / (
                tf + self.k1 * (1.0 - self.b + self.b * dl / avgdl_local)
            )
            scores_sorted[cpos] += query_tf * contrib
        scores_orig = np.empty_like(scores_sorted)
        scores_orig[order] = scores_sorted
        return scores_orig


class SearchEvaluator:
    def __init__(self, queries: Mapping[str, dataset.QueryRecord]) -> None:
        self.queries = queries
        self.all_ids, self.raw_names, self.codes = build_catalog(queries)
        self.n_docs = len(self.all_ids)
        self.index_of = {pid: i for i, pid in enumerate(self.all_ids)}
        self.catalog_ids = frozenset(self.all_ids)
        self.names_norm = [nfkc_lower(name) for name in self.raw_names]
        self.names_lower = [name.lower() for name in self.raw_names]
        self.names_kana = [norm_kana(name) for name in self.raw_names]
        self.lookup_norm = make_substring_lookup(self.names_norm, *build_char_index(self.names_norm))
        self.lookup_lower = make_substring_lookup(self.names_lower, *build_char_index(self.names_lower))
        self.lookup_kana = make_substring_lookup(self.names_kana, *build_char_index(self.names_kana))
        self.bm25 = Bm25Scorer(self.raw_names)

    # --- 候補の取得 ---
    @staticmethod
    def _match_and(tokens: Sequence[str], lookup) -> np.ndarray:
        arrays = [lookup(token) for token in tokens]
        if not arrays:
            return np.empty(0, dtype=np.int32)
        current = arrays[0]
        for arr in arrays[1:]:
            if len(current) == 0 or len(arr) == 0:
                return np.empty(0, dtype=np.int32)
            current = np.intersect1d(current, arr, assume_unique=True)
        return current

    @staticmethod
    def _match_or(tokens: Sequence[str], lookup) -> np.ndarray:
        arrays = [lookup(token) for token in tokens if token]
        if not arrays:
            return np.empty(0, dtype=np.int32)
        if len(arrays) == 1:
            return arrays[0]
        return np.unique(np.concatenate(arrays))

    # --- 順位付け（doc index 昇順配列 → product_id 列） ---
    def _arbitrary(self, cands: np.ndarray) -> np.ndarray:
        # 任意順 = ORDER BY update_date DESC, id DESC 相当（product_id 降順）。
        return cands[::-1]

    def _light(self, cands: np.ndarray, tokens: Sequence[str], query_norm: str, lookup, names) -> np.ndarray:
        if len(cands) == 0:
            return cands
        exact = np.asarray([names[int(doc)] == query_norm for doc in cands], dtype=np.int8)
        matched = np.zeros(len(cands), dtype=np.int32)
        for token in dict.fromkeys(tokens):
            posting = lookup(token)
            if len(posting) == 0:
                continue
            pos = np.searchsorted(posting, cands)
            pos = np.minimum(pos, len(posting) - 1)
            matched += posting[pos] == cands
        order = np.lexsort((-cands, -matched, -exact))
        return cands[order]

    def _bm25(self, cands: np.ndarray, query: str) -> np.ndarray:
        if len(cands) == 0:
            return cands
        scores = self.bm25.scores(query)[cands]
        order = np.lexsort((-cands, -scores))
        return cands[order]

    def _bm25_local(self, cands: np.ndarray, query: str) -> np.ndarray:
        if len(cands) == 0:
            return cands
        scores = self.bm25.local_scores(cands, query)
        order = np.lexsort((-cands, -scores))
        return cands[order]

    def _to_ids(self, indices: Sequence[int], top_k: int) -> list[str]:
        return [self.all_ids[int(i)] for i in indices[:top_k]]

    # --- 各検索方式 ---
    def standard_like(self, query: str, top_k: int) -> list[str]:
        import pyarrow as pa
        import pyarrow.compute as pc

        if not hasattr(self, "_names_arr"):
            self._names_arr = pa.array(self.raw_names)
            self._codes_arr = pa.array(self.codes)
        if query == "":
            return self._to_ids(range(self.n_docs - 1, -1, -1), top_k)
        mask = pc.or_(
            pc.match_substring(self._names_arr, query),
            pc.match_substring(self._codes_arr, query),
        )
        matched = np.flatnonzero(np.asarray(mask))
        return self._to_ids(matched[::-1], top_k)

    def norm_whole(self, query: str, top_k: int, ranker: str) -> list[str]:
        normalized = nfkc_lower(query)
        cands = self.lookup_norm(normalized) if normalized else np.empty(0, dtype=np.int32)
        if ranker == "arbitrary":
            ordered = self._arbitrary(cands)
        elif ranker == "bm25":
            ordered = self._bm25(cands, query)
        else:
            raise ValueError(ranker)
        return self._to_ids(ordered, top_k)

    def token_search(
        self,
        query: str,
        top_k: int,
        *,
        splitter: Callable[[str, Callable[[str], str]], list[str]],
        normalizer: Callable[[str], str],
        lookup,
        names: Sequence[str],
        fallback_or: bool,
        ranker: str,
        max_tokens: int | None = None,
        stage1_limit: int | None = None,
        fallback_max_tokens: int | None = None,
    ) -> list[str]:
        tokens = splitter(query, normalizer)
        if max_tokens is not None:
            tokens = tokens[:max_tokens]
        cands = self._match_and(tokens, lookup)
        if len(cands) == 0 and fallback_or and (
            fallback_max_tokens is None or len(tokens) <= fallback_max_tokens
        ):
            cands = self._match_or(tokens, lookup)
        if stage1_limit is not None:
            # 2 段階案: SQL/軽量スコアで候補を絞ってから最終順位付けする。
            cands = self._light(cands, tokens, normalizer(query), lookup, names)[:stage1_limit]
        if ranker == "arbitrary":
            ordered = self._arbitrary(cands)
        elif ranker == "light":
            ordered = self._light(cands, tokens, normalizer(query), lookup, names)
        elif ranker == "bm25":
            ordered = self._bm25(cands, query)
        elif ranker == "local_bm25":
            ordered = self._bm25_local(cands, query)
        else:
            raise ValueError(ranker)
        return self._to_ids(ordered, top_k)

    def variant(self, name: str) -> Callable[[str, int], list[str]]:
        if name == "standard_like":
            return self.standard_like
        if name == "norm_whole_arb":
            return lambda q, k: self.norm_whole(q, k, "arbitrary")
        if name == "norm_whole_bm25":
            return lambda q, k: self.norm_whole(q, k, "bm25")
        specs: dict[str, dict[str, Any]] = {
            "tok_ws_and_arb": dict(splitter=split_whitespace, fallback_or=False, ranker="arbitrary"),
            "tok_ws_and_bm25": dict(splitter=split_whitespace, fallback_or=False, ranker="bm25"),
            "tok_ws_andor_bm25": dict(splitter=split_whitespace, fallback_or=True, ranker="bm25"),
            "tok_script_and_arb": dict(splitter=split_script, fallback_or=False, ranker="arbitrary"),
            "tok_script_and_light": dict(splitter=split_script, fallback_or=False, ranker="light"),
            "tok_script_and_bm25": dict(splitter=split_script, fallback_or=False, ranker="bm25"),
            "tok_script_andor_arb": dict(splitter=split_script, fallback_or=True, ranker="arbitrary"),
            "tok_script_andor_light": dict(splitter=split_script, fallback_or=True, ranker="light"),
            "tok_script_andor_bm25": dict(splitter=split_script, fallback_or=True, ranker="bm25"),
            "tok_script_andor_2stage200": dict(
                splitter=split_script, fallback_or=True, ranker="bm25", stage1_limit=200
            ),
            "tok_script_andor_2stage500": dict(
                splitter=split_script, fallback_or=True, ranker="bm25", stage1_limit=500
            ),
            "tok_script_andor_2stage1000": dict(
                splitter=split_script, fallback_or=True, ranker="bm25", stage1_limit=1000
            ),
            "tok_script_cap8_andor_bm25": dict(
                splitter=split_script, fallback_or=True, ranker="bm25", max_tokens=8
            ),
            "tok_script_andor_max4_bm25": dict(
                splitter=split_script, fallback_or=True, ranker="bm25", fallback_max_tokens=4
            ),
            "tok_script_andor_max6_bm25": dict(
                splitter=split_script, fallback_or=True, ranker="bm25", fallback_max_tokens=6
            ),
            "tok_script_andor_2stage500_max6": dict(
                splitter=split_script, fallback_or=True, ranker="bm25",
                stage1_limit=500, fallback_max_tokens=6,
            ),
            "tok_script_andor_local_bm25": dict(
                splitter=split_script, fallback_or=True, ranker="local_bm25"
            ),
            "tok_script_andor_2stage500_local_bm25": dict(
                splitter=split_script, fallback_or=True, ranker="local_bm25", stage1_limit=500
            ),
        }
        if name in specs:
            spec = specs[name]
            return lambda q, k: self.token_search(
                q, k, normalizer=nfkc_lower, lookup=self.lookup_norm, names=self.names_norm, **spec
            )
        if name == "tok_script_andor_bm25_kana":
            return lambda q, k: self.token_search(
                q, k, splitter=split_script, normalizer=norm_kana, lookup=self.lookup_kana,
                names=self.names_kana, fallback_or=True, ranker="bm25",
            )
        if name == "tok_script_andor_bm25_lower_only":
            # カタログ側は SQL の LOWER() のみ（NFKC なし）、クエリ側は NFKC＋lower。
            return lambda q, k: self.token_search(
                q, k, splitter=split_script, normalizer=nfkc_lower, lookup=self.lookup_lower,
                names=self.names_lower, fallback_or=True, ranker="bm25",
            )
        if name == "tok_script_andor_2stage500_kana":
            return lambda q, k: self.token_search(
                q, k, splitter=split_script, normalizer=norm_kana, lookup=self.lookup_kana,
                names=self.names_kana, fallback_or=True, ranker="bm25", stage1_limit=500,
            )
        kana_common = dict(
            splitter=split_script,
            normalizer=norm_kana,
            lookup=self.lookup_kana,
            names=self.names_kana,
            fallback_or=True,
            max_tokens=8,
            fallback_max_tokens=6,
        )
        if name == "tok_script_kana_cap8_max6_andor_bm25":
            return lambda q, k: self.token_search(q, k, ranker="bm25", **kana_common)
        if name == "tok_script_kana_cap8_max6_andor_2stage1000":
            return lambda q, k: self.token_search(
                q, k, ranker="bm25", stage1_limit=1000, **kana_common
            )
        if name == "tok_script_kana_cap8_max6_andor_2stage1000_local":
            return lambda q, k: self.token_search(
                q, k, ranker="local_bm25", stage1_limit=1000, **kana_common
            )
        if name == "tok_script_kana_cap8_max6_andor_2stage500_local":
            return lambda q, k: self.token_search(
                q, k, ranker="local_bm25", stage1_limit=500, **kana_common
            )
        if name == "tok_script_max6_andor_2stage1000_local_lower_only":
            # スキーマ変更なし案: カタログ側は SQL の LOWER(name) 相当のみ。
            return lambda q, k: self.token_search(
                q, k,
                splitter=split_script,
                normalizer=nfkc_lower,
                lookup=self.lookup_lower,
                names=self.names_lower,
                fallback_or=True,
                ranker="local_bm25",
                max_tokens=8,
                fallback_max_tokens=6,
                stage1_limit=1000,
            )
        raise ValueError(f"unknown variant: {name}")


VARIANT_NAMES = [
    "standard_like",
    "norm_whole_arb",
    "norm_whole_bm25",
    "tok_ws_and_arb",
    "tok_ws_and_bm25",
    "tok_ws_andor_bm25",
    "tok_script_and_arb",
    "tok_script_and_light",
    "tok_script_and_bm25",
    "tok_script_andor_arb",
    "tok_script_andor_light",
    "tok_script_andor_bm25",
    "tok_script_andor_bm25_kana",
    "tok_script_andor_2stage200",
    "tok_script_andor_2stage500",
    "tok_script_andor_2stage1000",
    "tok_script_andor_2stage500_kana",
    "tok_script_cap8_andor_bm25",
    "tok_script_andor_max4_bm25",
    "tok_script_andor_max6_bm25",
    "tok_script_andor_2stage500_max6",
    "tok_script_andor_bm25_lower_only",
    "tok_script_andor_local_bm25",
    "tok_script_andor_2stage500_local_bm25",
    "tok_script_kana_cap8_max6_andor_bm25",
    "tok_script_kana_cap8_max6_andor_2stage1000",
    "tok_script_kana_cap8_max6_andor_2stage1000_local",
    "tok_script_kana_cap8_max6_andor_2stage500_local",
    "tok_script_max6_andor_2stage1000_local_lower_only",
]


def evaluate_queries(
    evaluator: SearchEvaluator,
    query_ids: Sequence[str],
    variants: Sequence[str],
    top_ks: Sequence[int],
) -> dict[str, dict[str, dict[str, float]]]:
    max_k = max(top_ks)
    rankers = {name: evaluator.variant(name) for name in variants}
    results: dict[str, dict[str, dict[str, float]]] = {name: {k: {} for k in top_ks} for name in variants}
    for name in variants:
        rank_fn = rankers[name]
        buckets: dict[int, list[tuple[float, float, float, float, float]]] = {k: [] for k in top_ks}
        for query_id in query_ids:
            record = evaluator.queries[query_id]
            qrels = record.qrels()
            ranked = rank_fn(record.query, max_k)
            for k in top_ks:
                top = ranked[:k]
                scored = scoring.score_query(top, qrels, candidate_ids=evaluator.catalog_ids)
                metrics = scored["metrics"]
                has_e = 1.0 if any(qrels.get(pid) == "E" for pid in top) else 0.0
                buckets[k].append(
                    (
                        float(metrics["esci_repo_ndcg"]),
                        float(metrics["esci_repo_ndcg@10"]),
                        1.0 if scored["n_ranked"] == 0 else 0.0,
                        has_e,
                        float(metrics["unjudged_rate"]),
                    )
                )
        for k in top_ks:
            values = buckets[k]
            ndcg = np.asarray([v[0] for v in values])
            ndcg10 = np.asarray([v[1] for v in values])
            zeros = np.asarray([v[2] for v in values])
            erate = np.asarray([v[3] for v in values])
            unjudged = np.asarray([v[4] for v in values])
            results[name][k] = {
                "n": len(values),
                "ndcg": float(ndcg.mean()),
                "ndcg_median": float(np.median(ndcg)),
                "ndcg_p25": float(np.percentile(ndcg, 25)),
                "ndcg_p75": float(np.percentile(ndcg, 75)),
                "ndcg_p90": float(np.percentile(ndcg, 90)),
                "ndcg_zero_rate": float((ndcg == 0.0).mean()),
                "ndcg_ge_0_6_rate": float((ndcg >= 0.6).mean()),
                "ndcg@10": float(ndcg10.mean()),
                "zero_rate": float(zeros.mean()),
                "e_rate": float(erate.mean()),
                "unjudged_rate": float(unjudged.mean()),
            }
    return results


def s4_seed_order_ids(queries: Mapping[str, dataset.QueryRecord], root: Path) -> list[str] | None:
    """S4 カタログの `id` 昇順を復元する（n100 を先に投入し、残りを product_id 昇順）。

    S4 は S3 の 100 クエリ fixture（2,949 件）を先に投入した後、全クエリ fixture を
    upsert した。既存行の `id` は残るため、S4 の `ORDER BY update_date DESC, id DESC`
    は単純な product_id 降順と少しずれる。fixture が無ければ None。
    """
    catalog = {pid for record in queries.values() for pid in record.candidates}
    fixture_dir = root / "fixtures"
    paths = [fixture_dir / "test-seed300-n100.json", fixture_dir / "test-seed300-n3123.json"]
    if not all(path.is_file() for path in paths):
        return None
    ordered: list[str] = []
    seen: set[str] = set()
    for path in paths:
        data = json.loads(path.read_text(encoding="utf-8"))
        for product in data.get("products") or []:
            pid = str(product.get("external_product_id"))
            if pid in catalog and pid not in seen:
                seen.add(pid)
                ordered.append(pid)
        del data
    if len(ordered) != len(catalog):
        return None
    return ordered


def compute_standard_rankings(
    evaluator: SearchEvaluator,
    queries: Mapping[str, dataset.QueryRecord],
    query_ids: Sequence[str],
    *,
    seed_order_ids: Sequence[str] | None = None,
    top_k: int = 10,
) -> tuple[dict[str, list[str]], dict[str, list[str]] | None]:
    """現行 EC-CUBE 標準検索（クエリ全体 LIKE、任意順、top10）を全クエリで再現する。"""
    import pyarrow as pa
    import pyarrow.compute as pc

    names_arr = pa.array(evaluator.raw_names)
    codes_arr = pa.array(evaluator.codes)
    seed_pos: np.ndarray | None = None
    if seed_order_ids is not None:
        seed_pos = np.empty(evaluator.n_docs, dtype=np.int64)
        for position, pid in enumerate(seed_order_ids):
            seed_pos[evaluator.index_of[pid]] = position
    pure: dict[str, list[str]] = {}
    s4_order: dict[str, list[str]] | None = {} if seed_pos is not None else None
    for query_id in query_ids:
        query = queries[query_id].query
        if query == "":
            matched = np.arange(evaluator.n_docs, dtype=np.int64)
        else:
            mask = pc.or_(
                pc.match_substring(names_arr, query),
                pc.match_substring(codes_arr, query),
            )
            matched = np.flatnonzero(np.asarray(mask)).astype(np.int64)
        pure[query_id] = [evaluator.all_ids[int(i)] for i in matched[::-1][:top_k]]
        if s4_order is not None and seed_pos is not None:
            positions = seed_pos[matched]
            ordered = matched[np.argsort(-positions, kind="stable")]
            s4_order[query_id] = [evaluator.all_ids[int(i)] for i in ordered[:top_k]]
    return pure, s4_order


def read_s4_standard_records(records_path: Path) -> dict[str, dict[str, Any]]:
    """S4 の `ec-cube-standard` レコードをクエリ単位に集計する。"""
    by_query: dict[str, dict[str, Any]] = {}
    total = 0
    failed = 0
    success_ndcg: list[float] = []
    all_ndcg: list[float] = []
    zero_success = 0
    with records_path.open(encoding="utf-8") as handle:
        for line in handle:
            if '"ec-cube-standard"' not in line:
                continue
            record = json.loads(line)
            if record.get("surface") != "ec-cube-standard":
                continue
            total += 1
            query_id = str(record.get("query_id"))
            entry = by_query.setdefault(query_id, {"lists": [], "all_ndcg": [], "fail": 0})
            if record.get("failure_reason"):
                failed += 1
                entry["fail"] += 1
                entry["all_ndcg"].append(0.0)
                all_ndcg.append(0.0)
                continue
            ndcg_value = float((record.get("metrics") or {}).get("esci_repo_ndcg") or 0.0)
            entry["all_ndcg"].append(ndcg_value)
            all_ndcg.append(ndcg_value)
            success_ndcg.append(ndcg_value)
            if int(record.get("n_ranked") or 0) == 0:
                zero_success += 1
            entry["lists"].append(tuple(str(pid) for pid in (record.get("ranked_product_ids") or [])))
    for entry in by_query.values():
        entry["majority"] = Counter(entry["lists"]).most_common(1)[0][0] if entry["lists"] else None
        entry["mean_all"] = float(np.mean(entry["all_ndcg"])) if entry["all_ndcg"] else 0.0
    return {
        "records": total,
        "failed": failed,
        "success": total - failed,
        "all_ndcg_mean": float(np.mean(all_ndcg)) if all_ndcg else 0.0,
        "success_ndcg_mean": float(np.mean(success_ndcg)) if success_ndcg else 0.0,
        "success_zero_rate": zero_success / (total - failed) if total > failed else 0.0,
        "by_query": by_query,
    }


def calibrate_s4(
    evaluator: SearchEvaluator,
    queries: Mapping[str, dataset.QueryRecord],
    root: Path,
    records_path: Path,
) -> dict[str, Any]:
    """S4 の実測標準検索とオフライン再現を突き合わせる。"""
    if not records_path.is_file():
        return {"error": f"records not found: {records_path}"}
    s4 = read_s4_standard_records(records_path)
    s4["sim"] = {}
    seed_order = s4_seed_order_ids(queries, root)
    query_ids = sorted(queries)
    qids100 = dataset.select_queries(query_ids, 100, seed=DEFAULT_SEED)
    pure, s4_order = compute_standard_rankings(
        evaluator, queries, query_ids, seed_order_ids=seed_order, top_k=10
    )
    for order_name, rankings in (("pure_pid_desc", pure), ("s4_seed_order", s4_order)):
        if rankings is None:
            continue
        ndcgs: dict[str, float] = {}
        zeros = 0
        for query_id in query_ids:
            ranked = rankings[query_id]
            scored = scoring.score_query(
                ranked, queries[query_id].qrels(), candidate_ids=evaluator.catalog_ids
            )
            ndcgs[query_id] = float(scored["metrics"]["esci_repo_ndcg"])
            if scored["n_ranked"] == 0:
                zeros += 1
        exact = 0
        same_set = 0
        total = 0
        for query_id, entry in s4["by_query"].items():
            majority = entry.get("majority")
            if majority is None:
                continue
            total += 1
            simulated = tuple(rankings[query_id])
            if simulated == majority:
                exact += 1
            if set(simulated) == set(majority):
                same_set += 1
        s4["sim"][order_name] = {
            "all_ndcg_mean": float(np.mean(list(ndcgs.values()))),
            "ndcg_mean_100q": float(np.mean([ndcgs[qid] for qid in qids100])),
            "zero_rate": zeros / len(query_ids),
            "exact_list_match": exact,
            "same_set_match": same_set,
            "list_total": total,
        }
    s4["ndcg_mean_100q"] = float(
        np.mean([s4["by_query"][qid]["mean_all"] for qid in qids100 if qid in s4["by_query"]])
    )
    # by_query は大きいので JSON 出力からは外す（呼び出し側で pop する）
    return s4


def parse_args(argv: Sequence[str] | None = None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="ESCI Track B オフライン検索評価（検索のみ・LLM なし）")
    parser.add_argument("--queries", type=int, default=None, help="dataset.select_queries で選ぶクエリ数（既定: 全件）")
    parser.add_argument("--limit-queries", type=int, default=None, help="選んだクエリの先頭 N 件だけ評価（軽い確認用）")
    parser.add_argument("--seed", type=int, default=DEFAULT_SEED)
    parser.add_argument("--top-k", type=int, nargs="+", default=[10, 20, 50])
    parser.add_argument("--variants", nargs="+", default=None, choices=VARIANT_NAMES)
    parser.add_argument("--s4-check", action="store_true", help="S4 実測の標準検索と突き合わせる")
    parser.add_argument(
        "--s4-records",
        type=Path,
        default=None,
        help="S4 の records.jsonl（既定: <ESCI_DATA_DIR>/runs/s4-luna/records.jsonl）",
    )
    parser.add_argument("--json-out", type=Path, default=None)
    return parser.parse_args(argv)


def main(argv: Sequence[str] | None = None) -> int:
    args = parse_args(argv)
    root = download.data_dir()
    started = time.time()
    queries, _ = load_dataset(root)
    print(f"[esci-offline] dataset: queries={len(queries)} data_dir={root} ({time.time() - started:.1f}s)", flush=True)
    evaluator = SearchEvaluator(queries)
    print(
        f"[esci-offline] catalog: {evaluator.n_docs} products ({time.time() - started:.1f}s)",
        flush=True,
    )
    selected = dataset.select_queries(sorted(queries), args.queries if args.queries is not None else len(queries), seed=args.seed)
    if args.limit_queries is not None:
        selected = selected[: args.limit_queries]
    variants = args.variants or VARIANT_NAMES
    results = evaluate_queries(evaluator, selected, variants, args.top_k)
    for name in variants:
        print(f"\n## {name}")
        print("| top_k | n | repo nDCG | median | nDCG@10 | 0件率 | E含有率 | 未判定率 |")
        print("| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |")
        for k in args.top_k:
            row = results[name][k]
            print(
                f"| {k} | {row['n']} | {row['ndcg']:.4f} | {row['ndcg_median']:.4f} | "
                f"{row['ndcg@10']:.4f} | {row['zero_rate']:.4f} | {row['e_rate']:.4f} | {row['unjudged_rate']:.4f} |"
            )
    calibration: dict[str, Any] | None = None
    if args.s4_check:
        records_path = args.s4_records or (root / "runs" / "s4-luna" / "records.jsonl")
        print(f"\n[esci-offline] S4 calibration: {records_path}", flush=True)
        calibration = calibrate_s4(evaluator, queries, root, records_path)
        calibration.pop("by_query", None)
        print(json.dumps(calibration, ensure_ascii=False, indent=2, sort_keys=True), flush=True)
    if args.json_out:
        payload = {"variants": results, "s4_calibration": calibration}
        args.json_out.write_text(
            json.dumps(payload, ensure_ascii=False, indent=2, sort_keys=True) + "\n", encoding="utf-8"
        )
    print(f"\n[esci-offline] done in {time.time() - started:.1f}s", flush=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
