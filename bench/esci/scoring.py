"""ESCI Task 1 の採点器。

上流の重み不一致（Issue #42 §「nDCG」）に対応するため、**別々の方式**を実装する。

| 名前 | gain (E/S/C/I) | 根拠 |
| --- | --- | --- |
| `esci_repo_ndcg` | E=1, S=0.01, C=0.1, I=0 | 固定 commit の prepare_trec_eval_files.py は
  qrels の rel を E=4,S=2,C=3,I=1 で書く。launch-predictions-task1.sh は
  `-m 'ndcg.1=0,2=0.01,3=0.1,4=1'` を付けるので、実効 gain は E=1, C=0.1, S=0.01, I=0 |
| `esci_challenge_ndcg` | E=1, S=0.1, C=0.01, I=0 | KDD Cup 2022 ESCI Challenge 方式 |

計算式は trec_eval に合わせる（線形 gain、DCG = Σ gain / log2(rank+1)、rank は 1 始まり、
IDCG は qrels の gain 降順、関連ゼロなら 0）。

固定ルール（エッジケース）:
- 重複 ID: 最初の出現だけ採用、残りは `duplicate_id_count`
- 候補に無い ID（架空 ID）: 順位の**枠は消費**（gain 0）、`fabricated_id_count`
- 未注釈（qrels に無い）: gain 0、`unjudged_count`（I と見なさない）
- 同点: 与えられた順位をそのまま使う（並べ替えない）
- 失敗（タイムアウト・API 障害・パース失敗）: スコア 0 として**全クエリ分母に含める**。
  `failure_reason` を残し、完了分だけの平均は `*_completed` として別途返す
- Precision@10 / Recall@10 の関連定義は既定で Exact のみ（`relevant_labels={"E"}`）
- judged-only nDCG（`judged_only.<scheme>`）: qrels にある商品だけを順位に残して
  （qrels に無い未判定・架空 ID を順位から除いて）同じ方式で再採点する。既存の
  `esci_repo_ndcg` / `esci_challenge_ndcg`（全カタログ採点）は変えない
"""

from __future__ import annotations

import math
from dataclasses import dataclass
from typing import Any, Iterable, Mapping, Sequence


@dataclass(frozen=True)
class GainScheme:
    """nDCG の gain 定義。"""

    name: str
    gains: Mapping[str, float]
    source: str

    def gain(self, label: str | None) -> float:
        if label is None:
            return 0.0
        return float(self.gains.get(label, 0.0))


ESCI_REPO_NDCG = GainScheme(
    name="esci_repo_ndcg",
    gains={"E": 1.0, "C": 0.1, "S": 0.01, "I": 0.0},
    source=(
        "amazon-science/esci-data@7916cdf prepare_trec_eval_files.py "
        "(qrels rel E=4,S=2,C=3,I=1) + launch-predictions-task1.sh "
        "trec_eval -m 'ndcg.1=0,2=0.01,3=0.1,4=1' => effective E=1,C=0.1,S=0.01,I=0"
    ),
)
ESCI_CHALLENGE_NDCG = GainScheme(
    name="esci_challenge_ndcg",
    gains={"E": 1.0, "S": 0.1, "C": 0.01, "I": 0.0},
    source="KDD Cup 2022 ESCI Challenge (E=1, S=0.1, C=0.01, I=0)",
)

SCHEMES: dict[str, GainScheme] = {
    ESCI_REPO_NDCG.name: ESCI_REPO_NDCG,
    ESCI_CHALLENGE_NDCG.name: ESCI_CHALLENGE_NDCG,
}

DEFAULT_K = 10
DEFAULT_RELEVANT_LABELS: tuple[str, ...] = ("E",)

# trec_eval の参照値と比べるための整数スケール gain。
# pytrec_eval は rel が整数のみなので、比が変わらないよう 10000 倍する。
# 例: esci_repo => E=10000, C=1000, S=100, I=0
TREC_EVAL_SCALE = 10000.0


def _dedupe(ranked: Iterable[str]) -> tuple[list[str], int]:
    """重複を最初の出現で除く。戻り値は (重複なしリスト, 重複件数)。"""
    seen: set[str] = set()
    out: list[str] = []
    duplicates = 0
    for item in ranked:
        key = str(item)
        if key in seen:
            duplicates += 1
            continue
        seen.add(key)
        out.append(key)
    return out, duplicates


