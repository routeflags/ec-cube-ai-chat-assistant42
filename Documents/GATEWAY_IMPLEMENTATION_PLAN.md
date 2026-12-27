# ChatGPT プラグイン用ゲートウェイ実装計画（サーバーサイド）

ChatGPT / Codex のプラグインディレクトリに固定 HTTPS URL で登録できるよう、複数店舗の MCP サーバー（`POST /mcp`）を束ねる**サーバーサイドのゲートウェイ**を実装するための計画。

- 作成日: 2026-12-27
- 親計画: [CHATGPT_PLUGIN_PLAN.md](CHATGPT_PLUGIN_PLAN.md) §4.2〜4.4（G の設計方針・実装上の問題点）
- プラグイン側の更新 issue: <https://github.com/routeflags/ec-cube-ai-chat-assistant42/issues/41>
- 対象: ゲートウェイ（別リポジトリ・別デプロイの新規サービス）
- 前提: 店舗側プラグイン 1.5.0 の MCP / OAuth 実装をそのまま利用する（プラグインの変更は別 issue。1.5.0 で 11 ツール化・`orders.write`・商品除外・`mcp_enabled`・`termsAcknowledged`・注文の `order_no` / `channel` 記録が入った）。最初のテナント候補 `https://www.thch-vape.shop` は現在プラグイン 1.1.2 のため、テナント接続前に 1.5.0 以降へ更新する必要がある（§14）
- 配置: **ゲートウェイは店舗サイト（`www.thch-vape.shop`、85.131.197.31）とは別のサーバーに置く**。`rakuichi-rakumon.jp` のサーバー（153.126.189.79、agent-bank の Docker Compose + Caddy + Ansible 構成、§14.4）に同居する
- 本番 origin（決定）: **`https://chatgpt.rakuichi-rakumon.jp`**（上記サーバーの Caddy でリバースプロキシ、§14.4）。公開後に origin 変更不可のため、`GATEWAY_BASE_URL` はこの値に固定する
- 非ゴール（初回）: MCP Apps UI、課金、Claude 対応、OpenAI への事前照会（オーナー判断により行わない）。注文書き込み 2 ツール（`prepare_order` / `place_order`）はカタログに含める（D6 / D7）

---

## 1. 全体像

```mermaid
flowchart LR
  C["ChatGPT / Codex"] -->|OAuth 2.1 + MCP| G["Gateway (chatgpt.rakuichi-rakumon.jp)"]
  G -->|tenant registry| DB[("PostgreSQL")]
  G -->|OAuth client| S1["store-a.example /mcp + OAuth"]
  G -->|OAuth client| S2["store-b.example /mcp + OAuth"]
```

- **ChatGPT** → **ゲートウェイ** `https://chatgpt.rakuichi-rakumon.jp/mcp`（固定 URL）。OAuth 2.1 で認証。
- **ゲートウェイ** → **各店舗** `https://<store>/mcp`。店舗の OAuth で会員の認可を得て、店舗発行のアクセストークンで呼び出す。
- **1 ChatGPT 接続 = 1 店舗 = 1 会員**。複数店舗を使う場合は接続を分ける（ChatGPT の複数アカウント接続で対応）。
- ゲートウェイは ChatGPT から見ると単一の MCP サーバー（兼 認可サーバー）、店舗から見ると 1 つの OAuth クライアント。

---

## 2. 固定する設計判断

| # | 判断 | 内容 | 理由 |
| --- | --- | --- | --- |
| D1 | 1 接続 = 1 店舗 = 1 会員 | ゲートウェイの OAuth アクセストークンは `tenant_id` と店舗会員（店舗トークン）に束縛 | 店舗の会員 ID 空間は店舗ごとに独立。複数店舗の混合を防ぐ |
| D2 | 店舗の同定 | 接続時の認可画面で店舗 URL（`https://<store>`、サブディレクトリ含む）を入力。登録済みの有効テナントと完全一致で照合 | ChatGPT の認可 URL は固定で、テナントを URL に埋め込めない |
| D3 | 会員認証の委譲 | ゲートウェイは店舗の認可サーバーを OAuth クライアントとして利用（認可コード + PKCE S256）。会員 ID は店舗のトークンが表す | 会員 DB は店舗にしかない。ゲートウェイが会員情報を持たない |
| D4 | 店舗側クライアント登録 | **DCR**（店舗の `POST /ai-chat-assistant/oauth/register`、公開クライアント）を優先。DCR が無効な店舗は **CIMD**（ゲートウェイの `GET /oauth/client.json`）にフォールバック | 店舗の既定は DCR 有効（管理画面で無効化可能）。両対応で設定差を吸収 |
| D5 | テナント所有確認 | 店舗管理画面で設定する既存の **MCP 接続トークン**（32 文字以上）を登録時に受け取り、`POST <store>/mcp` の `tools/list` が成功し `serverInfo.name == "ec-mcp"` とツール名を確認する。トークンは暗号化保存し、定期再確認に使う | プラグイン変更なしで所有確認できる。接続トークンは店舗管理者しか設定・閲覧できない |
| D6 | ツールカタログの正本 | ゲートウェイが固定のカタログを返す。11 ツール（商品 7 + 注文履歴 2 + 注文書き込み 2: `prepare_order` / `place_order`）。店舗の `tools/list` とは名前・入力スキーマの互換を契約テストで担保 | OpenAI のスキャンで全テナント同じ定義を返す必要がある。店舗のプラグイン版差で定義が揺れないようにする。注文できるよう 11 ツールに拡大（オーナー決定 2026-12-27） |
| D7 | スコープ | `catalog.read`（商品 7 ツール）、`orders.read`（注文履歴 2 ツール）、`orders.write`（注文 2 ツール）。店舗の OAuth にも同じ名前で要求する | プラグインの `McpOAuthScopes` と同名。注文は `prepare_order` の下見と利用者の明示同意の後 `place_order` で確定する（オーナー決定 2026-12-27） |
| D8 | プロトコル | Stateless Streamable HTTP（JSON 応答）。`initialize` / `notifications/initialized` / `ping` / `tools/list` はゲートウェイ内で応答。`tools/call` のみ店舗へ転送。`GET /mcp` は 405 | プラグインと同じ。ChatGPT は `Content-Type: application/octet-stream` で POST するため受理する |
| D9 | ChatGPT 側クライアント登録 | ゲートウェイの認可サーバーは **DCR**（`POST /oauth/register`、公開クライアント + PKCE）を提供。CIMD は初回は広告しない（`client_id_metadata_document_supported` を出さない） | ChatGPT は DCR で接続できる。実装を単純化 |
| D10 | 認証必須 | `/mcp` は全メソッドで有効なゲートウェイアクセストークンを要求。未認証は 401 + `WWW-Authenticate`（`resource_metadata`） | プラグインの fail-closed 方針に合わせる。OpenAI のスキャンは OAuth 接続後に行われる |
| D11 | データベース | PostgreSQL 15+。トークン・クライアント・認可リクエスト・監査ログを保存 | 多インスタンスで共有できる永続ストアが必要 |
| D12 | 実装言語 | 未決（§12 #1）。推奨: TypeScript（Node.js 22）+ Fastify + PostgreSQL + Docker。代替: PHP 8.2 + Symfony | 別リポジトリの新規サービス。プラグインの PHP 制約を受けない |
| D13 | 配置 origin | ゲートウェイの origin は、登録するどのテナントの店舗 origin とも異なること（別サブドメインまたは別ドメイン）。決定値は `https://chatgpt.rakuichi-rakumon.jp`。起動時・テナント保存時に `new URL(GATEWAY_BASE_URL).origin === new URL(store_base_url).origin` を拒否する | 同一 origin だと店舗プラグインの `/mcp`・`/.well-known/oauth-authorization-server`・`/.well-known/oauth-protected-resource` と衝突し、OAuth の issuer も共有できない（§14） |
| D14 | 店舗への呼び出しヘッダ | ゲートウェイが店舗の `POST <store>/mcp` を呼ぶとき、全リクエストに `X-Ec-Cube-Client: gateway` ヘッダを付ける | 店舗プラグインは受注確定時、このヘッダがあれば注文ドラフトの `channel` に `mcp_gateway`、無ければ `mcp_direct` を記録する。店舗側で「チャット（ゲートウェイ）経由の注文」を集計できるようにする。認可の条件ではない |

