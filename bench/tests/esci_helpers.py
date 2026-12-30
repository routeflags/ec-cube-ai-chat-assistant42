"""ESCI テスト用の合成データセット（実データに依存しない）。"""

from __future__ import annotations

from pathlib import Path
from typing import Any


def synthetic_examples() -> list[dict[str, Any]]:
    """jp / small_version=1 の Task 1 形式。他 locale・他 split・他版も混ぜる。"""
    rows: list[dict[str, Any]] = [
        # query q1（テスト）: 4 候補 E/S/C/I
        _row("q1", "ワイヤレス イヤホン", "p1", "E", split="test", small_version=1),
        _row("q1", "ワイヤレス イヤホン", "p2", "S", split="test", small_version=1),
        _row("q1", "ワイヤレス イヤホン", "p3", "C", split="test", small_version=1),
        _row("q1", "ワイヤレス イヤホン", "p4", "I", split="test", small_version=1),
        # query q2（テスト）: 2 候補 E/I
        _row("q2", "ロードシューズ", "p5", "E", split="test", small_version=1),
        _row("q2", "ロードシューズ", "p6", "I", split="test", small_version=1),
        # query q3（train）: 3 候補
        _row("q3", "キャンプ テント", "p7", "E", split="train", small_version=1),
        _row("q3", "キャンプ テント", "p8", "S", split="train", small_version=1),
        _row("q3", "キャンプ テント", "p9", "I", split="train", small_version=1),
        # 除外対象: small_version=0 / locale=us / split=validation
        _row("q4", "large only", "p10", "E", split="test", small_version=0),
        _row("q4", "large only", "p11", "I", split="test", small_version=0),
        _row("qus", "english query", "pu1", "E", split="test", small_version=1, locale="us"),
    ]
    return rows


def _row(
    query_id: str,
    query: str,
    product_id: str,
    label: str,
    *,
    split: str,
    small_version: int,
    locale: str = "jp",
) -> dict[str, Any]:
    return {
        "query_id": query_id,
        "query": query,
        "product_id": product_id,
        "product_locale": locale,
        "esci_label": label,
        "small_version": small_version,
        "split": split,
    }


def synthetic_products() -> list[dict[str, Any]]:
    specs = {
        "p1": ("ワイヤレスイヤホン Bluetooth", "ノイズキャンセリング対応", "・最大30時間再生", "BrandA", "ブラック"),
        "p2": ("有線イヤホン カナル型", "高音質", "・コード 1.2m", "BrandB", "ホワイト"),
        "p3": ("イヤホン 収納ケース", "保護ケース", "・軽量", "BrandC", "ブルー"),
        "p4": ("キッチン タオル", "吸水", "・2枚組", "BrandD", "グレー"),
        "p5": ("ロードシューズ ランニング", "軽量ソール", "・25cm", "BrandE", "ネイビー"),
        "p6": ("サンダル", "夏向け", "・軽量", "BrandF", "ベージュ"),
        "p7": ("キャンプ テント 2人用", "防水", "・収納袋付き", "BrandG", "グリーン"),
        "p8": ("テント ペグセット", "固定用", "・10本組", "BrandH", "シルバー"),
        "p9": ("ランタン", "LED", "・電池式", "BrandI", "ブラック"),
        "p10": ("large only product", "", "", "BrandJ", ""),
        "p11": ("large only product 2", "", "", "BrandK", ""),
        "pu1": ("english product", "", "", "BrandL", ""),
    }
    return [
        {
            "product_id": pid,
            "product_locale": "us" if pid == "pu1" else "jp",
            "product_title": title,
            "product_description": description,
            "product_bullet_point": bullet,
            "product_brand": brand,
            "product_color": color,
        }
        for pid, (title, description, bullet, brand, color) in specs.items()
    ]


def write_synthetic_dataset(root: Path) -> Path:
    """`root/raw/` に examples / products の Parquet を書く（小さい）。"""
    import pyarrow as pa
    import pyarrow.parquet as pq

    raw = Path(root) / "raw"
    raw.mkdir(parents=True, exist_ok=True)
    examples = synthetic_examples()
    products = synthetic_products()
    pq.write_table(
        pa.Table.from_pylist(
            examples,
            schema=pa.schema(
                [
                    ("query_id", pa.string()),
                    ("query", pa.string()),
                    ("product_id", pa.string()),
                    ("product_locale", pa.string()),
                    ("esci_label", pa.string()),
                    ("small_version", pa.int64()),
                    ("split", pa.string()),
                ]
            ),
        ),
        raw / "shopping_queries_dataset_examples.parquet",
    )
    pq.write_table(
        pa.Table.from_pylist(
            products,
            schema=pa.schema(
                [
                    ("product_id", pa.string()),
                    ("product_locale", pa.string()),
                    ("product_title", pa.string()),
                    ("product_description", pa.string()),
                    ("product_bullet_point", pa.string()),
                    ("product_brand", pa.string()),
                    ("product_color", pa.string()),
                ]
            ),
        ),
        raw / "shopping_queries_dataset_products.parquet",
    )
    return raw


def real_data_available() -> bool:
    from esci import download

    raw = download.raw_dir(download.data_dir())
    for spec in download.FILES.values():
        ok, _ = download.verify_file(raw / spec.name, spec)
        if not ok:
            return False
    return True
