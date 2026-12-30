"""ESCI Task 1 のデータ読み込み・スプリット固定・抽出・ID 変換。

固定条件（初回）: `product_locale=jp`, `small_version=1`, `split=test|train`。
結合キーは `(product_locale, product_id)`（上流と同じ）。

- examples は Parquet の該当行だけを読む（列も必要だけ）
- products は 1.1GB あるので、locale で絞ったものを `cache/products_jp.parquet` に
 キャッシュする（元ファイルの sha256 が変われば作り直す）
- 抽出はソート済み `query_id` のみに依存し、`seed` で決定的に選ぶ
- 候補の提示順は `query_id` と `seed` から決定的にシャッフルする（ラベル非依存）
"""

from __future__ import annotations

import hashlib
import json
import random
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Iterable, Mapping, Sequence

from . import download as esci_download

LOCALE = "jp"
SMALL_VERSION = 1
SPLITS = ("train", "test")
LABELS = ("E", "S", "C", "I")
DEFAULT_SEED = 300
CODE_PREFIX = "ESCI-{}-"
MAX_PRODUCT_CODE_LENGTH = 255

EXAMPLES_COLUMNS = [
    "query_id",
    "query",
    "product_id",
    "product_locale",
    "esci_label",
    "small_version",
    "split",
]
PRODUCT_COLUMNS = [
    "product_id",
    "product_locale",
    "product_title",
    "product_description",
    "product_bullet_point",
    "product_brand",
    "product_color",
]

# jp / small_version=1 の公式件数（上流 README の表）。
# test: 3,123 queries / 88,789 judgements, train: 7,284 / 209,094。
EXPECTED_COUNTS = {
    "test": {"queries": 3123, "judgements": 88789},
    "train": {"queries": 7284, "judgements": 209094},
}


class DatasetError(RuntimeError):
    """データの形式・結合の失敗。"""


@dataclass(frozen=True)
class Candidate:
    """1 候補商品。テキストは products 由来（無ければ空）。"""

    product_id: str
    esci_label: str
    title: str = ""
    description: str = ""
    bullet_point: str = ""
    brand: str = ""
    color: str = ""
    has_product_row: bool = True

    def full_text(self) -> str:
        parts = [self.title, self.description, self.bullet_point, self.brand, self.color]
        return "\n".join(part for part in parts if part)


@dataclass
class QueryRecord:
    query_id: str
    query: str
    candidates: dict[str, Candidate] = field(default_factory=dict)

    def candidate_ids(self) -> list[str]:
        return sorted(self.candidates)

    def qrels(self) -> dict[str, str]:
        return {pid: cand.esci_label for pid, cand in self.candidates.items()}


@dataclass
class DatasetStats:
    split: str = ""
    locale: str = LOCALE
    small_version: int = SMALL_VERSION
    examples_rows: int = 0
    filtered_rows: int = 0
    queries: int = 0
    judgements: int = 0
    unique_products: int = 0
    duplicate_pairs: int = 0
    invalid_labels: int = 0
    missing_products: int = 0
    missing_titles: int = 0
    label_counts: dict[str, int] = field(default_factory=dict)

    def to_dict(self) -> dict[str, Any]:
        return {
            "split": self.split,
            "locale": self.locale,
            "small_version": self.small_version,
            "examples_rows": self.examples_rows,
            "filtered_rows": self.filtered_rows,
            "queries": self.queries,
            "judgements": self.judgements,
            "unique_products": self.unique_products,
            "duplicate_pairs": self.duplicate_pairs,
            "invalid_labels": self.invalid_labels,
            "missing_products": self.missing_products,
            "missing_titles": self.missing_titles,
            "label_counts": dict(sorted(self.label_counts.items())),
        }


# ---------------------------------------------------------------------------
#  ID 変換（ESCI product_id ↔ EC-CUBE product_code）
# ---------------------------------------------------------------------------


def code_prefix(locale: str = LOCALE) -> str:
    return CODE_PREFIX.format(locale.upper())


def product_code(product_id: str, locale: str = LOCALE) -> str:
    """ESCI の product_id を EC-CUBE の管理用商品コードにする。"""
    if not isinstance(product_id, str) or not product_id:
        raise ValueError(f"product_id must be a non-empty string: {product_id!r}")
    if any(ch.isspace() for ch in product_id):
        raise ValueError(f"product_id must not contain whitespace: {product_id!r}")
    code = code_prefix(locale) + product_id
    if len(code) > MAX_PRODUCT_CODE_LENGTH:
        raise ValueError(
            f"product code too long ({len(code)} > {MAX_PRODUCT_CODE_LENGTH}): {product_id!r}"
        )
    return code


def product_id_from_code(code: str, locale: str = LOCALE) -> str:
    """`ESCI-JP-<product_id>` から product_id を取り出す。"""
    prefix = code_prefix(locale)
    if not isinstance(code, str) or not code.startswith(prefix):
        raise ValueError(f"not an ESCI product code for locale={locale}: {code!r}")
    product_id = code[len(prefix):]
    if not product_id:
        raise ValueError(f"empty product_id in code: {code!r}")
    return product_id