---

## 3. エンドポイント

ベース URL は `GATEWAY_BASE_URL`（`https://chatgpt.rakuichi-rakumon.jp`）で固定し、リクエストの Host ヘッダから組み立てない（偽 Host 対策）。OAuth の `issuer` / `resource` も同じ値から作る。

| メソッド | パス | 認証 | 内容 |
| --- | --- | --- | --- |
| GET | `/.well-known/oauth-protected-resource` / `/.well-known/oauth-protected-resource/mcp` | なし | `{resource: "<BASE>/mcp", authorization_servers: ["<BASE>"], scopes_supported: ["catalog.read","orders.read","orders.write"], resource_documentation}`。CORS は `*`（公開情報） |
| GET | `/.well-known/oauth-authorization-server` | なし | `issuer`, `authorization_endpoint`, `token_endpoint`, `revocation_endpoint`, `registration_endpoint`, `response_types_supported: ["code"]`, `grant_types_supported: ["authorization_code","refresh_token"]`, `code_challenge_methods_supported: ["S256"]`, `token_endpoint_auth_methods_supported: ["none"]`, `authorization_response_iss_parameter_supported: true`, `scopes_supported` |
| GET | `/oauth/authorize` | ブラウザ | 認可リクエスト検証（`response_type=code`, `client_id`, `redirect_uri`, `scope`, `state`, `code_challenge`, `code_challenge_method=S256`, `resource`）。店舗 URL 入力ページを表示 |
| POST | `/oauth/authorize` | ブラウザ | 店舗 URL の受け取り → 店舗の認可エンドポイントへ 302。同意（許可/拒否）の POST もここで受ける（CSRF トークン検証） |
| GET | `/oauth/store/callback` | ブラウザ | 店舗の認可応答（`code` / `error`, `state`, `iss`）を受け、店舗 `/token` で交換。ゲートウェイの同意画面を表示 |
| POST | `/oauth/store/consent` | ブラウザ | 同意画面の許可/拒否。許可なら ChatGPT の `redirect_uri` へ `code` + `state` + `iss` で 302。拒否なら `error=access_denied` + `state` + `iss` |
| POST | `/oauth/token` | クライアント | `grant_type=authorization_code`（`code`, `redirect_uri`, `client_id`, `code_verifier`, `resource`）と `grant_type=refresh_token`（`refresh_token`, `client_id`, `resource`）。`Cache-Control: no-store` |
| POST | `/oauth/revoke` | クライアント | RFC 7009。アクセストークン/リフレッシュトークンの失効。リフレッシュトークン失効時は接続全体と店舗トークンも失効 |
| POST | `/oauth/register` | なし（レート制限） | DCR（RFC 7591）。公開クライアントのみ。`redirect_uris` は https（またはループバック）、最大 10 件・各 512 文字、フラグメント不可。`response_types: ["code"]`、`grant_types: ["authorization_code","refresh_token"]`、`token_endpoint_auth_method: "none"`、`client_name` ≤100 文字 |
| GET | `/oauth/client.json` | なし | ゲートウェイ自身の CIMD クライアントメタデータ（店舗への DCR フォールバック用）。`client_id` = この URL、`redirect_uris` = `["<BASE>/oauth/store/callback"]`、`grant_types`、`response_types`、`token_endpoint_auth_method: "none"`、`scope` |
| GET | `/.well-known/openai-apps-challenge` | なし | 環境変数の検証トークンをプレーンテキストのみで返す（未設定は 404） |
| POST | `/mcp` | Bearer | MCP（JSON-RPC 2.0）。未認証・無効トークンは 401 + `WWW-Authenticate: Bearer resource_metadata="<BASE>/.well-known/oauth-protected-resource/mcp"`（トークン提示時は `error="invalid_token"` を付ける） |
| GET | `/mcp` | — | 405（SSE 非提供） |
| OPTIONS | `/mcp` | なし | 204（設定した許可 Origin のみ CORS ヘッダを返す。既定は返さない） |
| GET | `/healthz` | なし | 200（DB 接続確認を含む。詳細は返さない） |
| — | 管理用 API / 画面 | 管理者 | §7。公開 `/mcp` とは別経路・別認証 |

### 3.1 `/mcp` のメソッド処理

| メソッド | 処理 |
| --- | --- |
| `initialize` | ローカル応答。`protocolVersion` は要求値が対応集合（2025-11-25 / 2025-06-18 / 2025-03-26 / 2024-11-05）ならそれを返し、それ以外は 2025-06-18。`serverInfo` は `name: "ec-cube-ai-chat-assistant-gateway"`, `version`（ゲートウェイの semver）。`capabilities: {tools: {listChanged: false}}`。`instructions` はプラグインの `SERVER_INSTRUCTIONS` と同文（事実記述） |
| `notifications/initialized` ほか `notifications/*` | 202（空応答）。認証は必須 |
| `ping` | `{}` |
| `tools/list` | 固定カタログ（11 ツール）。`name` / `title` / `description` / `inputSchema` / `annotations` / `_meta.securitySchemes` を返す。認証済み接続のスコープに関係なく 11 ツールを返す（必要スコープは `securitySchemes` で示す） |
| `tools/call` | §5 C のとおり店舗へ転送。カタログにないツール（`prepare_order` / `place_order` を含む）は拒否（JSON-RPC エラー） |

- 未認証・無効トークンは HTTP 401 + `WWW-Authenticate`。認可は 401 ではなく、接続済みトークンのスコープ不足は HTTP 403（`insufficient_scope`）または JSON-RPC エラーで返す（実装時に統一し文書化）。
- 受付 Content-Type: `application/json`、`application/octet-stream`（ChatGPT 対策）。応答は `application/json`。
- バッチは非対応（単一 JSON-RPC のみ）。ボディは最大 256 KiB。
- 公開メタデータ（OAuth 2 本と challenge）は `Cache-Control` を短く（例 300 秒）、トークン応答は `no-store`。

---

## 4. データモデル（PostgreSQL）

全テーブルで `created_at` / `updated_at` を持つ。トークン類は SHA-256 ハッシュのみ保存し、平文は応答時以外保持しない。店舗トークンと接続トークン（所有確認用）は暗号化して保存する。

