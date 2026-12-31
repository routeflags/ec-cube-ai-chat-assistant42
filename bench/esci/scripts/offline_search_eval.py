#!/usr/bin/env python3
"""WIP: ESCI Track B（EC-CUBE 商品検索）のオフライン評価（検索のみ・LLM なし）。

現時点でできていること（100 クエリで動作確認済み）:
- `ESCI_DATA_DIR` の raw / cache から test split（jp, small_version=1）を読む。
  `cache/products_jp.parquet` が無い場合は書き込まずにエラー終了する。
- カタログは S4 と同じ規則（79,957 件、`name=title[:255]`、`search_word=""`、
  `product_code=ESCI-JP-<product_id>`）で復元する。
- EC-CUBE 標準検索（クエリ全体 LIKE、任意順 = product_id 降順、top_k）、
  NFKC＋小文字化の全体 LIKE、空白／スクリプト境界のトークン分割（AND→OR）、
  BM25（baselines.tokenize 相当）／軽量スコア（完全一致優先＋一致トークン数）
  を比較する。
- 採点は `scoring.score_query(..., candidate_ids=catalog_ids)`（全カタログ、0 件は 0 点、
  全クエリ分母）を使う。

まだ終わっていないこと（再開後に実施）:
- 全 3,123 クエリの実行と結果の確定・ログ保存
- S4 実測（0.0963 / 0 件率 72.4%）との検算出力の自動化
- 成果物 `Documents/ESCI_TRACK_B_OFFLINE_EVAL.md` の完成（比較表・推奨方式）
- `bench/tests/test_esci_offline_eval.py` の追加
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
    r"[0-9a-z]+|[\u3040-\u309f]+|[\u30a0-\u30ff\u30fc]+|[\u4e00-\u9fff]+"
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
        self.postings: dict[str, tuple[np.ndarray, np.ndarray]] = {}
        for term, docs in docs_by_term.items():
            doc_arr = np.asarray(docs, dtype=np.int32)
            tfs = np.asarray(tfs_by_term[term], dtype=np.float64)
            df = len(docs)
            idf = math.log(1.0 + (self.n_docs - df + 0.5) / (df + 0.5))
            weights = idf * (tfs * (k1 + 1.0)) / (
                tfs + k1 * (1.0 - b + b * doc_len[doc_arr] / self.avgdl)
            )
            self.postings[term] = (doc_arr, weights.astype(np.float32))

    def scores(self, query: str) -> np.ndarray:
        result = np.zeros(self.n_docs, dtype=np.float32)
        for term, query_tf in Counter(baselines.tokenize(query)).items():
            posting = self.postings.get(term)
            if posting is not None:
                docs, weights = posting
                result[docs] += weights * query_tf
        return result


class SearchEvaluator:
    def __init__(self, queries: Mapping[str, dataset.QueryRecord]) -> None:
        self.queries = queries
        self.all_ids, self.raw_names, self.codes = build_catalog(queries)
        self.n_docs = len(self.all_ids)
        self.index_of = {pid: i for i, pid in enumerate(self.all_ids)}
        self.catalog_ids = frozenset(self.all_ids)
        self.names_norm = [nfkc_lower(name) for name in self.raw_names]
        self.names_kana = [norm_kana(name) for name in self.raw_names]
        self.lookup_norm = make_substring_lookup(self.names_norm, *build_char_index(self.names_norm))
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
    ) -> list[str]:
        tokens = splitter(query, normalizer)
        cands = self._match_and(tokens, lookup)
        if len(cands) == 0 and fallback_or:
            cands = self._match_or(tokens, lookup)
        if ranker == "arbitrary":
            ordered = self._arbitrary(cands)
        elif ranker == "light":
            ordered = self._light(cands, tokens, normalizer(query), lookup, names)
        elif ranker == "bm25":
            ordered = self._bm25(cands, query)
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
                "ndcg@10": float(ndcg10.mean()),
                "zero_rate": float(zeros.mean()),
                "e_rate": float(erate.mean()),
                "unjudged_rate": float(unjudged.mean()),
            }
    return results


def parse_args(argv: Sequence[str] | None = None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="ESCI Track B オフライン検索評価（検索のみ・LLM なし）")
    parser.add_argument("--queries", type=int, default=None, help="dataset.select_queries で選ぶクエリ数（既定: 全件）")
    parser.add_argument("--limit-queries", type=int, default=None, help="選んだクエリの先頭 N 件だけ評価（軽い確認用）")
    parser.add_argument("--seed", type=int, default=DEFAULT_SEED)
    parser.add_argument("--top-k", type=int, nargs="+", default=[10, 20, 50])
    parser.add_argument("--variants", nargs="+", default=None, choices=VARIANT_NAMES)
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
    if args.json_out:
        args.json_out.write_text(
            json.dumps(results, ensure_ascii=False, indent=2, sort_keys=True) + "\n", encoding="utf-8"
        )
    print(f"\n[esci-offline] done in {time.time() - started:.1f}s", flush=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
