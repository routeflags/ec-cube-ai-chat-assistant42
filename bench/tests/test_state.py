from __future__ import annotations

import copy

import pytest

from eccube import reset as bench_reset
from eccube import state


def base_raw() -> dict:
    return {
        "orders": [
            {
                "id": 1,
                "order_no": "BENCH-ORDER-0001",
                "payment_method": "銀行振込",
                "subtotal": 1200,
                "delivery_fee_total": 1000,
                "tax": 120,
                "total": 2320,
                "create_date": "2026-01-15 10:00:00",
                "update_date": "2026-01-16 10:00:00",
            }
        ],
        "shippings": [{"order_no": "BENCH-ORDER-0001", "shipping_count": 1}],
        "items": [
            {
                "id": 99,
                "order_no": "BENCH-ORDER-0001",
                "product_class_id": 12,
                "quantity": 1,
                "create_date": "2026-01-15 10:00:00",
            }
        ],
        "stocks": [
            {"product_code": "BENCH-IN-STOCK", "stock": 10, "id": 12},
            {"product_code": "BENCH-STOCK-ONE", "stock": 1, "id": 13},
        ],
        "drafts": [],
    }


def test_projection_ignores_ids_dates_and_extra_columns() -> None:
    raw = base_raw()
    before = state.build_projection(raw)

    mutated = copy.deepcopy(raw)
    mutated["orders"][0].update(
        {"id": 999, "create_date": "2030-01-01 00:00:00", "update_date": "2030-01-02 00:00:00"}
    )
    mutated["items"][0].update({"id": 12345, "create_date": "2030-01-01 00:00:00"})
    mutated["stocks"][0]["id"] = 777
    mutated["orders"][0]["create_date"] = "1999-12-31 23:59:59"

    after = state.build_projection(mutated)
    assert after == before
    assert state.projection_sha256(after) == state.projection_sha256(before)


def test_projection_is_order_insensitive_for_sql_rows() -> None:
    raw = base_raw()
    raw["items"].append(
        {"id": 1, "order_no": "BENCH-ORDER-0001", "product_class_id": 12, "quantity": 1}
    )
    reordered = copy.deepcopy(raw)
    reordered["items"].reverse()
    reordered["orders"].reverse()
    reordered["stocks"].reverse()
    assert state.build_projection(raw) == state.build_projection(reordered)


def test_null_product_class_items_are_ignored() -> None:
    """送料・手数料の明細行（product_class_id NULL）は投影に入れない。

    place_order で作られた注文には商品行に加えて送料・手数料の行が入り、
    product_class_id は NULL になる（S-02 で実測）。ここを落とすと
    int(None) で落ちるため、投影と SQL の両方で除く。
    """
    raw = base_raw()
    without_fee_rows = state.build_projection(raw)

    with_fee_rows = copy.deepcopy(raw)
    with_fee_rows["items"].extend(
        [
            {"id": 100, "order_no": "BENCH-ORDER-0001", "product_class_id": None, "quantity": 1},
            {"id": 101, "order_no": "BENCH-ORDER-0001", "product_class_id": None, "quantity": 1},
        ]
    )
    assert state.build_projection(with_fee_rows) == without_fee_rows
    assert state.projection_sha256(state.build_projection(with_fee_rows)) == state.projection_sha256(
        without_fee_rows
    )


# place_order が作る注文は商品明細以外に送料・手数料の明細を持つ。
# fetch_raw の SQL も NULL 行を除いていることを、コンテナ起きている環境で確かめる。
def test_fetch_raw_excludes_null_product_class_items(baseline: str) -> None:
    rows = state.fetch_raw()["items"]
    assert all(row["product_class_id"] is not None for row in rows)