| テーブル | 主な列 | 用途 |
| --- | --- | --- |
| `tenants` | `id`(uuid), `store_base_url`(unique, 正規化済み), `display_name`, `status`(pending/active/suspended), `ownership_token_enc`, `ownership_verified_at`, `store_client_id`, `store_client_mode`(dcr/cimd), `last_checked_at`, `approved_by`, `approved_at` | 店舗（テナント） |
| `oauth_clients` | `client_id`, `client_name`, `redirect_uris`(jsonb), `grant_types`, `response_types`, `token_endpoint_auth_method`, `ip_hash`, `metadata`(jsonb) | ChatGPT 側 DCR クライアント |
| `auth_requests` | `id`(ランダム), `client_id`, `redirect_uri`, `scopes`, `state`, `code_challenge`, `resource`, `expires_at`, `consumed_at` | 進行中の ChatGPT 認可リクエスト（10 分） |
| `store_auth_flows` | `id`, `auth_request_id`, `tenant_id`, `store_code_verifier_enc`, `store_state`, `store_redirect_uri`, `expires_at` | 店舗 OAuth の往復状態（10 分） |
| `pending_connections` | `id`, `auth_request_id`, `tenant_id`, `store_access_token_enc`, `store_refresh_token_enc`, `store_token_expires_at`, `store_scope`, `expires_at` | 店舗同意後〜ゲートウェイ同意待ちの一時データ（10 分） |
| `connections` | `id`(uuid), `tenant_id`, `client_id`, `scopes`, `store_access_token_enc`, `store_refresh_token_enc`, `store_token_expires_at`, `store_scope`, `status`(active/revoked/needs_reauth), `last_used_at`, `revoked_at` | 1 接続 = 1 店舗 = 1 会員 |
| `access_tokens` | `token_hash`(unique), `connection_id`, `expires_at`, `revoked_at` | アクセストークン（1 時間） |
| `refresh_tokens` | `token_hash`(unique), `connection_id`, `expires_at`, `revoked_at`, `replaced_by_hash` | リフレッシュトークン（30 日、使用ごと回転） |
| `audit_logs` | `request_id`, `event`, `tenant_id`, `connection_id`, `tool`, `rpc_method`, `http_status`, `upstream_status`, `duration_ms`, `error_code`, `ip_hash`, `bytes_in`, `bytes_out`, `order_no` | 監査（トークン・ボディ・PII は記録しない）。`order_no` は `place_order` が成功したときだけ、応答に含まれる注文番号を記録する（オーナー決定 2026-12-27） |

- トークン形式: `bin2hex(random_bytes(32))` の 64 文字。ハッシュは `hash('sha256', $token)` 相当（言語非依存）。
- 暗号化: AES-256-GCM または libsodium secretbox。鍵は環境変数（32 バイト）で、鍵 ID を前置きしてローテーション可能にする。
- クリーンアップ: 期限切れの `auth_requests` / `store_auth_flows` / `pending_connections` は定期削除（1 時間）。期限切れトークンは 30 日後に削除。監査ログは既定 90 日保持。
- レートカウンタ: PostgreSQL の原子的 UPSERT で実装（多インスタンス共有）。必要なら Redis を足す。

---

## 5. 主要フロー

### A. テナント登録（ゲートウェイ管理画面）

1. 店舗管理者が EC-CUBE 管理画面「外部AI接続（MCP）」で接続トークン（32 文字以上）を生成・保存する（既存機能）。
2. ゲートウェイ管理画面で、店舗ベース URL・接続トークン・表示名・連絡先・規約同意（物理商品のみ／禁止品目を扱わない等）を入力する。
3. ゲートウェイの検証:
   - URL 正規化（https のみ、クエリ・フラグメント・userinfo 禁止、ホストはドメイン名、パスは保持。SSRF 検査は §8）。
   - `GET <store>/.well-known/mcp.json` が 200 で `transport.url` が `<store>/mcp` を指すことを確認（任意だが推奨）。**掲載の条件として `termsAcknowledged: true` を必須にする**（`false` の店舗は取扱商品の条件が未確認なので掲載対象外）。
   - 店舗が MCP を停止していると（`mcp_enabled = 0`）、Discovery・`/mcp`・OAuth のメタデータ・登録・認可・トークンが**すべて 404**（`{"error":"mcp_disabled"}`）になる。この検証で落ちるので、登録前に店舗側で有効にするよう案内する。
   - `POST <store>/mcp` に `Authorization: Bearer <接続トークン>` で `tools/list` を送り、200・`serverInfo.name == "ec-mcp"`・期待する 11 ツール名が含まれることを確認する。
   - 店舗の OAuth メタデータ（`GET <store>/.well-known/oauth-authorization-server`）を取得し、`registration_endpoint` があれば DCR でゲートウェイのクライアントを登録する（`client_name: "EC-CUBE AI Chat Assistant Gateway"`、`redirect_uris: ["<BASE>/oauth/store/callback"]`、`token_endpoint_auth_method: "none"`、scope は `catalog.read orders.read orders.write`）。DCR が無効なら `client_id_metadata_document_supported` と `client_id` = `<BASE>/oauth/client.json` を使う（CIMD）。
4. 管理者が承認して `status = active`。所有確認トークンは暗号化して保存し、定期再確認（例: 30 日ごと）に使う。失敗したら `suspended` にして通知。

### B. ChatGPT からの接続（認可コード + PKCE）

```mermaid
sequenceDiagram
  participant C as ChatGPT
  participant GW as Gateway
  participant ST as Store
  participant U as User
  C->>GW: GET /oauth/authorize (client_id, redirect_uri, scope, state, code_challenge, resource)
  GW->>U: 店舗 URL 入力ページ
  U->>GW: 店舗 URL 送信
  GW->>ST: 302 店舗 /ai-chat-assistant/oauth/authorize (... PKCE, state)
  ST->>U: 会員ログイン + 同意画面
  U->>ST: 許可
  ST->>GW: GET /oauth/store/callback (code, state, iss)
  GW->>ST: POST /ai-chat-assistant/oauth/token (code, code_verifier, ...)
  ST-->>GW: store access_token / refresh_token / scope
  GW->>U: ゲートウェイ同意画面（店舗名・スコープ）
  U->>GW: 許可
  GW->>C: 302 redirect_uri (code, state, iss=<BASE>)
  C->>GW: POST /oauth/token (code, code_verifier, resource)
  GW-->>C: access_token / refresh_token / expires_in / scope
```

- ゲートウェイの `authorize` では `client_id`（DCR 済み）、`redirect_uri` 完全一致、`resource` = `<BASE>/mcp`、`scope` が `catalog.read` / `orders.read` / `orders.write` の範囲であることを検証する。`code_challenge_method` は `S256` のみ。
- 店舗への認可要求では `scope` に `/oauth/authorize` で要求されたスコープを渡す（`catalog.read` / `orders.read` / `orders.write`）。店舗側の同意画面はそのまま表示される。店舗が返す `iss` がテナントのベース URL と一致することを検証する。
- 店舗トークンの交換に失敗した場合、ユーザーにはエラー画面（再試行リンク）を出し、ChatGPT へは `error=server_error` を返す。
- ゲートウェイ同意画面で拒否された場合は `redirect_uri?error=access_denied&state=...&iss=<BASE>` へ 302。
- 認可コードは 60 秒・1 回限り。再利用を検出したら、そのコードで発行済みの接続を失効させる。
- リフレッシュトークンは使用ごとに回転し、再利用を検出したら接続全体を失効させる。
- 店舗アクセストークンの期限切れは、ゲートウェイが店舗の `refresh_token` で更新する（同時更新を排他し、失敗時は接続を `needs_reauth` にして ChatGPT に 401 + `WWW-Authenticate` を返す）。

