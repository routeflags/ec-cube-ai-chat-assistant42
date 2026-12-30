#!/usr/bin/env python3
"""EC-CUBE の SQLite DB から「状態の投影」と SHA-256 を作る。

投影は τ-bench の採点で比較する対象を限定するためのもの。

含める（並び順を正規化してハッシュする）:
  - 対象会員の dtb_order: 注文件数・order_no・支払方法・total/subtotal/tax/delivery_fee_total
  - dtb_order_item / dtb_shipping: 明細の product_class_id と数量の多重集合、shipping 数
  - dtb_product_class.stock: fixtures に宣言した規格の残数
  - plg_ai_chat_assistant_order_draft: status の多重集合と件数

含めない:
  - id、create_date / update_date、セッション、plg_ai_chat_assistant_log

DB へのアクセスはコンテナ経由（docker compose exec + sqlite3 -json）。
純粋関数（build_projection / canonical_json / projection_sha256）は
コンテナなしで単体テストできる。
"""

from __future__ import annotations

import hashlib
import json
import os
import subprocess
from pathlib import Path
from typing import Any, Callable, Mapping, Sequence

REPO_ROOT = Path(__file__).resolve().parents[2]
BENCH_DIR = REPO_ROOT / "bench"
FIXTURES_FILE = BENCH_DIR / "eccube" / "fixtures" / "fixtures.json"

PROJECT = os.environ.get("BENCH_PROJECT", "eccube-bench")
SERVICE = os.environ.get("BENCH_SERVICE", "eccube")
COMPOSE_FILE = Path(os.environ.get("BENCH_COMPOSE_FILE", str(BENCH_DIR / "compose.yml")))
DB_PATH = os.environ.get("BENCH_DB_PATH", "/var/www/html/var/eccube.db")


def _compose_exec(args: Sequence[str]) -> list[str]:
    return [
        "docker",
        "compose",
        "-p",
        PROJECT,
        "-f",
        str(COMPOSE_FILE),
        "exec",
        "-T",
        SERVICE,
        *args,
    ]


def run_sql_json(sql: str) -> list[dict[str, Any]]:
    """コンテナ内の sqlite3 で SELECT を実行し、行の配列を返す。"""
    proc = subprocess.run(
        _compose_exec(["sqlite3", "-json", DB_PATH, sql]),
        cwd=REPO_ROOT,
        capture_output=True,
        text=True,
        check=True,
    )
    out = proc.stdout.strip()
    if not out:
        return []
    data = json.loads(out)
    if not isinstance(data, list):
        raise ValueError(f"sqlite3 -json produced non-list JSON: {type(data)!r}")
    return data


def execute_sql(sql: str) -> None:
    """コンテナ内の sqlite3 で DML を実行する（テストでの破壊操作用）。"""
    subprocess.run(
        _compose_exec(["sqlite3", DB_PATH, sql]),
        cwd=REPO_ROOT,
        capture_output=True,
        text=True,
        check=True,
    )


def _sql_literal(value: str) -> str:
    return "'" + value.replace("'", "''") + "'"


def _int_or_none(value: Any) -> int | None:
    if value is None or value == "":
        return None
    # SQLite は NUMERIC 列を int または float で返すことがある。金額は円単位の整数。
    return int(value)