def dcg(gains: Sequence[float], k: int | None = None) -> float:
    """Σ gain_i / log2(i+1)（i は 1 始まり）。"""
    total = 0.0
    limit = len(gains) if k is None else min(k, len(gains))
    for position in range(1, limit + 1):
        gain = gains[position - 1]
        if gain:
            total += gain / math.log2(position + 1)
    return total


def ndcg(
    ranked_product_ids: Sequence[str],
    qrels: Mapping[str, str],
    scheme: GainScheme,
    *,
    k: int | None = None,
) -> float:
    """trec_eval 互換の nDCG（全順位 or 上位 k）。"""
    ranked, _ = _dedupe(ranked_product_ids)
    gains = [scheme.gain(qrels.get(product_id)) for product_id in ranked]
    ideal = sorted((scheme.gain(label) for label in qrels.values()), reverse=True)
    ideal_dcg = dcg(ideal, k)
    if ideal_dcg <= 0.0:
        return 0.0
    return dcg(gains, k) / ideal_dcg


def judged_only_ranking(
    ranked_product_ids: Sequence[str],
    qrels: Mapping[str, str],
) -> list[str]:
    """qrels にある商品だけを順位から残す（未判定・架空 ID の枠を詰める）。

    既存の `ndcg` は qrels に無い ID も順位の枠を消費する（trec_eval 互換）。
    judged-only は「qrels にある商品だけの候補集合で採点したら」を見るため、
    qrels に無い ID を順位から取り除いてから採点する。
    """
    ranked, _ = _dedupe(ranked_product_ids)
    return [pid for pid in ranked if pid in qrels]


def score_query(
    ranked_product_ids: Sequence[str] | None,
    qrels: Mapping[str, str],
    *,
    candidate_ids: Iterable[str] | None = None,
    schemes: Mapping[str, GainScheme] = SCHEMES,
    k: int = DEFAULT_K,
    relevant_labels: Sequence[str] = DEFAULT_RELEVANT_LABELS,
    failure_reason: str | None = None,
) -> dict[str, Any]:
    """1 クエリを採点し、フラットな指標辞書を返す。

    `failure_reason` が非 None のときは失敗として扱い、スコアはすべて 0。
    失敗でも `metrics` のキーは揃える（集計側で欠落しないように）。
    """
    if candidate_ids is None:
        candidates = set(qrels)
        explicit_candidates = False
    elif isinstance(candidate_ids, (set, frozenset)):
        candidates = set(candidate_ids)
        explicit_candidates = True
    else:
        candidates = set(str(cid) for cid in candidate_ids)
        explicit_candidates = True
    relevant = set(relevant_labels)
    total_relevant = sum(1 for label in qrels.values() if label in relevant)

    if failure_reason is not None or ranked_product_ids is None:
        ranked: list[str] = []
        duplicates = 0
        failed = True
    else:
        ranked, duplicates = _dedupe(ranked_product_ids)
        failed = False

    n_ranked = len(ranked)
    unknown = [pid for pid in ranked if pid not in qrels]
    # 候補集合が空（かつ明示指定）なら、qrels にも候補にも無い ID は架空 ID。
    # candidate_ids 未指定で qrels も空のときは候補集合が不明なので未判定に残す。
    if explicit_candidates or candidates:
        fabricated = [pid for pid in unknown if pid not in candidates]
    else:
        fabricated = []
    fabricated_set = set(fabricated)
    unjudged = [pid for pid in unknown if pid not in fabricated_set]

    judged_ranked = judged_only_ranking(ranked, qrels) if not failed else []

    if n_ranked:
        fabricated_rate = len(fabricated) / n_ranked
        unjudged_rate = len(unjudged) / n_ranked
        duplicate_rate = duplicates / (n_ranked + duplicates)
    else:
        fabricated_rate = 0.0
        unjudged_rate = 0.0
        duplicate_rate = 0.0

    top = ranked[:k]
    relevant_in_top = sum(1 for pid in top if qrels.get(pid) in relevant)
    relevance_hits = sum(1 for pid in ranked if qrels.get(pid) in relevant)
    precision_at_k = relevant_in_top / k if k > 0 else 0.0
    recall_at_k = (relevant_in_top / total_relevant) if total_relevant > 0 else 0.0
    recall_all = (relevance_hits / total_relevant) if total_relevant > 0 else 0.0
    exact_at_1 = 1.0 if (ranked and qrels.get(ranked[0]) == "E") else 0.0

    if candidates:
        complete = set(ranked) == candidates and duplicates == 0 and not failed
    else:
        complete = False

    metrics: dict[str, float] = {
        "precision@10": precision_at_k,
        "recall@10": recall_at_k,
        "recall_all": recall_all,
        "exact@1": exact_at_1,
        "complete_ranking": 1.0 if complete else 0.0,
        "unjudged_rate": unjudged_rate,
        "fabricated_id_rate": fabricated_rate,
        "duplicate_id_rate": duplicate_rate,
    }
    for name, scheme in schemes.items():
        if failed:
            metrics[f"{name}"] = 0.0
            metrics[f"{name}@10"] = 0.0
            metrics[f"judged_only.{name}"] = 0.0
        else:
            metrics[f"{name}"] = ndcg(ranked, qrels, scheme)
            metrics[f"{name}@10"] = ndcg(ranked, qrels, scheme, k=k)
            metrics[f"judged_only.{name}"] = ndcg(judged_ranked, qrels, scheme)

    zero_relevant = not any(
        scheme.gain(label) > 0 for scheme in schemes.values() for label in qrels.values()
    )
    return {
        "n_ranked": n_ranked,
        "n_candidates": len(candidates),
        "duplicate_id_count": duplicates,
        "fabricated_id_count": len(fabricated),
        "unjudged_count": len(unjudged),
        "unjudged_rate": unjudged_rate,
        "fabricated_id_rate": fabricated_rate,
        "duplicate_id_rate": duplicate_rate,
        "zero_relevant": zero_relevant,
        "complete_ranking": complete,
        "failed": failed,
        "failure_reason": failure_reason,
        "metrics": metrics,
    }


