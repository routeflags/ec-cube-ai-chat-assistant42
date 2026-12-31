"""EC-CUBE の 11 ツールを tau2 の ToolKit として定義する（S-05）。

各メソッドは `bench/eccube/mcp_client.py` を呼ぶだけの薄いラッパ。
引数（名前・必須・型）は `Service/ProductToolDefinition.php` の JSON Schema に
合わせ、ツール名も同じ 11 件にする:

  catalog.read   : search_products / get_product_detail / get_stock /
                   get_categories / get_category_products / get_tags / search_by_tag
  orders.read    : get_order_history / get_order_detail
  orders.write   : prepare_order / place_order

OAuth は 1 回だけ通してトークンを再利用する。`EcubeTools` はタスク×試行ごとに
新しい `Environment` と一緒に作られるので、認証もその単位で 1 回。
（ベースライン復元で DB が戻るとトークン行も消えるため、試行をまたいで
使い回すことはできない。）
"""

from typing import Any, Optional

from pydantic import BaseModel, Field

from tau2.environment.toolkit import ToolKitBase, ToolType, is_tool

from eccube.mcp_client import McpClient

from .data_model import EccubeDB


class OrderItem(BaseModel):
    """`prepare_order` の 1 明細（PHP 側スキーマと同じ 2 フィールド）。"""

    product_class_id: int = Field(
        description="Specification (product_class) id, as returned by get_stock (class_id)."
    )
    quantity: int = Field(description="Quantity (integer >= 1).")