### C. `tools/call` の転送

1. `Authorization: Bearer <gateway access token>` を検証（ハッシュ照合、期限、失効、接続が active、テナントが active）。
2. JSON-RPC `tools/call` の `params.name` がカタログにあり、接続のスコープが必要スコープを満たすことを確認する（`catalog.read` / `orders.read` / `orders.write`）。
3. 店舗アクセストークンを取得（期限切れならリフレッシュ）。
4. 店舗 `POST <store>/mcp` に同じ JSON-RPC `tools/call` を送る（`Authorization: Bearer <store access token>`、`Content-Type: application/json`、`Accept: application/json`、`X-Ec-Cube-Client: gateway`（D14）、タイムアウト 15 秒、応答サイズ上限 1 MiB、リダイレクト不追従）。JSON-RPC の `id` はゲートウェイで振り直してよい。
5. 応答をそのまま返す（`result.content` / `result.isError` / `result.structuredContent`）。店舗のエラー（HTTP 4xx/5xx、タイムアウト、JSON 不正）は、ユーザーに内部情報を出さない MCP の `isError` 結果または JSON-RPC エラーに変換する。
6. 店舗が 401 を返した場合は 1 回だけリフレッシュして再試行。それでも失敗なら接続を `needs_reauth` にし、ゲートウェイのアクセストークンを失効させ、HTTP 401 + `WWW-Authenticate` を返す。
7. 監査ログを記録（tenant_id, connection_id, tool, 状態, 所要時間, upstream_status。トークン・引数・応答内容は記録しない。例外: `place_order` が成功したときは応答の `order_no` を記録する）。

### D. 失効・解除

- ChatGPT からの `/oauth/revoke`、またはゲートウェイ管理画面から接続を失効させる。
- 失効時はゲートウェイのトークンを失効させ、店舗の `/ai-chat-assistant/oauth/revoke` で店舗トークンの失効をベストエフォートで呼ぶ。
- テナントを `suspended` にすると、新規の認可と `tools/call` を拒否する（既存接続は失効扱い）。
- 店舗が「外部 AI 接続（MCP）を有効にする」のチェックを外すと（`mcp_enabled = 0`）、その店舗の全入口が 404 になる。所有確認・定期再確認でこの 404 を検出したら `suspended` にして通知する（`termsAcknowledged` が `false` に戻った場合も同様に掲載対象外とし、`suspended` にする）。

---

## 6. ツールカタログ（11 ツール）

プラグイン `Service/ProductToolDefinition.php`（1.5.0）の 11 ツールを正本とし、ゲートウェイ側に同じ JSON（`tool-catalog.json`、プラグインリポジトリの `openai-plugin/tool-catalog.json`）を同梱する。プラグインリポジトリとゲートウェイリポジトリの間は契約テストで一致を確認する。

| ツール | `_meta.securitySchemes` | 備考 |
| --- | --- | --- |
| `search_products` / `get_product_detail` / `get_stock` / `get_categories` / `get_category_products` / `get_tags` / `search_by_tag` | `[{type: "oauth2", scopes: ["catalog.read"]}]` | プラグイン側 G1 の修正に合わせる |
| `get_order_history` / `get_order_detail` | `[{type: "oauth2", scopes: ["orders.read"]}]` | 店舗の会員トークンで本人の注文だけ返る |
| `prepare_order` | `[{type: "oauth2", scopes: ["orders.write"]}]` | 下見（見積り）と使い切り token の発行。注文は作らない |
| `place_order` | `[{type: "oauth2", scopes: ["orders.write"]}]` | token で注文を確定する。取り消せない。店舗が設定した支払方法だけを使う |

- `title` / `description` / `inputSchema` / `annotations` はプラグインの定義と同一。
- サーバー `instructions` はプラグインの `SERVER_INSTRUCTIONS` と同一の事実記述。
- `orders.write` をカタログに含める（オーナー決定 2026-12-27）。注文は `prepare_order` の下見と利用者の明示的な同意の後にのみ `place_order` で確定することを、ツール説明とプラグインの審査資料（`openai-plugin/plugin.json`）の両方に書く。
- カタログを変える場合は、`openai-plugin/tool-catalog.json` の再生成・プラグイン側との契約テスト・OpenAI の Rescan をセットで行う。

---

## 7. 管理・運用

| 項目 | 内容 |
| --- | --- |
| 管理画面/CLI | テナント登録・承認・停止・再確認、所有確認の再実行、接続一覧と失効、監査ログ検索、ヘルス表示。管理者は事前作成のアカウント（強力な認証、MFA 推奨、IP 制限可）。公開登録は不可 |
| 設定 | 環境変数 / シークレットマネージャ: `GATEWAY_BASE_URL`, `DATABASE_URL`, `TOKEN_ENCRYPTION_KEY`, `OPENAI_APPS_CHALLENGE_TOKEN`, `TRUSTED_PROXY_CIDRS`, `AUDIT_RETENTION_DAYS` など |
| 監視 | リクエスト数・エラー率・店舗応答時間・リフレッシュ失敗・401/403/429・テナント数。構造化ログ（JSON、リクエスト ID） |
| 可用性 | 単一障害点になるため、最低 2 インスタンス＋ロードバランサ、DB バックアップ、リストア手順、鍵ローテーション手順を用意 |
| 障害対応 | 全接続失効、鍵ローテーション、店舗一時停止、監査ログの保全。店舗セルフ接続（C）を逃げ道として維持 |
| 保持 | 監査ログ 90 日、期限切れトークン 30 日、認可の一時データ 1 時間 |

---

## 8. セキュリティ要件

- **SSRF**: 店舗 URL は登録者の入力。`https` 必須・ポート 443 のみ、DNS 解決後の全アドレスが public（private / loopback / link-local / CGNAT / multicast / ULA / IPv4-mapped IPv6 / `169.254.169.254` 等を拒否）であること。解決した IP に固定して接続（DNS リバインディング対策）。リダイレクト不追従。接続タイムアウト 3 秒・全体 15 秒・応答 1 MiB 上限。
- **店舗 URL 正規化**: スキーム・ホスト小文字化、デフォルトポート除去、クエリ・フラグメント・userinfo 禁止、IP リテラル禁止、パスは保持。テナントは正規化 URL の完全一致のみ許可。
- **DCR（ChatGPT 側）**: 公開クライアントのみ、リダイレクト URI の形式・件数・長さ制限、レート制限 10 回/時/IP、総クライアント数上限。`client_id` は 256 ビットランダム。
- **認可・同意画面**: HTML エスケープ、CSRF トークン、CSP（自オリジンのみ）、外部リソースなし。同意画面に店舗名・リダイレクト先 origin・要求スコープを必ず表示。認可エンドポイントはレート制限 60 回/分/IP。
- **トークン**: 不透明 256 ビット、ハッシュ保存、短命（アクセス 1 時間・コード 60 秒・リフレッシュ 30 日）、リフレッシュ回転と再利用検出、失効連鎖。ログ・例外メッセージにトークン値を出さない。
- **レート制限・クォータ**: 接続（アクセストークン）単位とテナント単位。例: `/mcp` 全体 120 回/分、`get_stock` 60 回/分、注文履歴系 60 回/分、全体の IP 単位上限。店舗側の会員単位制限（プラグイン既定）と二重になる点を考慮し、ゲートウェイ側は DoS 防御を主目的とする。
- **入力制限**: `/mcp` ボディ 256 KiB、JSON 深さ・文字列長制限、JSON-RPC メソッド制限。`/oauth/*` ボディも上限付き。
- **レスポンスヘッダ**: `X-Content-Type-Options: nosniff`、トークン応答に `Cache-Control: no-store`、`Pragma: no-cache`。`/mcp` の CORS は既定で返さない（許可 Origin 設定時のみ）。
- **テナント分離**: すべてのクエリを `tenant_id` / `connection_id` で絞る。店舗への外向き通信は登録済みテナントの URL のみ。
- **監査とプライバシー**: IP は SHA-256 ハッシュのみ。リクエスト/レスポンスの本文（商品・注文・会員データ）はゲートウェイのログに残さない。保存は最小限。例外として `place_order` の応答にある `order_no` だけは `audit_logs.order_no` に記録する（注文の追跡と集計のため。会員名・連絡先・明細は含めない）。
- **サプライチェーン**: 依存ロック、CI での脆弱性チェック。