AGGREGATE_METRICS = (
    "precision@10",
    "recall@10",
    "recall_all",
    "exact@1",
    "complete_ranking",
    "unjudged_rate",
    "fabricated_id_rate",
    "duplicate_id_rate",
)


def _metric_keys(schemes: Mapping[str, GainScheme] = SCHEMES) -> list[str]:
    keys: list[str] = []
    for name in schemes:
        keys.append(name)
        keys.append(f"{name}@10")
    for name in schemes:
        keys.append(f"judged_only.{name}")
    keys.extend(AGGREGATE_METRICS)
    return keys


def summarize(records: Sequence[Mapping[str, Any]], *, schemes: Mapping[str, GainScheme] = SCHEMES) -> dict[str, Any]:
    """records の `metrics` を平均する。失敗は 0 として全クエリ分母に含める。"""
    keys = _metric_keys(schemes)
    total = len(records)

    def failure_label(record: Mapping[str, Any]) -> str | None:
        reason = record.get("failure_reason")
        if reason:
            return str(reason)
        # score_query(None, ...) のように ranked が無いが failure_reason も
        # 付いていないレコードは失敗扱い（completed に含めない）。
        if record.get("failed"):
            return "failed_without_reason"
        if "ranked_product_ids" in record and record.get("ranked_product_ids") is None:
            return "failed_without_reason"
        return None

    completed = [r for r in records if failure_label(r) is None]
    failures: dict[str, int] = {}
    for record in records:
        reason = failure_label(record)
        if reason:
            failures[reason] = failures.get(reason, 0) + 1

    def means(subset: Sequence[Mapping[str, Any]]) -> dict[str, float | None]:
        if not subset:
            return {key: None for key in keys}
        result: dict[str, float | None] = {}
        for key in keys:
            values = []
            for record in subset:
                metrics = record.get("metrics") or {}
                value = metrics.get(key)
                if value is None:
                    continue
                values.append(float(value))
            result[key] = (sum(values) / len(values)) if values else None
        return result

    return {
        "n_records": total,
        "n_completed": len(completed),
        "n_failed": total - len(completed),
        "failures": dict(sorted(failures.items())),
        "all": means(records),
        "completed": means(completed),
    }


def trec_eval_gain_qrels(qrels: Mapping[str, str], scheme: GainScheme) -> dict[str, int]:
    """pytrec_eval（整数 rel）で参照値を出すための整数スケール qrels。"""
    return {doc: int(round(scheme.gain(label) * TREC_EVAL_SCALE)) for doc, label in qrels.items()}


def trec_eval_scaled_run(ranked_product_ids: Sequence[str]) -> dict[str, float]:
    """pytrec_eval に渡す run（同点にせず順位を保つため大きな差をつける）。"""
    ranked, _ = _dedupe(ranked_product_ids)
    count = len(ranked)
    return {doc: float(count - index) for index, doc in enumerate(ranked)}