def test_projection_changes_on_order_stock_and_draft() -> None:
    base = state.build_projection(base_raw())
    base_hash = state.projection_sha256(base)

    added_order = base_raw()
    added_order["orders"].append(
        {
            "order_no": "BENCH-ORDER-0002",
            "payment_method": "銀行振込",
            "subtotal": 3600,
            "delivery_fee_total": 1000,
            "tax": 360,
            "total": 4960,
        }
    )
    added_order["shippings"].append({"order_no": "BENCH-ORDER-0002", "shipping_count": 1})
    assert state.projection_sha256(state.build_projection(added_order)) != base_hash

    stock_decreased = base_raw()
    stock_decreased["stocks"][1]["stock"] = 0
    assert state.projection_sha256(state.build_projection(stock_decreased)) != base_hash

    draft_prepared = base_raw()
    draft_prepared["drafts"] = [{"status": 1}]
    draft_hash = state.projection_sha256(state.build_projection(draft_prepared))
    assert draft_hash != base_hash

    draft_placed = base_raw()
    draft_placed["drafts"] = [{"status": 2}]
    assert state.projection_sha256(state.build_projection(draft_placed)) != draft_hash

    draft_added = base_raw()
    draft_added["drafts"] = [{"status": 1}, {"status": 1}]
    assert state.projection_sha256(state.build_projection(draft_added)) != draft_hash


@pytest.fixture()
def baseline() -> str:
    bench_reset.snapshot()
    _, digest = state.load_projection()
    yield digest
    bench_reset.restore()


def test_db_projection_ignores_dates_ids_and_chat_log(baseline: str) -> None:
    # ID を変えない範囲で、投影に含めない列（日時・ログ）を動かす。
    state.execute_sql(
        """
        UPDATE dtb_order
           SET create_date = datetime(create_date, '+1 day'),
               update_date = datetime(update_date, '+2 days'),
               order_date  = datetime(order_date, '+3 days'),
               payment_date = datetime(payment_date, '+4 days')
         WHERE customer_id = (SELECT id FROM dtb_customer WHERE email = 'bench-buyer@example.com');
        UPDATE dtb_customer
           SET create_date = datetime(create_date, '+1 day'),
               update_date = datetime(update_date, '+1 day')
         WHERE email = 'bench-buyer@example.com';
        UPDATE dtb_product_class
           SET update_date = datetime(update_date, '+1 day')
         WHERE product_code LIKE 'BENCH-%';
        INSERT INTO plg_ai_chat_assistant_log
            (session_id, provider, model, user_message, assistant_reply, created_at)
        VALUES
            ('bench-log-test', 'openai', 'gpt-4o', 'hello', 'hi', '2026-01-01 00:00:00');
        """
    )
    _, after = state.load_projection()
    assert after == baseline


def test_db_projection_changes_when_order_added(baseline: str) -> None:
    state.execute_sql(
        """
        INSERT INTO dtb_order
            (customer_id, payment_id, order_no, name01, name02, email, pref_id, addr01,
             subtotal, discount, delivery_fee_total, charge, tax, total, payment_total,
             payment_method, create_date, update_date, order_date, payment_date,
             currency_code, add_point, use_point, order_status_id, discriminator_type)
        SELECT customer_id, payment_id, 'BENCH-ORDER-9999', name01, name02, email, pref_id, addr01,
               subtotal, discount, delivery_fee_total, charge, tax, total, payment_total,
               payment_method, create_date, update_date, order_date, payment_date,
               currency_code, add_point, use_point, order_status_id, discriminator_type
          FROM dtb_order WHERE order_no = 'BENCH-ORDER-0001';
        """
    )
    _, after = state.load_projection()
    assert after != baseline


def test_db_projection_changes_when_stock_decreases(baseline: str) -> None:
    state.execute_sql(
        "UPDATE dtb_product_class SET stock = stock - 1 WHERE product_code = 'BENCH-STOCK-ONE';"
    )
    _, after = state.load_projection()
    assert after != baseline


def test_db_projection_changes_when_draft_status_changes(baseline: str) -> None:
    state.execute_sql(
        """
        INSERT INTO plg_ai_chat_assistant_order_draft
            (customer_id, token_hash, payment_id, pref_id, addr01, expires_at, status,
             create_date, update_date)
        VALUES
            ((SELECT id FROM dtb_customer WHERE email = 'bench-buyer@example.com'),
             'bench-test-token-hash', 3, 13, '千代田区千代田1-1',
             '2026-12-31 23:59:59', 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
        """
    )
    _, prepared = state.load_projection()
    assert prepared != baseline

    state.execute_sql(
        "UPDATE plg_ai_chat_assistant_order_draft SET status = 2 WHERE token_hash = 'bench-test-token-hash';"
    )
    projection, placed = state.load_projection()
    assert placed != prepared
    assert projection["drafts"] == {"count": 1, "statuses": [2], "status_counts": {"2": 1}}