class EccubeTools(ToolKitBase):
    """EC-CUBE `/mcp` の 11 ツールを tau2 の Tool に写す。"""

    db: EccubeDB

    def __init__(
        self,
        db: Optional[EccubeDB] = None,
        *,
        client: Optional[McpClient] = None,
        authenticate: bool = True,
    ) -> None:
        super().__init__(db if db is not None else EccubeDB())
        self._mcp: Optional[McpClient] = client
        self._ready = False
        if authenticate:
            self._ensure_ready()

    # ------------------------------------------------------------------
    #  MCP client（OAuth 1 回 + initialize 1 回）
    # ------------------------------------------------------------------

    def _ensure_ready(self) -> McpClient:
        if self._ready and self._mcp is not None:
            return self._mcp
        client = self._mcp if self._mcp is not None else McpClient()
        token = client.token or client.authenticate()
        if not token:
            raise RuntimeError(f"MCP OAuth failed: {client.last_error}")
        handshake = client.handshake()
        if isinstance(handshake, dict) and "error" in handshake:
            raise RuntimeError(f"MCP initialize failed: {handshake}")
        self._mcp = client
        self._ready = True
        return client

    def _call(self, tool_name: str, arguments: dict[str, Any]) -> Any:
        """None の引数は送らない（JSON Schema の「任意」と同じ意味にする）。"""
        payload = {key: value for key, value in arguments.items() if value is not None}
        return self._ensure_ready().call_tool(tool_name, payload)

    # ------------------------------------------------------------------
    #  カタログ（catalog.read）
    # ------------------------------------------------------------------

    @is_tool(ToolType.READ)
    def search_products(
        self,
        keyword: Optional[str] = None,
        category_id: Optional[int] = None,
        limit: int = 20,
        offset: int = 0,
    ) -> Any:
        """Search shop products by keyword (name, search word, product code) and/or category.

        Prices are tax-excluded (EC-CUBE price02). Each product url is the absolute
        product page URL of the shop.

        Args:
            keyword: Search keyword.
            category_id: Category id to filter by.
            limit: Maximum number of products to return (default: 20).
            offset: Offset into the result list (default: 0).

        Returns:
            A list of matching products as returned by the MCP server.
        """
        return self._call(
            "search_products",
            {"keyword": keyword, "category_id": category_id, "limit": limit, "offset": offset},
        )

    @is_tool(ToolType.READ)
    def get_product_detail(self, product_id: int) -> Any:
        """Get one product's detail (variants, stock, categories, images, tags).

        Prices are tax-excluded (EC-CUBE price02). `url` is the absolute product page URL.

        Args:
            product_id: Product id.

        Returns:
            The product detail object, or an error object if not found.
        """
        return self._call("get_product_detail", {"product_id": product_id})

    @is_tool(ToolType.READ)
    def get_stock(self, product_id: int) -> Any:
        """Get stock per specification (product_class) for one product.

        Prices are tax-excluded. Each row has `class_id` (use it as `product_class_id`
        for ordering) and `stock` (null when unlimited).

        Args:
            product_id: Product id.

        Returns:
            A list of variant/stock rows.
        """
        return self._call("get_stock", {"product_id": product_id})

    @is_tool(ToolType.READ)
    def get_categories(self, parent_id: Optional[int] = None) -> Any:
        """Get the category hierarchy; with parent_id, only its child categories.

        Args:
            parent_id: Parent category id (omit for root categories).

        Returns:
            A list of categories.
        """
        return self._call("get_categories", {"parent_id": parent_id})

    @is_tool(ToolType.READ)
    def get_category_products(
        self, category_id: int, limit: int = 50, offset: int = 0
    ) -> Any:
        """Get products that belong to the given category.

        Prices are tax-excluded; each product url is the absolute product page URL.

        Args:
            category_id: Category id.
            limit: Maximum number of products to return (default: 50).
            offset: Offset into the result list (default: 0).

        Returns:
            A list of products in the category.
        """
        return self._call(
            "get_category_products",
            {"category_id": category_id, "limit": limit, "offset": offset},
        )

    @is_tool(ToolType.READ)
    def get_tags(self) -> Any:
        """Get all registered tags.

        Returns:
            A list of tags.
        """
        return self._call("get_tags", {})

    @is_tool(ToolType.READ)
    def search_by_tag(self, tag_id: int, limit: int = 20, offset: int = 0) -> Any:
        """Get products that have the given tag.

        Prices are tax-excluded; each product url is the absolute product page URL.

        Args:
            tag_id: Tag id.
            limit: Maximum number of products to return (default: 20).
            offset: Offset into the result list (default: 0).

        Returns:
            A list of tagged products.
        """
        return self._call(
            "search_by_tag", {"tag_id": tag_id, "limit": limit, "offset": offset}
        )

    # ------------------------------------------------------------------
    #  注文履歴（orders.read）
    # ------------------------------------------------------------------

    @is_tool(ToolType.READ)
    def get_order_history(self, limit: int = 5) -> Any:
        """Get the authenticated member's own orders, newest first.

        Amounts are tax-included Japanese yen. Only the OAuth-authenticated member's
        orders are returned. Item lines are summarized (first 3 lines plus
        `items_omitted`); use get_order_detail for all lines.

        Args:
            limit: Maximum number of orders to return (default: 5, max: 20).

        Returns:
            A list of orders.
        """
        return self._call("get_order_history", {"limit": limit})

    @is_tool(ToolType.READ)
    def get_order_detail(self, order_no: str) -> Any:
        """Get one order of the authenticated member by order number.

        Amounts are tax-included Japanese yen. Another member's order number and a
        non-existent order number both return the same `Order not found.` result.

        Args:
            order_no: Order number (as returned by get_order_history).

        Returns:
            The order detail object, or an error object if not found.
        """
        return self._call("get_order_detail", {"order_no": order_no})

    # ------------------------------------------------------------------
    #  注文（orders.write）: 下見 → 確定
    # ------------------------------------------------------------------

    @is_tool(ToolType.WRITE)
    def prepare_order(self, items: list[OrderItem]) -> Any:
        """Preview an order and get a one-time confirmation token (no order is placed yet).

        Returns line items, tax-included amounts in JPY (shipping and fees included)
        and a `token` valid for 15 minutes and one use. The order belongs to the
        OAuth-authenticated member; the shipping address is the member's default.

        Args:
            items: Line items to order (at least one).

        Returns:
            The order preview with `amounts`, `note` and `token`, or an error object.
        """
        normalized = [
            item.model_dump() if isinstance(item, BaseModel) else dict(item)
            for item in items
        ]
        return self._call("prepare_order", {"items": normalized})

    @is_tool(ToolType.WRITE)
    def place_order(self, token: str) -> Any:
        """Place the order using the token returned by prepare_order (irreversible).

        The token can be used once and expires after 15 minutes. If prices changed
        since prepare_order the order is not placed and a new preview is required.

        Args:
            token: The token returned by prepare_order.

        Returns:
            The placed order (including `order_no` and amounts), or an error object.
        """
        return self._call("place_order", {"token": token})
