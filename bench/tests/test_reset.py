from __future__ import annotations

import pytest

from eccube import reset as bench_reset
from eccube import state


@pytest.fixture()
def baseline_hash() -> str:
    bench_reset.snapshot()
    _, digest = state.load_projection()
    yield digest
    bench_reset.restore()


def test_snapshot_destroy_restore_returns_same_projection(baseline_hash: str) -> None:
    # スナップショット後に DB を壊す（注文削除・在庫減・ドラフト追加）。
    state.execute_sql(
        """
        DELETE FROM dtb_order_item
         WHERE order_id IN (SELECT id FROM dtb_order WHERE order_no = 'BENCH-ORDER-0002');
        DELETE FROM dtb_shipping
         WHERE order_id IN (SELECT id FROM dtb_order WHERE order_no = 'BENCH-ORDER-0002');
        DELETE FROM dtb_order WHERE order_no = 'BENCH-ORDER-0002';
        UPDATE dtb_product_class SET stock = 0 WHERE product_code = 'BENCH-STOCK-ONE';
        INSERT INTO plg_ai_chat_assistant_order_draft
            (customer_id, token_hash, payment_id, pref_id, addr01, expires_at, status,
             create_date, update_date)
        VALUES
            ((SELECT id FROM dtb_customer WHERE email = 'bench-buyer@example.com'),
             'reset-test-token-hash', 3, 13, '千代田区千代田1-1',
             '2026-12-31 23:59:59', 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
        """
    )
    _, broken = state.load_projection()
    assert broken != baseline_hash

    bench_reset.restore()
    _, restored = state.load_projection()
    assert restored == baseline_hash