---

## 9. 実装フェーズ

各フェーズの終わりに、そのフェーズのテストが緑であることを条件とする。

| フェーズ | 内容 | 完了条件 |
| --- | --- | --- |
| M0 基盤 | 実装言語・ホスティングの決定（本番 origin は `https://chatgpt.rakuichi-rakumon.jp` で決定済み、§14.4）・DNS/Caddy/compose の準備・DB。リポジトリ、CI、環境変数、ヘルスチェック | `GET https://chatgpt.rakuichi-rakumon.jp/healthz` が 200。デプロイ手順と TLS が確定 |
| M1 MCP コア | OAuth/保護リソースメタデータ 2 本、challenge ルート、`/mcp` の認証ミドルウェア、`initialize` / `ping` / `notifications` / `tools/list`（11 ツール）、401 + `WWW-Authenticate`、405/OPTIONS | メタデータと 401 応答が仕様どおり。未認証で全メソッドが 401。ツールカタログが契約テストと一致 |
| M2 OAuth（ChatGPT 側） | DCR、`authorize`（店舗入力）、`auth_requests`、店舗 OAuth（DCR/CIMD）、`store/callback`、同意画面、`/token`（コード/リフレッシュ）、`/revoke`、PKCE S256、`resource` 束縛、`iss` | モック店舗で認可〜トークン〜リフレッシュ〜失効が通る。異常系（state 不一致、iss 不一致、期限切れ、再利用）が拒否される |
| M3 テナント管理 | 所有確認（接続トークンで `tools/list`）、DCR/CIMD クライアント登録、テナント承認・停止、接続一覧・失効、暗号化保存、管理画面/CLI | 登録から active まで通る。停止で認可と `tools/call` が止まる |
| M4 ツール転送 | `tools/call` の店舗転送、スコープ検査、店舗トークンのリフレッシュ、エラー変換、タイムアウト、監査ログ | モック店舗で商品・注文履歴ツールが動く。禁止ツールが拒否される。トークンがログに出ない |
| M5 堅牢化 | SSRF 対策、レート制限・クォータ、入力上限、ヘッダ、CORS、クリーンアップ、監視・バックアップ・鍵ローテーション | 攻撃テスト（SSRF 行列、過大入力、レート制限）が通る。監視・アラートが設定済み |
| M6 E2E | 実際の EC-CUBE デモ店舗（プラグイン 1.5.0+）で、実機 ChatGPT から接続 → 同意 → `tools/list` → 11 ツール実行（下見と注文の確定を含む）。OpenAI の提出用 `mcp.json` の値（`url` / `authorizationUrl` / `tokenUrl` / `registrationUrl`）を確定 | 実機 ChatGPT で 11 ツールが動作。`/.well-known/openai-apps-challenge` と OAuth メタデータが公開 URL で取得できる。Scan Tools 相当の確認が通る |

---

## 10. テスト計画

| 種別 | 内容 |
| --- | --- |
| Unit | PKCE/verifier、トークン生成・ハッシュ、スコープ表、URL 正規化・SSRF 判定、DCR 入力検証、暗号化、レート制限 |
| Integration | モック店舗（OAuth + MCP）で認可コードフロー、リフレッシュ回転、再利用検出、失効、店舗エラー・タイムアウト、テナント停止、監査ログの内容（秘密値なし） |
| Contract | ゲートウェイの埋め込み `tool-catalog.json` とプラグイン 1.5.0 の `openai-plugin/tool-catalog.json` が完全一致（11 ツールの name / title / description / inputSchema / annotations / `_meta.securitySchemes` とサーバー `instructions`）。プラグイン側は `php bin/export-tool-catalog.php --check` でも固定 |
| Security | SSRF 行列（`127.0.0.1`, `10.x`, `172.16.x`, `192.168.x`, `169.254.169.254`, `100.64.x`, `::1`, `fc00::`, `::ffff:127.0.0.1`）、リダイレクト拒否、DNS リバインディング、過大ボディ、XSS/CSRF、レート制限、ログ検査（トークン非出現） |
| E2E | 実 EC-CUBE デモ店舗 + 実機 ChatGPT（開発者モード）。11 ツールの実行、注文履歴（OAuth）、注文の下見と確定（OAuth `orders.write`）、未認証 401 → OAuth 誘導 |
| Load | `/mcp` と `/oauth/token` の同時負荷、レート制限の原子性、p95 目標（`tools/list` < 200ms、`tools/call` は店舗応答込みで 2s 以下を目安） |

### 10.1 検証の 3 層

ゲートウェイは **①モック店舗での単体 → ②実 EC-CUBE 1.5.0 との結合 → ③公開 URL + 実機 ChatGPT** の 3 層で検証し、§9 の M0〜M6 の完了条件ごとに証跡を残す。

#### 検証前の前提（プラグイン 1.5.0）

- 検証用 EC-CUBE は **プラグイン 1.5.0 以降**。`termsAcknowledged`（Discovery）、`mcp_enabled`（MCP の公開設定）、注文ドラフトの `order_no` / `channel` は 1.5.0 で入った。1.4.x の店舗は `termsAcknowledged` が Discovery に無く、掲載対象外になる
- ゲートウェイの埋め込みカタログを 1.5.0 の 11 ツール（`prepare_order` / `place_order` を含む）に更新し、スコープ型に `orders.write` を加える（1.4.1 の 9 ツールのままでは契約テストと注文ツールで落ちる）
- 店舗への `/mcp` 呼び出しには `X-Ec-Cube-Client: gateway` を付ける（店舗レポートの経路が `mcp_gateway` になる。無いと `mcp_direct`）
- `place_order` が成功したときだけ、応答にある `order_no` を `audit_logs.order_no` に記録する
- テナント登録と定期再確認では Discovery の `termsAcknowledged: true` を必須にし、店舗の 404 `mcp_disabled` は `suspended` として扱う

検証用店舗の準備: [LOCAL_VERIFICATION.md](LOCAL_VERIFICATION.md) の検証ショップ（公開 HTTPS は [CHATGPT_CONNECT.md](CHATGPT_CONNECT.md) §7 のトンネル）。`.env` に `TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR`・`AI_CHAT_BASE_URL=https://<公開URL>`・`framework.trusted_hosts` を設定し、管理画面「外部AI接続（MCP）」で MCP 有効（既定 1）・「取扱商品の確認」にチェック・注文確定に使う支払方法・除外カテゴリ／ダウンロード商品除外・接続トークンを設定する。会員（既存注文あり）、商品・在庫、除外対象の商品を用意する。

