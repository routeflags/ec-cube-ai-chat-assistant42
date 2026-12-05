# Changelog

## [1.2.0] - 2026-12-05

### Added
- MCP サーバー（`POST /mcp`、Streamable HTTP）を追加。商品カタログ 7 ツールに加え、注文読み取りの `get_order_history` / `get_order_detail` を提供（計 9 ツール）
- OAuth 2.1 対応: 動的クライアント登録（`/register`）、PKCE、同意画面（`/authorize`）、トークン（`/token`）、失効（`/revoke`）、保護リソースメタデータ（`/.well-known/oauth-protected-resource/mcp`）、認可サーバーメタデータ（`/.well-known/oauth-authorization-server`）、Discovery 文書（`/.well-known/mcp.json`）
- スコープ `catalog.read` / `orders.read` を導入。注文ツールは `orders.read` を要求し、**会員 ID は OAuth トークンからのみ**決まる（ツール引数では受け取らない）
- 管理画面に MCP の接続一覧と解除を追加

### Changed
- マイグレーションの DB 方言差を `DoctrineMigrations/PlatformDdl.php` に集約し、MySQL / PostgreSQL / SQLite で同じスキーマになるようにした
- レート制限を追加（`/authorize` 60/分、`/token`・`/revoke` 60/分、`/register` 10/時）
- ツール定義の `input_schema.properties` が空のとき `[]`（配列）になっていたのを `{}`（空 map）に正規化。公式 MCP SDK のクライアントが `tools/list` をスキーマ検証で拒否していた

### Fixed
- 同意画面が実テーマで 500 になっていたのを修正（`default_frame.twig` 継承をやめて自己完結 HTML に変更。`dtb_page` 未登録のルートでは `Page.url` が空でテーマの `meta.twig` が失敗していた）
- 注文履歴に購入処理中（`order_no` 未採番）の受注が混ざっていたのを修正。マイページと同じ `incomplete_order_status_hidden` フィルタを照会中だけ有効化する
- `bin/verify-plugin.sh` がリポジトリ内の `.delta`（Delta の worktree 複製）を数えて EasyArticle チェックが誤って NG になっていたのを修正

## [1.1.3] - 2026-09-09

### Fixed
- 価格の税込・税抜の誤表示を修正: EC-CUBE の `price02` は税抜保存が仕様のため、ページコンテキストの価格帯を「円（税込）」→「円（税抜）」に変更し、ツール定義（`search_products` / `get_product_detail` / `get_stock`）に税抜価格である旨を明記
- Discovery 文書（`/.well-known/mcp.json`）の表示名を DB のショップ名から参照するように変更（未設定・DB 不可時は従来の `EC-CUBE MCP` にフォールバック、`serverInfo.name` は不変）

## [1.1.2] - 2026-09-08

### Fixed
- オーナーズストア審査指摘に対応: `composer.json` の `description` をプラグイン名称「AIチャットアシスタント」に変更（[プラグイン仕様](https://doc4.ec-cube.net/plugin_spec) に準拠）
- `composer.json` の `require` に `ec-cube/plugin-installer: ^2.0` を追加（4.2系以降の仕様に準拠）
- 商品名・文書内の表記を「for EC-CUBE 4.2/4.3」に更新（4.3対応を明示）
- PostgreSQL/SQLite で商品検索が500エラーになる問題を修正（LIKEエスケープ文字を `!` に統一しDB差異を解消）
- PostgreSQL で商品の表示状態（真偽値）比較がエラーになる問題を修正（真偽値をバインドで渡すよう変更）

## [1.1.1] - 2026-09-07

### Fixed
- チャットウィジェットでIME変換中のEnter確定が誤送信されないよう修正（`compositionstart/end` + `e.isComposing || keyCode 229` ガード）
- 商品キーワード検索の `LIKE ... ESCAPE '\'` を `ESCAPE '\\'` に修正（MariaDB/MySQL ERROR 1064 で検索全滅する問題を解消）

## [1.1.0] - 2026-09-05

### Added
- Web MCP 対応（Streamable HTTP） — `POST /mcp`（initialize / tools/list / tools/call x7）+ `GET /.well-known/mcp.json`（Discovery, transport: streamable-http）
- MCP HTTP コントローラ `McpHttpController` / サービス `McpHttpService` / `RateLimitService`（`cache.app` で IP別 120/min, `get_stock` 60/min, PSR-6準拠キー）
- CORS（`ACAO: *` + `Vary: Origin` + `OPTIONS 204`）、`415` + `jsonrpc:"2.0"` 検証、サニタイズ（SQL漏洩防止）
- Playwright e2e `e2e/mcp.spec.ts` 33 tests（T-01〜T-08）+ `playwright.config.ts` + Docker 試験（`eccube-e2e-test-42:8085` で 33 passed）

### Fixed
- `LIKE` ワイルドカード `\%\_` エスケープ + `ESCAPE '\'`、在庫 `stock_unlimited=true` 時 `stock:null` 曖昧化
- RateLimit flaky（YmdHi 分跨ぎ）を上限 240 + 分跨ぎ警告で harden
- `verify-plugin.sh` の `routes >=28` 緩和、hardcode 除外

### Security
- `sanitizeErrorMessage` で `SQLSTATE/Doctrine/plg_/dtb_/INSERT/DELETE/TABLE/.php` を `Internal error` に置換

## [1.0.1] - 2026-09-04

### Fixed
- `ServiceWiring` 統合テスト追加、DI 不整合修正（DesignController）、イベントサブスクライバ改善

## [1.0.0] - 2026-08-15

### Added
- AI チャットウィジェット（フロントエンド）
- OpenAI / Anthropic / Google Gemini 3プロバイダ対応
- 外部 JSON モデル定義（`ai_models.json`）
- MCP サーバー（STDIO transport）
- 管理画面ダッシュボード（KPI / 統計 / エラーアラート）
- チャット履歴管理（検索 / フィルタ / 詳細表示）
- 統計・レポート（プロバイダ別 / モデル別 / 時間別 / CSV出力）
- ナレッジ管理（FAQ / 商品情報 CRUD）
- 自動応答シナリオ（キーワードトリガー / exact/contains/regex）
- デザイン設定（ウィジェット色 / サイズ / 位置）
- 通知設定（メール / Webhook / LINE）
- アクセス制限（IP / 時間帯 / ブロックワード）
- メール返信依頼機能（ユーザー側）
- PDCA ログ（ローカルDB + リモート送信）
- レート制限（セッション単位）
- CSRF 保護
- レスポンシブデザイン（PC / スマホ）

### Security
- API キーは DB に保存（マスク表示対応）
- CSRF トークン検証（管理画面削除操作）
- ログ匿名化（個人情報は記録しない）
- regex インジェクション対策（シナリオトリガー検証）