# ---------------------------------------------------------------------------
#  読み込み
# ---------------------------------------------------------------------------


def _read_examples_arrow(path: Path, *, locale: str, small_version: int, split: str):
    import pyarrow.compute as pc
    import pyarrow.parquet as pq

    table = pq.read_table(path, columns=EXAMPLES_COLUMNS)
    mask = pc.and_(
        pc.and_(
            pc.equal(table["product_locale"], locale),
            pc.equal(table["small_version"], small_version),
        ),
        pc.equal(table["split"], split),
    )
    return table.filter(mask)


def _read_products_arrow(path: Path, *, locale: str):
    import pyarrow.compute as pc
    import pyarrow.parquet as pq

    table = pq.read_table(path, columns=PRODUCT_COLUMNS)
    mask = pc.equal(table["product_locale"], locale)
    return table.filter(mask)


def ensure_products_cache(root: Path | None = None, *, locale: str = LOCALE) -> Path:
    """locale で絞った products をキャッシュ Parquet として用意し、そのパスを返す。"""
    import pyarrow.parquet as pq

    root = root or esci_download.data_dir()
    cache = esci_download.cache_dir(root) / f"products_{locale}.parquet"
    stamp = cache.with_suffix(".sha256")
    expected_source = esci_download.FILES["products"].sha256
    if cache.is_file() and stamp.is_file() and stamp.read_text(encoding="utf-8").strip() == expected_source:
        return cache

    source = esci_download.raw_dir(root) / esci_download.FILES["products"].name
    if not source.is_file():
        raise DatasetError(f"missing products parquet: {source} (run `make bench-esci-data`)")
    table = _read_products_arrow(source, locale=locale)
    cache.parent.mkdir(parents=True, exist_ok=True)
    pq.write_table(table, cache)
    stamp.write_text(expected_source + "\n", encoding="utf-8")
    return cache


def load_products(root: Path | None = None, *, locale: str = LOCALE) -> dict[str, dict[str, str]]:
    """product_id -> 商品属性辞書。"""
    import pyarrow.parquet as pq

    cache = ensure_products_cache(root, locale=locale)
    table = pq.read_table(cache)
    products: dict[str, dict[str, str]] = {}
    columns = {name: table[name].to_pylist() for name in PRODUCT_COLUMNS}
    for index, product_id in enumerate(columns["product_id"]):
        if product_id in products:
            continue
        products[product_id] = {
            "title": columns["product_title"][index] or "",
            "description": columns["product_description"][index] or "",
            "bullet_point": columns["product_bullet_point"][index] or "",
            "brand": columns["product_brand"][index] or "",
            "color": columns["product_color"][index] or "",
        }
    return products


def build_dataset(
    split: str = "test",
    *,
    root: Path | None = None,
    locale: str = LOCALE,
    small_version: int = SMALL_VERSION,
    products: Mapping[str, Mapping[str, str]] | None = None,
) -> tuple[dict[str, QueryRecord], DatasetStats]:
    """指定スプリットの queries と検証統計を返す。"""
    if split not in SPLITS:
        raise DatasetError(f"unknown split: {split!r}")
    root = root or esci_download.data_dir()
    examples_path = esci_download.raw_dir(root) / esci_download.FILES["examples"].name
    if not examples_path.is_file():
        raise DatasetError(f"missing examples parquet: {examples_path} (run `make bench-esci-data`)")

    import pyarrow.parquet as pq

    table = _read_examples_arrow(examples_path, locale=locale, small_version=small_version, split=split)
    columns = {name: table[name].to_pylist() for name in EXAMPLES_COLUMNS}
    if products is None:
        products = load_products(root, locale=locale)

    stats = DatasetStats(split=split, locale=locale, small_version=small_version)
    stats.filtered_rows = table.num_rows
    stats.examples_rows = pq.read_metadata(examples_path).num_rows

    queries: dict[str, QueryRecord] = {}
    seen_pairs: set[tuple[str, str]] = set()
    product_ids: set[str] = set()
    for index in range(table.num_rows):
        query_id = str(columns["query_id"][index])
        query = str(columns["query"][index] or "")
        product_id = str(columns["product_id"][index])
        label = str(columns["esci_label"][index])
        if label not in LABELS:
            stats.invalid_labels += 1
            raise DatasetError(f"invalid esci_label {label!r} for query_id={query_id} product_id={product_id}")
        pair = (query_id, product_id)
        if pair in seen_pairs:
            stats.duplicate_pairs += 1
            continue
        seen_pairs.add(pair)

        record = queries.get(query_id)
        if record is None:
            record = QueryRecord(query_id=query_id, query=query)
            queries[query_id] = record
        product = products.get(product_id)
        has_row = product is not None
        if not has_row:
            stats.missing_products += 1
            product = {}
        title = str(product.get("title", "") or "")
        if not title:
            stats.missing_titles += 1
        record.candidates[product_id] = Candidate(
            product_id=product_id,
            esci_label=label,
            title=title,
            description=str(product.get("description", "") or ""),
            bullet_point=str(product.get("bullet_point", "") or ""),
            brand=str(product.get("brand", "") or ""),
            color=str(product.get("color", "") or ""),
            has_product_row=has_row,
        )
        product_ids.add(product_id)

    stats.queries = len(queries)
    stats.judgements = sum(len(record.candidates) for record in queries.values())
    stats.unique_products = len(product_ids)
    for record in queries.values():
        for candidate in record.candidates.values():
            stats.label_counts[candidate.esci_label] = stats.label_counts.get(candidate.esci_label, 0) + 1

    # キーと候補をソートして決定的にする（後段の選択と順位付けの前提）。
    ordered: dict[str, QueryRecord] = {}
    for query_id in sorted(queries):
        record = queries[query_id]
        ordered[query_id] = QueryRecord(
            query_id=record.query_id,
            query=record.query,
            candidates={pid: record.candidates[pid] for pid in sorted(record.candidates)},
        )
    return ordered, stats