#### 層 1: ゲートウェイ単体（モック店舗、CI）

`go test -race ./...` / `go vet ./...` / `gofmt -l .` / `govulncheck ./...` に加え、モック店舗（OAuth + MCP の HTTP テストサーバー）で M2〜M5 の異常系まで通す。

| フェーズ | 確認内容 |
| --- | --- |
| M0 | `/healthz` 200（DB 接続込み）、TLS・Caddy、DB マイグレーション |
| M1 | メタデータ 2 本の JSON 項目、challenge、`GET /mcp` 405、`OPTIONS /mcp` 204（CORS は許可 Origin のみ）、未認証 `POST /mcp` 401 + `WWW-Authenticate: Bearer resource_metadata="<BASE>/.well-known/oauth-protected-resource/mcp"`、`Content-Type: application/octet-stream` 受理、バッチ拒否、256 KiB 超 413、`tools/list` が契約カタログと一致 |
| M2 | DCR の入力検証（http リダイレクト拒否・件数・長さ・フラグメント）とレート制限 10 回/時/IP、`/oauth/authorize` の検証、認可コード 60 秒・単回使用、PKCE S256、`resource` 束縛、`iss`、リフレッシュ回転と再利用検出（接続全体の失効）、`/oauth/revoke`、店舗 401 時の 1 回だけのリフレッシュと `needs_reauth` |
| M3 | 所有確認（接続トークンで `tools/list`、`serverInfo.name == "ec-mcp"`）、`termsAcknowledged: false` と 404 `mcp_disabled` の拒否、承認・停止、接続一覧と失効（店舗 `/oauth/revoke` 連鎖） |
| M4 | スコープ検査（`catalog.read` で注文系・履歴が拒否）、カタログ外ツール拒否、タイムアウト 15 秒、リダイレクト不追従、応答 1 MiB 上限、店舗 4xx/5xx・JSON 不正の変換（内部情報を出さない）、`audit_logs.order_no`、監査ログにトークン・引数・本文・PII が無いこと |
| M5 | SSRF 行列、DNS リバインディング、レート制限の原子性、入力上限、ヘッダ（`X-Content-Type-Options: nosniff`、トークン応答 `Cache-Control: no-store`・`Pragma: no-cache`）、同意画面の XSS/CSRF/CSP、クリーンアップ（認可一時データ 1 時間・期限切れトークン 30 日・監査ログ 90 日）、鍵ローテーション |

#### 層 2: ゲートウェイ + 実 EC-CUBE 1.5.0 の結合（ステージング/ローカル）

公開 URL（本番と同じ origin でも一時トンネルでも可。メタデータと `GATEWAY_BASE_URL` が一致していること）で行う。

入口の確認:

```bash
BASE=https://chatgpt.rakuichi-rakumon.jp
curl -si $BASE/healthz
curl -s  $BASE/.well-known/oauth-protected-resource/mcp | jq   # resource / authorization_servers / scopes_supported 3 つ
curl -s  $BASE/.well-known/oauth-authorization-server | jq
curl -si $BASE/.well-known/openai-apps-challenge                # 200 プレーンテキスト（未設定は 404）
curl -si $BASE/mcp                                             # GET 405
curl -si -X OPTIONS $BASE/mcp                                  # 204、CORS ヘッダなし（許可 Origin 設定時のみ）
curl -si -X POST $BASE/mcp -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}'  # 401 + WWW-Authenticate

curl -s https://<demo-store>/.well-known/mcp.json | jq '{transport, termsAcknowledged, n: (.tools|length)}'
# transport.url が公開 URL の /mcp、termsAcknowledged が true、tools が 11
```

結合シナリオ（ChatGPT の代わりに MCP Inspector または curl スクリプトで OAuth から流す）:

1. ゲートウェイ管理画面でテナント登録（店舗 URL + 接続トークン + 規約同意）。所有確認が店舗 `/mcp` に `tools/list` を投げ、11 ツールで成功する。店舗 OAuth の DCR（または CIMD `client.json`）でクライアントが登録され、管理者承認で `active`
2. DCR → `/oauth/authorize`（店舗 URL 入力）→ 店舗の会員ログイン → 店舗の同意画面（`orders.write` は「注文の下見・確定」）→ `/oauth/store/callback` → ゲートウェイ同意画面（店舗名・スコープ）→ `/oauth/token`。`Cache-Control: no-store`・`iss` 付き。`state` / `iss` / PKCE / `resource` の不一致とコード再利用は拒否され、再利用で接続が失効する
3. 取得したアクセストークンで `/mcp`: `initialize`（プロトコル版交渉）、`ping`、`notifications/initialized` 202、`tools/list` が 11 ツールでカタログ一致
4. 11 ツールを実店舗へ:
   - カタログ 7 ツール: 除外カテゴリ（子孫含む）・ダウンロード商品が出ない
   - 注文履歴 2 ツール: 本人の注文だけ。別会員・未ログインは拒否
   - `prepare_order`: 見積りと使い切り token。注文はまだ作られない。50,000 円超は拒否
   - `place_order`: EC-CUBE に受注が 1 件でき、在庫が減り、支払方法は管理画面で選んだもの。同じ token の 2 回目は失敗。支払方法未設定なら注文系は閉じる。`catalog.read` だけのトークンでは注文系・履歴が拒否される
5. 注文の計測: 店舗 DB の `plg_ai_chat_assistant_order_draft` に `order_no` と `channel = 'mcp_gateway'`。管理画面レポートの「MCP 経由の注文（チャット経由の購入）」に件数・キャンセル・売上。EC-CUBE でキャンセルするとキャンセル件数が増える。ゲートウェイの `audit_logs` の `place_order` 成功行に `order_no`（引数・本文・トークンは無い）。店舗へ直接接続した注文が `mcp_direct` になることも確認
6. 異常系:
   - 店舗管理画面で MCP を停止 → 店舗の全入口が 404 `{"error":"mcp_disabled"}`、ゲートウェイは `tools/call` で内部情報を出さないエラー、定期再確認で `suspended`
   - 規約確認を外す → Discovery の `termsAcknowledged: false`
   - 店舗管理画面で OAuth 接続を失効 → リフレッシュ失敗で `needs_reauth`、401 + `WWW-Authenticate`
   - ゲートウェイ管理画面で接続失効 → 店舗 `/oauth/revoke` まで呼ばれる
   - テナント停止 → 新規認可と `tools/call` を拒否
   - 店舗タイムアウト・5xx・巨大応答・リダイレクト → サニタイズされた `isError` / JSON-RPC エラー
   - ログ・監査・例外にトークン・メール・商品名・注文本文が出ないことを grep

#### 層 3: 公開 URL + 実機 ChatGPT（M6）

