from __future__ import annotations

import json
import os
from pathlib import Path
from typing import Any

import pytest

from eccube import reset as bench_reset
from eccube import state
from eccube.mcp_client import McpClient

REPO_ROOT = Path(__file__).resolve().parents[2]
TOOL_CATALOG_FILE = REPO_ROOT / "openai-plugin" / "tool-catalog.json"
FIXTURES_FILE = REPO_ROOT / "bench" / "eccube" / "fixtures" / "fixtures.json"

# 実際に注文を作るテストは明示フラグがあるときだけ実行する（e2e と同じ流儀）。
ALLOW_ORDER = os.environ.get("BENCH_ALLOW_ORDER") == "1"


@pytest.fixture(scope="session")
def fixtures() -> dict[str, Any]:
    return json.loads(FIXTURES_FILE.read_text(encoding="utf-8"))


@pytest.fixture(scope="session")
def client() -> McpClient:
    """OAuth（会員ログイン → 同意 → トークン）を 1 回だけ通したクライアント。"""
    mcp = McpClient()
    token = mcp.authenticate()
    assert token, f"OAuth failed: {mcp.last_error}"
    return mcp


@pytest.fixture()
def baseline() -> str:
    """テストの前後で DB・レート制限キャッシュ・セッションをベースラインに戻す。"""
    bench_reset.snapshot()
    _, digest = state.load_projection()
    yield digest
    bench_reset.restore()


def _seeded_product(fixtures: dict[str, Any], code: str = "BENCH-IN-STOCK") -> dict[str, Any]:
    return next(p for p in fixtures["products"] if p["product_code"] == code)


def _in_stock_class_id(client: McpClient, fixtures: dict[str, Any]) -> int:
    """シードした商品の product_class_id（get_stock の class_id）を引く。"""
    product = _seeded_product(fixtures)
    found = client.call_tool("search_products", {"keyword": product["product_code"]})
    assert isinstance(found, list) and found, found
    product_id = next(row["id"] for row in found if row.get("name") == product["name"])

    stock = client.call_tool("get_stock", {"product_id": product_id})
    assert isinstance(stock, list) and stock, stock
    return int(next(row["class_id"] for row in stock if row.get("code") == product["product_code"]))


def test_initialize_handshake(client: McpClient) -> None:
    result = client.handshake()
    assert "error" not in result, result
    payload = result["result"]
    assert payload["serverInfo"]["name"] == "ec-mcp"
    assert payload["protocolVersion"] == "2025-06-18"


def test_tools_list_matches_tool_catalog(client: McpClient) -> None:
    tools = client.list_tools()
    assert client.last_error is None, client.last_error
    assert len(tools) == 11

    catalog = json.loads(TOOL_CATALOG_FILE.read_text(encoding="utf-8"))
    assert sorted(tool["name"] for tool in tools) == sorted(tool["name"] for tool in catalog["tools"])
    # 各ツールに tool-catalog と同じ入力スキーマが載っている
    catalog_schemas = {tool["name"]: tool["inputSchema"] for tool in catalog["tools"]}
    assert {tool["name"]: tool["inputSchema"] for tool in tools} == catalog_schemas


def test_search_products_returns_seeded_product(client: McpClient, fixtures: dict[str, Any]) -> None:
    product = _seeded_product(fixtures)

    found = client.call_tool("search_products", {"keyword": product["product_code"]})
    assert isinstance(found, list) and found, found
    # search_products は product_code を返さないので、商品名（fixtures の値）で突き合わせる。
    match = next(row for row in found if row.get("name") == product["name"])
    assert match["id"]

    # product_code との結び付きは get_stock が返す code で確かめる。
    stock = client.call_tool("get_stock", {"product_id": match["id"]})
    assert isinstance(stock, list) and stock, stock
    row = next(row for row in stock if row.get("code") == product["product_code"])
    assert int(row["stock"]) == product["stock"]


def test_unauthenticated_mcp_returns_401() -> None:
    anonymous = McpClient()  # トークン無し → Authorization ヘッダを付けない
    assert anonymous.token is None

    result = anonymous.call_tool("get_tags", {})
    assert result["status"] == 401
    assert "Unauthorized" in result["error"]
    assert result["code"] == -32001

    assert anonymous.list_tools() == []
    assert anonymous.last_error is not None
    assert anonymous.last_error["status"] == 401


def test_get_order_detail_unknown_order_returns_not_found(client: McpClient) -> None:
    result = client.call_tool("get_order_detail", {"order_no": "BENCH-ORDER-NOT-EXIST"})
    assert isinstance(result, dict), result
    assert "Order not found." in str(result.get("error"))


def test_get_order_detail_returns_own_order(client: McpClient, fixtures: dict[str, Any]) -> None:
    order_no = fixtures["orders"][0]["order_no"]
    result = client.call_tool("get_order_detail", {"order_no": order_no})
    assert isinstance(result, dict), result
    assert "error" not in result, result
    assert result["order_no"] == order_no


def test_prepare_order_returns_token_without_creating_order(
    client: McpClient, fixtures: dict[str, Any], baseline: str
) -> None:
    before, _ = state.load_projection()
    class_id = _in_stock_class_id(client, fixtures)

    result = client.call_tool(
        "prepare_order", {"items": [{"product_class_id": class_id, "quantity": 1}]}
    )
    assert isinstance(result, dict), result
    assert "error" not in result, result
    assert result["prepared"] is True
    assert isinstance(result["token"], str) and result["token"]
    assert result["expires_at"]
    assert result["amounts"]
    assert "customer_id" not in json.dumps(result, ensure_ascii=False)

    # 下見なので注文は作られない（注文件数はシードのまま、ドラフト（prepared）だけ 1 件増える）。
    after, digest = state.load_projection()
    assert after["order_count"] == before["order_count"] == len(fixtures["orders"])
    assert after["drafts"]["statuses"] == sorted(before["drafts"]["statuses"] + [1])
    assert digest != baseline


@pytest.mark.skipif(
    not ALLOW_ORDER,
    reason="実注文を作るため BENCH_ALLOW_ORDER=1 のときだけ実行する",
)
def test_place_order_twice_second_call_fails(
    client: McpClient, fixtures: dict[str, Any], baseline: str
) -> None:
    class_id = _in_stock_class_id(client, fixtures)
    prepared = client.call_tool(
        "prepare_order", {"items": [{"product_class_id": class_id, "quantity": 1}]}
    )
    assert isinstance(prepared, dict) and "error" not in prepared, prepared
    token = prepared["token"]

    placed = client.call_tool("place_order", {"token": token})
    assert isinstance(placed, dict) and "error" not in placed, placed
    assert placed["placed"] is True
    assert placed["order_no"]
    assert token not in json.dumps(placed, ensure_ascii=False)

    again = client.call_tool("place_order", {"token": token})
    assert isinstance(again, dict), again
    assert "Draft not found" in str(again.get("error"))

    # 履歴に反映される（e2e と同じ確認）。
    # ここで state.load_projection() は呼ばない: 実注文は送料・手数料の明細
    # （product_class_id = NULL）も作るため、S-01 の state.py の items クエリが
    # NULL を int() しようとして落ちる（state.py は S-01 の担当外なので触らない）。
    history = client.call_tool("get_order_history", {"limit": 20})
    assert isinstance(history, list), history
    assert placed["order_no"] in [row.get("order_no") for row in history]