# ---------------------------------------------------------------------------
#  抽出（S3 の固定抽出）と候補順
# ---------------------------------------------------------------------------


def select_queries(query_ids: Iterable[str], count: int, *, seed: int = DEFAULT_SEED) -> list[str]:
    """ソート済み query_id を母集団に、seed で決定的に count 件を選ぶ。

    `random.Random(seed).shuffle(sorted_ids)` の先頭 count 件を、最後に
    query_id 昇順で返す。入力の並び順には依存しない。
    """
    ordered = sorted(str(qid) for qid in query_ids)
    if count < 0:
        raise ValueError("count must be >= 0")
    if count >= len(ordered):
        return ordered
    rng = random.Random(seed)
    shuffled = ordered[:]
    rng.shuffle(shuffled)
    return sorted(shuffled[:count])


def assign_candidate_order(
    query_id: str,
    product_ids: Iterable[str],
    *,
    seed: int = 0,
) -> list[str]:
    """候補の提示順をラベルと無関係に決定的にシャッフルする。"""
    ids = sorted(str(pid) for pid in product_ids)
    rng = random.Random(f"esci-candidate-order:{seed}:{query_id}")
    rng.shuffle(ids)
    return ids


def build_manifest(
    split: str,
    *,
    query_ids: Sequence[str],
    seed: int,
    queries: Mapping[str, QueryRecord],
    stats: DatasetStats,
    candidate_sets: Mapping[str, Sequence[str]] | None = None,
    schemes: Mapping[str, Any] | None = None,
    download_manifest: Mapping[str, Any] | None = None,
) -> dict[str, Any]:
    """再現用の manifest（データ版・ハッシュ・クエリ ID・候補集合・重み）。"""
    sets: dict[str, list[str]] = {}
    for query_id in query_ids:
        if candidate_sets is not None and query_id in candidate_sets:
            sets[query_id] = list(candidate_sets[query_id])
        else:
            record = queries[query_id]
            sets[query_id] = assign_candidate_order(query_id, record.candidate_ids(), seed=seed)
    return {
        "schema_version": 1,
        "upstream_commit": esci_download.PINNED_COMMIT,
        "upstream_license": "Apache-2.0",
        "download": dict(download_manifest) if download_manifest else None,
        "dataset": {
            "locale": stats.locale,
            "small_version": stats.small_version,
            "split": split,
            "stats": stats.to_dict(),
        },
        "seed": seed,
        "query_ids": list(query_ids),
        "candidate_sets": sets,
        "schemes": {
            name: {"gains": dict(scheme.gains), "source": scheme.source}
            for name, scheme in (schemes or {}).items()
        },
    }


def callable_for_candidate(candidate: Candidate, *, condition: str) -> str:
    """プロンプトに渡す候補テキスト（ラベルは含めない）。"""
    if condition == "title-only":
        return candidate.title
    if condition in ("title+full", "title+description"):
        parts = [candidate.title]
        if candidate.description:
            parts.append(candidate.description[:400])
        if candidate.bullet_point:
            parts.append(candidate.bullet_point[:200])
        if candidate.brand:
            parts.append(f"ブランド: {candidate.brand}")
        if candidate.color:
            parts.append(f"色: {candidate.color}")
        return " / ".join(part for part in parts if part)
    raise ValueError(f"unknown condition: {condition!r}")


def manifest_sha256(manifest: Mapping[str, Any]) -> str:
    payload = json.dumps(manifest, ensure_ascii=False, sort_keys=True, separators=(",", ":"))
    return hashlib.sha256(payload.encode("utf-8")).hexdigest()