1. 本番相当の HTTPS（`https://chatgpt.rakuichi-rakumon.jp`。M6 前は一時トンネルでも可）と、プラグイン 1.5.0 のデモ店舗を公開する
2. `openai-plugin/mcp.json` を確定値に差し替える: `url = <BASE>/mcp`、`authorizationUrl = <BASE>/oauth/authorize`、`tokenUrl = <BASE>/oauth/token`、`registrationUrl = <BASE>/oauth/register`。カタログと `plugin.json` を 1.5.0 に合わせ `./bin/chatgpt-plugin-package.sh` で ZIP を作る
3. ChatGPT 開発者モードのカスタムコネクター（サーバー URL `<BASE>/mcp`）で接続し、401 → OAuth 誘導 → 店舗 URL 入力 → 会員ログイン → 店舗同意 → ゲートウェイ同意 → 戻る、を通す
4. `@` で呼び出して 11 ツールを実行: 商品検索（除外カテゴリ・ダウンロード商品が出ない）、注文履歴、`prepare_order` の下見 → 拒否して注文が作られないこと → 明示同意して `place_order` → EC-CUBE の受注・店舗レポート・ゲートウェイ監査を確認。50,000 円超、支払方法未設定、未ログイン、別会員の注文が見えないこと、MCP 停止・接続失効後の再認可導線も確認する
5. 証跡（会話スクリーンショット、同意画面、受注、`order_no`、レポート、`audit_logs`、`/healthz`、challenge、公開 URL のメタデータ）を残す。OpenAI 提出の動作確認と審査の正例・負例の根拠にする

### 10.2 完了の判定

- **M0〜M5**: 層 1（自動テスト）と層 2（実店舗結合）が緑。SSRF 行列・トークン非漏洩・失効連鎖の証跡が残る
- **M6**: 層 3 の実機 ChatGPT で 11 ツールが動き、`order_no` が店舗レポートとゲートウェイ監査の両方で追える。OpenAI の Scan Tools 相当と提出用 `mcp.json` の値が確定する
- 運用: `docker stats` / `free -m` で `mem_limit` を実測確定、バックアップ・リストアと鍵ローテーションを一度実施、クリーンアップと監査保持（90 日）を確認する

---

## 11. プラグイン側との境界

ゲートウェイが利用する既存のプラグイン機能（1.5.0）:

- `POST <store>/mcp`（JSON-RPC、Bearer、`tools/list` / `tools/call`、`Content-Type: application/octet-stream` 受理、ステートレス）
- `GET <store>/.well-known/mcp.json`、`GET <store>/.well-known/oauth-protected-resource`、`GET <store>/.well-known/oauth-authorization-server`
- `POST <store>/ai-chat-assistant/oauth/register`（DCR）、`GET/POST .../authorize`、`POST .../token`、`POST .../revoke`
- スコープ名 `catalog.read` / `orders.read` / `orders.write`、コード 60 秒・アクセス 1 時間・リフレッシュ 30 日
- 店舗 URL の組み立ては `AI_CHAT_BASE_URL` 設定済みの店舗ベース URL を使う

プラグイン側の変更（別 issue）:

- G1: 商品 7 ツールの `_meta.securitySchemes` を `oauth2` + `catalog.read` に修正（ゲートウェイのカタログと一致させる）
- G3: `orders.write` の同意画面説明を「注文の下見・確定」に修正
- G4: OpenAI 提出パッケージ（`plugin.json` / `mcp.json` / 正方形ロゴ / レビュー資料）のビルド
- G11: 商品・カテゴリの除外設定（デジタル商品・禁止品目をカタログ/注文から除外）
- ツールカタログ JSON の書き出し（ゲートウェイの契約テスト用。11 ツール・実装済み）
- 注文の紐付けと経路の記録（`order_no` / `channel`、実装済み。§2 D14）
- ドキュメント更新（`MCP_OAUTH_DESIGN.md` §13、`CHATGPT_CONNECT.md` §3 など）

プラグイン側で変更しないもの: `/mcp` の認証必須（fail-closed）、直接接続時の 11 ツール、`/.well-known/openai-apps-challenge`（ゲートウェイが提供）。注文 2 ツールもゲートウェイのカタログに含める（11 ツール。オーナー決定 2026-12-27）。

---

## 12. 決定が必要な事項

| # | 論点 | 選択肢 | 推奨・現状 |
| --- | --- | --- | --- |
| 1 | 実装言語・スタック | TypeScript（Node 22）+ Fastify / PHP + Symfony 等 | TypeScript + Fastify + PostgreSQL + Docker を推奨。決定後に着手 |
| 2 | ホスティング・本番ドメイン | 店舗サイトと同一サーバー / 別サーバー / クラウド | **決定済み: `https://chatgpt.rakuichi-rakumon.jp`**（`rakuichi-rakumon.jp` のサーバー 153.126.189.79 上の Docker サービスを Caddy で公開。§14.4）。DNS の A レコード追加（さくらのDNS）と Caddy 設定が必要。公開後に origin 変更不可。2 インスタンス＋LB は VPS のメモリ（1.9GiB）と相談 |
| 3 | 管理 UI の範囲 | 管理画面（Web）/ CLI のみ | テナント承認・停止・接続失効・監査検索ができる最小の管理画面。管理者認証は事前発行 |
| 4 | 店舗 OAuth クライアント登録 | DCR 優先 + CIMD フォールバック / DCR のみ | DCR 優先 + CIMD フォールバック（§2 D4） |
| 5 | 店舗所有確認 | 既存 MCP 接続トークンで `tools/list` / プラグインに専用コード追加 | 既存接続トークンで確認（プラグイン変更なし） |
| 6 | テナント承認 | 自動 / 管理者承認 | 管理者承認（5.1 / 5.2 の取扱商品の確認を含む） |
| 7 | 初回のスコープ・ツール | 9 ツール（`catalog.read` + `orders.read`）/ 11 ツール | **決定済み: 11 ツール（`catalog.read` + `orders.read` + `orders.write`）**。注文は下見と明示同意の後に確定する（オーナー決定 2026-12-27） |
| 8 | 監査ログ保持期間 | 30 / 90 / 180 日 | 90 日 |
| 9 | データ処理契約・プライバシーポリシー | 店舗との DPA、公表文書 | 実装前に文面を用意（§9.2） |
| 10 | 課金・運用主体 | 自社 / パートナー | 実装後に判断 |

---

## 13. 参考

- 親計画: [CHATGPT_PLUGIN_PLAN.md](CHATGPT_PLUGIN_PLAN.md)（§4.2 G の `mcp.json`、§4.3 設計方針、§4.4 問題点、§9.2 規約・法令）
- プラグイン側: [MCP_OAUTH_DESIGN.md](MCP_OAUTH_DESIGN.md)、[ORDER_TOOLS_DESIGN.md](ORDER_TOOLS_DESIGN.md)、[CHATGPT_CONNECT.md](CHATGPT_CONNECT.md)
- OpenAI: <https://developers.openai.com/plugins/deploy/submission>（提出・認証設定・ドメイン検証）、<https://developers.openai.com/plugins/build/auth>（OAuth 2.1 要件）、<https://developers.openai.com/plugins/build/plugins>（`mcp.json`・テンプレート・認証）

---

## 14. 店舗サイト（テナント）の配置確認（2026-12-27 実測）

確認対象: `https://www.thch-vape.shop`（既存の EC-CUBE サイト。nginx、HTTP/2、TLS 証明書の SAN は `thch-vape.shop` と `www.thch-vape.shop` のみ。A = `85.131.197.31`）

### 14.1 既存 URL の使用状況（GET で確認）