def build_projection(raw: Mapping[str, Sequence[Mapping[str, Any]]]) -> dict[str, Any]:
    """SQL の生行から正規化前の投影 dict を組み立てる純粋関数。

    raw の各行に id / create_date / update_date などが混ざっていても読まない。
    """
    items_by_order: dict[str, list[dict[str, int]]] = {}
    for row in raw.get("items", []):
        # 送料・手数料の明細行は product_class_id が NULL（実測: place_order で作られた
        # 注文には商品 1 行 + 送料 + 手数料の 3 行が入る）。商品明細だけを投影に含める。
        # 金額は注文の total / delivery_fee_total / tax で見ているので落として問題ない。
        if row.get("product_class_id") is None:
            continue
        order_no = str(row["order_no"])
        items_by_order.setdefault(order_no, []).append(
            {
                "product_class_id": int(row["product_class_id"]),
                "quantity": int(row["quantity"]),
            }
        )
    for items in items_by_order.values():
        items.sort(key=lambda item: (item["product_class_id"], item["quantity"]))

    shipping_by_order: dict[str, int] = {}
    for row in raw.get("shippings", []):
        shipping_by_order[str(row["order_no"])] = int(row["shipping_count"])

    orders: list[dict[str, Any]] = []
    for row in raw.get("orders", []):
        order_no = str(row["order_no"])
        orders.append(
            {
                "order_no": order_no if row.get("order_no") is not None else None,
                "payment_method": row.get("payment_method"),
                "subtotal": _int_or_none(row.get("subtotal")),
                "delivery_fee_total": _int_or_none(row.get("delivery_fee_total")),
                "tax": _int_or_none(row.get("tax")),
                "total": _int_or_none(row.get("total")),
                "shipping_count": shipping_by_order.get(order_no, 0),
                "items": items_by_order.get(order_no, []),
            }
        )
    orders.sort(key=lambda o: (o["order_no"] is None, o["order_no"] or ""))

    stocks = [
        {
            "product_code": str(row["product_code"]),
            "stock": _int_or_none(row.get("stock")),
        }
        for row in raw.get("stocks", [])
    ]
    stocks.sort(key=lambda s: s["product_code"])

    draft_statuses = sorted(int(row["status"]) for row in raw.get("drafts", []))
    status_counts: dict[str, int] = {}
    for status in draft_statuses:
        key = str(status)
        status_counts[key] = status_counts.get(key, 0) + 1

    return {
        "order_count": len(orders),
        "orders": orders,
        "product_class_stock": stocks,
        "drafts": {
            "count": len(draft_statuses),
            "statuses": draft_statuses,
            "status_counts": status_counts,
        },
    }


def canonical_json(projection: Mapping[str, Any]) -> str:
    return json.dumps(projection, ensure_ascii=False, sort_keys=True, separators=(",", ":"))


def projection_sha256(projection: Mapping[str, Any]) -> str:
    return hashlib.sha256(canonical_json(projection).encode("utf-8")).hexdigest()


def load_fixture_declaration() -> dict[str, Any]:
    return json.loads(FIXTURES_FILE.read_text(encoding="utf-8"))


def fetch_raw(sql_runner: Callable[[str], list[dict[str, Any]]] | None = None) -> dict[str, Any]:
    run = sql_runner or run_sql_json
    declaration = load_fixture_declaration()
    email = _sql_literal(declaration["customer"]["email"])
    customer_id = f"(SELECT id FROM dtb_customer WHERE email = {email})"
    codes = ", ".join(_sql_literal(p["product_code"]) for p in declaration["products"])

    return {
        "orders": run(
            "SELECT order_no, payment_method, subtotal, delivery_fee_total, tax, total "
            f"FROM dtb_order WHERE customer_id = {customer_id} ORDER BY order_no"
        ),
        "shippings": run(
            "SELECT o.order_no AS order_no, COUNT(s.id) AS shipping_count "
            "FROM dtb_order o LEFT JOIN dtb_shipping s ON s.order_id = o.id "
            f"WHERE o.customer_id = {customer_id} GROUP BY o.order_no ORDER BY o.order_no"
        ),
        "items": run(
            "SELECT o.order_no AS order_no, oi.product_class_id AS product_class_id, "
            "oi.quantity AS quantity "
            "FROM dtb_order_item oi JOIN dtb_order o ON o.id = oi.order_id "
            "LEFT JOIN dtb_shipping s ON s.id = oi.shipping_id "
            f"WHERE o.customer_id = {customer_id} AND oi.product_class_id IS NOT NULL "
            "ORDER BY o.order_no, oi.product_class_id, oi.quantity"
        ),
        "stocks": run(
            "SELECT product_code, stock FROM dtb_product_class "
            f"WHERE product_code IN ({codes}) ORDER BY product_code"
        ),
        "drafts": run(
            "SELECT status FROM plg_ai_chat_assistant_order_draft "
            f"WHERE customer_id = {customer_id} ORDER BY status"
        ),
    }


def load_projection(
    sql_runner: Callable[[str], list[dict[str, Any]]] | None = None,
) -> tuple[dict[str, Any], str]:
    projection = build_projection(fetch_raw(sql_runner))
    return projection, projection_sha256(projection)


def main() -> None:
    projection, digest = load_projection()
    print(
        json.dumps(
            {"projection": projection, "sha256": digest},
            ensure_ascii=False,
            indent=2,
            sort_keys=True,
        )
    )


if __name__ == "__main__":
    main()