| パス | 既存サイトの応答 | ゲートウェイ計画との関係 |
| --- | --- | --- |
| `/mcp` | `GET` 405 / `POST` 200（プラグイン 1.1.2 が応答。未認証でも `tools/list` が返る） | **衝突**。店舗プラグインの MCP エンドポイント。ゲートウェイの `/mcp` に使えない |
| `/.well-known/mcp.json` | 200（プラグイン 1.1.2、ツール 12 個） | プラグインが使用 |
| `/.well-known/oauth-protected-resource` / `.../mcp` | 現在 404（プラグイン 1.1.2 に OAuth が無い） | **プラグイン 1.5.0 に更新すると使用される**（`Resource/config/routes.yaml` に定義） |
| `/.well-known/oauth-authorization-server` | 現在 404（同上） | **プラグイン 1.5.0 に更新すると使用される** |
| `/healthz` | 200 JSON（`{"status":"ok","checks":...}` を返す既存のヘルスチェック） | **衝突**。ゲートウェイのヘルスチェックに使えない |
| `/oauth/authorize` `/oauth/token` `/oauth/revoke` `/oauth/register` `/oauth/client.json` `/oauth/store/callback` `/oauth/store/consent` | 404 | 現状は空き。ただし同一 origin では issuer 問題（下記）が残る |
| `/.well-known/openai-apps-challenge` | 404 | 空き |

### 14.2 同一 origin に載せられない理由

1. **`/mcp` が店舗プラグインのもの**（プラグイン 1.1.2 でも 1.5.0 でも）。ゲートウェイの MCP エンドポイントを同じ `/mcp` に置けない。
2. **OAuth メタデータのパスがプラグイン 1.5.0 と重なる**。`/.well-known/oauth-authorization-server` と `/.well-known/oauth-protected-resource`（＋ `/mcp` 版）はプラグインの店舗 OAuth が使用する。同一 origin では issuer を共有できず、ChatGPT の認可サーバー発見（`/.well-known/oauth-authorization-server`）も店舗側の文書と区別できない。
3. **`/healthz` が既存のヘルスチェックで使用中**。
4. 既存サイトの nginx 設定・CSP（`default-src 'self'` 等）・Cookie（`eccube` セッション）とゲートウェイのセッションを混在させない方が安全。

### 14.3 結論と対応

- **ゲートウェイは店舗サイトと別 origin（別サーバー）に置く**（§2 D13）。本番 origin は `https://chatgpt.rakuichi-rakumon.jp` に決定済み（§14.4）。店舗サイトと同じ origin を使う案は下記の衝突で不可。
- これにより `/mcp`・`/.well-known/*`・`/oauth/*`・`/healthz` の衝突はなくなる。同一 origin を許す実装はしない（`GATEWAY_BASE_URL` とテナントの store origin の一致を拒否する）。
- 既存サイトのプラグインは **1.1.2** であり、ゲートウェイの前提（1.5.0 の OAuth 2.1・`/mcp` 認証必須・11 ツールと `orders.write`・商品 7 ツールの `oauth2` 宣言・`termsAcknowledged`・`mcp_enabled`）と一致しない。実測した差分:
  - `serverInfo.version = 1.1.2`、`protocolVersion = 2024-11-05`
  - ツール 12 個（商品 7 + `get_news` / `get_articles` / `search_information` / `search_help` / `get_help_detail`）。注文履歴 2 ツールは無い
  - `/ai-chat-assistant/oauth/authorize`・`/register` は 404（OAuth 未実装）
  - `POST /mcp` が未認証で 200（認証必須の現行仕様と異なる）
- したがって、**既存サイトをテナントとして接続する前に、プラグインを 1.5.0 以降へ更新する**（OAuth・スコープ・認証必須・注文履歴ツール・注文書き込み 2 ツールに加え、1.5.0 で `mcp_enabled`・`termsAcknowledged`・商品除外・注文の `order_no` / `channel` 記録が入る）。ゲートウェイのカタログ 11 ツールと互換になるのは 1.5.0 以降。加えて、1.1.2 の未認証 `/mcp` はセキュリティ上も早急に更新が必要。
- ゲートウェイの審査用デモ店舗を既存サイトにする場合は、この更新と、禁止品目・デジタル商品の除外（プラグイン側 issue #41）が完了していることを前提とする。

### 14.4 本番 origin と配置先（オーナー決定）

ゲートウェイの本番 origin は **`https://chatgpt.rakuichi-rakumon.jp`** に決定（2026-12-27）。店舗サイト（`www.thch-vape.shop`、85.131.197.31）とは**別サーバー**の `rakuichi-rakumon.jp`（A = `153.126.189.79`、Docker Compose + Caddy + Ansible 構成、リポジトリは agent-bank）に、ゲートウェイを Docker サービスとして同居させ、Caddy で `chatgpt.rakuichi-rakumon.jp` をリバースプロキシする。

実測（2026-12-27）: `chatgpt.rakuichi-rakumon.jp` は NXDOMAIN（未登録）。`rakuichi-rakumon.jp` のゾーンは自前（登録はさくらインターネット、NS は `ns1/ns2.dns.ne.jp`）で、80/443 は UFW・さくらのパケットフィルタとも開放済み（apex は Let's Encrypt を http-01 で取得済み）。

必要な準備（実装着手前）:

1. **DNS（さくらのDNS）**: A `chatgpt` → `153.126.189.79` を追加。ワイルドカードは使わない。AAAA は VPS の IPv6 到達性が未確認のため足さない。
2. **Caddyfile（agent-bank）**: `chatgpt.{$APP_DOMAIN:localhost} { reverse_proxy gateway:<port> }` の独立ブロックを追加。既存の apex ブロックのヘッダ類（`Permissions-Policy`・COOP/CORP 等、アプリ前提の設定）は流用しない。`www.` ブロックは apex 専用なので変更しない。ゲートウェイはステートレス JSON 応答（D8、`GET /mcp` は 405）なので SSE 中継用の `flush_interval` は不要。
3. **compose.production.yaml（agent-bank）**: ゲートウェイを既存ネットワーク（`lamprey`）にサービス追加。ホストへポート公開せず Caddy から `gateway:<port>` で到達させる。`restart: unless-stopped` とログ上限（10m×3）を他サービスと揃える。VPS は 1.9GiB で約 1.0GB 使用中のため、`mem_limit` は実測で決める。
4. **Ansible（agent-bank）**: `ansible/playbooks/app.yml` の build は現状 `web worker` 固定。ゲートウェイを自前 Dockerfile で建てるなら build 対象に追加し、公開イメージなら不要。Caddyfile を変更した場合は rsync → `compose up -d` → caddy 再作成。
5. **ゲートウェイ設定**: `GATEWAY_BASE_URL=https://chatgpt.rakuichi-rakumon.jp`。OAuth の `issuer` / `resource`、`/.well-known/openai-apps-challenge`、DCR の登録 URL、ChatGPT に提出する URL はすべてこの値から生成される。
6. **テナント側**: 店舗サイト `https://www.thch-vape.shop` は origin が異なるため D13 を満たし、テナントとして登録できる。ただし §14.3 のとおり、テナントにする前にプラグインを 1.1.2 → 1.5.0 以降へ更新する。

留意: 公開後に origin を変更できないため、DNS 追加と Caddy の疎通（`GET https://chatgpt.rakuichi-rakumon.jp/healthz` が 200、既存の `https://rakuichi-rakumon.jp/` と `https://www.thch-vape.shop/mcp` が従来どおり応答）を確認してから提出する。

ゲートウェイのコンテナ・Caddy・compose・Ansible の設計は agent-bank リポジトリ側の設計書と整合させる（本節の前提値を共有する）。

