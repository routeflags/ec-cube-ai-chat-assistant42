# MCP OAuth 実装設計（認可サーバーをプラグイン内に置く）

注文系ツール（会員固有の読み書き）を追加するための認可基盤。ChatGPT / Claude は「独自 API キー」を送れないため、会員の識別は OAuth 2.1 でしか実現できない。

- 前提: [ChatGPT プラグイン登録計画](CHATGPT_PLUGIN_PLAN.md)（ディレクトリ登録と要件）、[注文ツール設計](ORDER_TOOLS_DESIGN.md)、[接続手順](CHATGPT_CONNECT.md)
- ステータス: **認可サーバー一式と注文系ツール（読み取り 2 + 書き込み 2）を実装済み**。`/authorize`（GET/POST）・同意画面・会員ログイン誘導・`/token`・`/revoke`・`/register`（DCR）・CIMD・メタデータ 2 本・`/mcp` の Bearer 受理・管理画面の接続一覧と解除まで入っている。残りは実機 ChatGPT での接続確認。
- 検証: Unit 634 / Integration 44 / Matrix 45（3 DB）/ `make verify` 6/6（PHPCS 0）。**EC-CUBE 4.2 実機（Docker）でログイン誘導→同意→コード→トークン→`/mcp` 呼び出しをブラウザと curl で通しで確認済み**（詳細は 12 章）。実機 ChatGPT コネクタからの接続だけは未実施。

---

## 1. 決定事項

| 項目 | 決定 | 理由 |
| --- | --- | --- |
| 認可サーバーの設置場所 | **各店舗の EC-CUBE（プラグイン内）** | 会員 ID は店舗 DB にしか存在しない。中央集約には会員情報の集約が必要になる |
| 同意画面 | EC-CUBE の会員ログインを再利用 | 新しい ID 体系を作らない。二重管理を避ける |
| `/mcp` の認証 | 常に認証必須（接続トークンまたは OAuth トークン）。接続トークン未設定でも公開しない（#23） | 商品カタログも含めて未認証で読める状態を残さない。Discovery と OPTIONS だけを公開する |
| スコープ | `catalog.read` / `orders.read` / `orders.write` | 注文読み取りと書き込みを分け、段階導入できるようにする |
| クライアント登録 | CIMD 優先、DCR をフォールバック | OpenAI は CIMD を優先。DCR は Claude との互換に使う |

---

## 2. 全体像

```mermaid
sequenceDiagram
  participant U as "利用者"
  participant C as "ChatGPT / Claude"
  participant M as "店舗 MCP (/mcp)"
  participant A as "店舗 認可 (/ai-chat-assistant/oauth)"
  U->>C: 注文履歴を聞く
  C->>M: tools/call（トークンなし）
  M-->>C: 401 + _meta["mcp/www_authenticate"]
  C->>M: GET /.well-known/oauth-protected-resource
  M-->>C: authorization_servers / scopes
  C->>A: GET /authorize（PKCE, resource）
  A->>U: 会員ログイン→同意画面
  U-->>A: 同意
  A-->>C: redirect（code + iss）
  C->>A: POST /token（code + code_verifier）
  A-->>C: access_token / refresh_token
  C->>M: tools/call（Bearer）
  M-->>C: 注文履歴
```

---

## 3. エンドポイント

| Method | Path | 認可 | 応答 | 実装 |
| --- | --- | --- | --- | --- |
| GET | `/.well-known/oauth-protected-resource` | 公開 | `resource`, `authorization_servers`, `scopes_supported`, `resource_documentation` | 実装済み |
| GET | `/.well-known/oauth-protected-resource/mcp` | 公開 | 同上（RFC 9728 3.1 のパス挿入形） | 実装済み |
| GET | `/.well-known/oauth-authorization-server` | 公開 | `issuer`, `authorization_endpoint`, `token_endpoint`, `revocation_endpoint`, `registration_endpoint`, `code_challenge_methods_supported: ["S256"]`, `token_endpoint_auth_methods_supported: ["none"]`, `scopes_supported` | 実装済み |
| GET | `/ai-chat-assistant/oauth/authorize` | 会員ログイン必須 | 同意画面（Twig）またはエラーリダイレクト | 実装済み |
| POST | `/ai-chat-assistant/oauth/authorize` | 会員ログイン + CSRF | `redirect_uri?code=...&state=...` | 実装済み（`iss` は未付与 — 11.1） |
| POST | `/ai-chat-assistant/oauth/token` | クライアント認証（PKCE） | `access_token`, `token_type`, `expires_in`, `refresh_token`, `scope` | 実装済み |
| POST | `/ai-chat-assistant/oauth/register` | 公開（DCR） | `client_id`（CIMD 非対応クライアント用） | 実装済み（RFC 7591。管理画面の設定 `mcp_oauth_dcr_enabled` で無効化可） |
| POST | `/ai-chat-assistant/oauth/revoke` | クライアント | 204 | 実装済み |

パスを `/ai-chat-assistant/` 下に置くのは、EC-CUBE 本体や他プラグインのルートと衝突しないため。メタデータだけは `.well-known` に固定。

保護リソースメタデータは **2 つのパスで同じ文書を返す**。RFC 9728 3.1 はリソース識別子がパスを持つ場合にパス挿入形（`.../oauth-protected-resource/mcp`）を正規の場所とするが、ルート形しか実装しないサーバーも多く、クライアント側のフォールバック順も実装ごとに違う。両方置いておくのが最も安全。

---

## 4. データモデル

トークンは JWT ではなく **不透明文字列 + DB ハッシュ** にする。署名鍵の管理が不要で、失効が即時に効く。MCP クライアントは中身を読まないため不透明で十分。

```sql
CREATE TABLE plg_ai_chat_assistant_mcp_oauth (
  id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
  code_hash CHAR(64) DEFAULT NULL,
  code_expires_at DATETIME DEFAULT NULL,
  code_used_at DATETIME DEFAULT NULL,
  access_hash CHAR(64) DEFAULT NULL,
  access_expires_at DATETIME DEFAULT NULL,
  refresh_hash CHAR(64) DEFAULT NULL,
  refresh_expires_at DATETIME DEFAULT NULL,
  client_id VARCHAR(255) NOT NULL,
  redirect_uri VARCHAR(255) NOT NULL,
  code_challenge VARCHAR(128) DEFAULT NULL,
  code_challenge_method VARCHAR(8) DEFAULT NULL,
  scopes VARCHAR(255) NOT NULL,
  customer_id INT DEFAULT NULL,
  resource VARCHAR(255) NOT NULL,
  revoked_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY(id),
  INDEX idx_mcp_oauth_code (code_hash),
  INDEX idx_mcp_oauth_access (access_hash),
  INDEX idx_mcp_oauth_refresh (refresh_hash)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_bin` ENGINE = InnoDB;
```

初期値（変更可能にする）:

| 項目 | 値 | 根拠 |
| --- | --- | --- |
| 認可コード寿命 | 60 秒 | 仕様上の推奨。単回使用 |
| アクセストークン寿命 | 60 分 | ChatGPT は期限切れで自動再認可する |
| リフレッシュトークン寿命 | 30 日 | 毎回の同意を避ける。使用時にローテーション |
| 1 店舗あたりの有効接続数 | 20 | 監査画面で失効できる前提 |

---

## 5. セキュリティ要件（実装時のチェックリスト）

1. `code_challenge_method` は `S256` のみ許可（`plain` は拒否）。
2. `redirect_uri` は登録済みクライアントの値と**完全一致**（前方一致・ワイルドカード禁止、`#` 禁止）。
3. 認可コードは **一回限り**。使用時に `code_used_at` を立て、同じコードの再交換は拒否して**発行済みトークンも失効させる**（再利用検知）。消費は条件付き UPDATE（`WHERE code_hash = ? AND code_used_at IS NULL`）で行い、影響行数 1 のときだけ成功とする。トークンの保存と同一トランザクションにまとめ、途中失敗時はロールバックしてコードを未使用に戻す。リフレッシュのローテーションも同じく条件付き UPDATE（`WHERE refresh_hash = ? AND revoked_at IS NULL AND refresh_expires_at > ?`）で 1 行だけ更新する（#38）。
4. `resource` パラメータをトークン行に保存し、`/mcp` 側で自分の URL と一致することを確認する（他店のトークンで叩けない）。
5. `client_id` は CIMD の場合は HTTPS URL を取得して `redirect_uris` を検証。取得結果はキャッシュ（TTL 1 時間）。取得前に DNS 解決し、解決した全 IP が公開アドレスでなければ拒否（IPv4 射影 IPv6・NAT64・マルチキャスト等も拒否）し、解決 IP を cURL の `CURLOPT_RESOLVE` でピン止めする。CIMD は管理画面の設定（`mcp_oauth_cimd_enabled`、既定有効）で無効化できる（#34）。
6. 同意画面の POST は CSRF トークン必須。会員ログインはセッションで判定。
7. 失敗時は `error` / `error_description` を返し、トークンや会員情報を含めない。
8. レート制限は `/token` と `/authorize` にも適用（既存 `RateLimitService` を拡張）。認証を行わない入口（Discovery・認証失敗の試行）は IP 固定のキーを使い、未検証のトークンをキーにしない（#35）。
9. 監査は既存 `McpAudit` に記録（トークン・会員 ID は保存しない。顧客 ID はハッシュ化）。
10. スコープは要求と発行の**積**のみ許可。未知のスコープは `invalid_scope`。
11. 同意画面・エラー画面の応答には `X-Frame-Options: DENY`・`Content-Security-Policy: frame-ancestors 'none'`・`Referrer-Policy: no-referrer` を付ける（iframe に重ねた誤クリック対策。#37）。
12. 管理画面の接続トークンは AES-256-GCM（`ApiKeyEncryptor`）で暗号化して保存し、復号できない値は不一致として 401 にする（暗号文をトークンとして比較しない）。既存の平文保存トークンは後方互換で認証できる（#32）。
13. ベース URL は環境変数 `AI_CHAT_BASE_URL` → Symfony の router context → 空の順で解決し、リクエストの Host ヘッダを直接読まない（issuer / resource / `resource_metadata` / 通知メールのリンク用。#33）。ただしリクエスト時の router context は `RouterListener` が Host から埋めるため、**偽の Host 対策を確実にするには `AI_CHAT_BASE_URL` の設定か `framework.trusted_hosts` による許可 Host の固定が必要（両方推奨）**。`X-Forwarded-Proto` の直接補正はせず、TLS 終端プロキシの https 判定は `framework.trusted_proxies` / `trusted_headers` に委ねる。運用の詳細は `ADMIN_MANUAL.md` 付録D。
14. 同意画面はリダイレクト先の **origin（scheme + host + 必要ならポート）を必ず表示** し、実際に使う 1 本の redirect_uri から計算する。`client_name` は自称として扱い、コード内の組み込み既定クライアント以外（DCR 登録・CIMD）には **「未確認のアプリ」** と明示する。DCR 登録クライアントには登録日時と登録元 IP の SHA-256（先頭 12 桁だけ表示）も出す。`orders.write` を含む要求では「注文を確定できる権限」の強い注意を表示する（#29）。
15. DCR（`POST /oauth/register`）は管理画面の設定 `mcp_oauth_dcr_enabled`（既定 1 = 有効、後方互換）で無効化できる。無効時は登録せず `invalid_client_metadata` を返す。CIMD は `mcp_oauth_cimd_enabled` で別に切り替えられる。どちらを無効にしても、組み込み既定クライアントと既存の登録済みクライアントの解決は変わらない（#29 / #34）。
16. `/mcp` の POST は接続トークン未設定でも常に認証必須（fail-closed。#23）。未認証・不一致は 401（JSON-RPC `-32001`、`WWW-Authenticate` に `resource_metadata`、トークン提示時のみ `error="invalid_token"`）。`initialize` / `notifications/*` を含む全 JSON-RPC メソッドが対象。公開は `GET /.well-known/mcp.json` と `OPTIONS /mcp`（CORS preflight）だけ。認証失敗は監査ログ（`mcp.auth`）に加えて warning ログに理由コードと IP ハッシュを残し、トークン値・Authorization ヘッダ・ボディは記録しない。
17. CORS は `mcp_allowed_origins` を設定したときだけ許可リストに一致する Origin を返す（未設定なら `Access-Control-Allow-Origin` を付けない。`Vary: Origin` は常に付く）。ブラウザから直接 `/mcp` を呼ぶには許可リスト設定が必要（#23）。
18. `/api/ai-chat-assistant/*`（chat / email-reply-request / feedback / models）は訪問者向けの公開 API のまま。認証は付けず、原子的レート制限（chat は `rate_limit_per_minute` の N で session N/分・IP 2N/分、email-reply-request は session 10/時・IP 10/時、feedback は IP 60/時）と JSON ボディ 32 KiB 上限で守る（#25 / #26）。CSRF トークンは使わない（ステートレスで認証済みセッションを操作しない。#36）。

---

## 6. スコープとツールの割り当て

| ツール | 認可 | スコープ |
| --- | --- | --- |
| 商品カタログ 7 ツール（`search_products` / `get_product_detail` / `get_stock` / `get_categories` / `get_category_products` / `get_tags` / `search_by_tag`） | 認証必須（`/mcp` 全体。#23）。OAuth トークンでは `catalog.read` を要求 | `catalog.read`（`_meta.securitySchemes` も `oauth2` + `catalog.read`。#41） |
| `get_order_history` / `get_order_detail` | OAuth | `orders.read` |
| `prepare_order` / `place_order` | OAuth | `orders.write` |

`add_to_cart` は出さない（`Documents/ORDER_TOOLS_DESIGN.md` 6 章）。`get_profile`（`_meta["openai/profile"]`）は保留。

支払方法はツール引数で選ばせず、**管理者が設定した 1 件**（`Config::mcp_order_payment_id`）を使う（同書 6 章）。

宣言はツール単位（`_meta.securitySchemes`）。サーバー全体の既定値には依存しない
。

---

## 7. 失敗時の応答

MCP のツール呼び出しで認可が必要な場合の形:

```json
{
  "jsonrpc": "2.0",
  "id": 4,
  "result": {
    "content": [{ "type": "text", "text": "Authentication required: no access token provided." }],
    "_meta": {
      "mcp/www_authenticate": [
        "Bearer resource_metadata=\"https://shop.example.com/.well-known/oauth-protected-resource\", error=\"insufficient_scope\", error_description=\"Login required\""
      ]
    },
    "isError": true
  }
}
```

HTTP レベルでは `401` + `WWW-Authenticate: Bearer resource_metadata="..."`。両方揃って初めて ChatGPT の接続 UI が出る。

---

## 8. 実装の分割（PR 単位）

| PR | 内容 | 受入条件 |
| --- | --- | --- |
| 1 | メタデータ 2 本 + `securitySchemes` 宣言 | `securitySchemes` は宣言済み。メタデータ 2 本も公開済み（`/authorize` が揃ったため） |
| 2 | テーブル + リポジトリ + トークン発行 / 検証（純粋ロジック + Unit） | **完了**。SQLite の Unit 12 ケース（単回使用、PKCE、期限、リフレッシュローテーション、resource 不一致） |
| 3 | `/authorize`（GET/POST）+ 同意画面 + 会員ログイン誘導 | **コード完了**。検証ロジック Unit 20 + コントローラ分岐 Unit 10 ケース。ログイン誘導・Twig 描画・CSRF は Docker で検証する（11.3） |
| 4 | `/token`（code 交換・refresh・revoke）+ CIMD/DCR | **完了**。`/token`・`/revoke` に加え、`/register`（RFC 7591）と CIMD 取得（キャッシュ 1 時間）を実装。クライアントの正本は `McpOAuthClientRegistry::resolve()`（既定 → DCR → CIMD） |
| 5 | `/mcp` の Bearer 受理 + ツール単位の scope + ツール実装（履歴→カート→注文） | **完了**（1.3.0）。`/mcp` は静的トークンと OAuth アクセストークンの両方を受け付け、scope と `resource` を強制する。注文の読み取り 2 ツール（`orders.read`）と書き込み 2 ツール（`orders.write`）を実装。`add_to_cart` は設計判断により出さない |

各 PR は **Docker の実機確認を必須**とする。認可コード・PKCE・単回使用は Unit だけでは不十分。

---

## 9. テスト計画

- Unit: PKCE `S256` 検証、期限切れ、単回使用の再利用検知、`resource` 不一致、未知スコープ、redirect_uri 完全一致。
  - 認可画面: `Tests/Unit/Service/McpAuthorizeValidatorTest.php`（20）— `response_type` / S256 / redirect_uri 不一致・前方一致 / scope / `state` 引き回し / `resource`
  - コントローラ分岐: `Tests/Unit/Controller/McpOAuthAuthorizeControllerTest.php`（10）— 同意→コード発行→交換、拒否、改竄された hidden、未ログイン時の戻り先、429
  - メタデータ: `Tests/Unit/Controller/McpOAuthMetadataControllerTest.php`（5）、店舗オリジン: `Tests/Unit/Service/ShopContextServiceTest.php`（7）
- テンプレート: Twig 2.16（EC-CUBE 4.2 の `^2.15`）で構文コンパイルを確認済み。テーマを継承した実際の描画は Docker（11.3 C）。
- e2e（Playwright, Docker）: `e2e/mcp.spec.ts`（11 ツール、エラー・CORS・レート制限・非破壊）は実装済み。
  OAuth 注文系は `e2e/mcp-orders.spec.ts`（同意 → `/token` → Bearer `/mcp` → `prepare_order` → `place_order` → 履歴）に分離し、
  実注文を作るため明示フラグ時のみ実行する。
- 手動: MCP Inspector の Auth 設定でフローを通す。実機 ChatGPT（Pro）で接続。
- 異常系: `code_verifier` 不一致、コード再利用、期限切れコード、他店の `resource`。

---

## 10. 未決事項

1. ~~**ログイン誘導の戻り先**: EC-CUBE の `mypage_login` に `return_url` を渡せるか~~
   → **確認済み（EC-CUBE 4.2 ソース）**。`MypageController::login`（`/mypage/login`）に `return_url` の取り扱いは無い。代わりにコアの `AbstractController::setLoginTargetPath()` が flash `eccube.login.target.path` を設定し、`Mypage/login.twig` がそれを hidden `_target_path` として描画、ログイン成功後に Symfony の `DefaultAuthenticationSuccessHandler` がその URL へ遷移する。→ この仕組みを使う（11.2）。セッションが使えない場合のみ「ログイン後にこのページを開き直してください」の案内画面にする。
2. **同意画面の表示項目**: 店舗名・要求スコープ・接続元（ChatGPT / Claude）・ログイン中の会員メールを出す。文言は仮置きで法務確認待ち（`McpOAuthScopes::LABELS` と `oauth_authorize.twig`）。
3. ~~**失効 UI**: 管理画面に「接続中のアプリ」一覧を出すか~~
   → **実装済み**。設定画面に有効な接続（接続元・会員メール・scope・接続日時・有効期限）を並べ、POST で失効できる（`admin_ai_chat_assistant_oauth_revoke`）。
4. **複数店舗での共通化**: 各店舗が独自 AS を持つため、CIMD の取得先（chatgpt.com）への外向き通信が必要。WAF で塞がれる店舗向けに DCR フォールバックを残す。

---

## 11. 実装メモと未検証項目

### 11.1 今回の変更で固定した仕様

| 論点 | 決定 | 理由 |
| --- | --- | --- |
| 登録済みクライアントの正本 | `McpOAuthClientRegistry::resolve()` の 1 か所。優先順位は「コード内既定 → DCR → CIMD」 | 同一 `client_id` の解決結果はインスタンス内で 1 回だけ保持する（`/authorize` が `find()` と `isRedirectUriRegistered()` で 2 回引くため）。未登録と CIMD 失敗は `invalid_request` で**リダイレクトしない**。既定値（ChatGPT の `client_id` / `redirect_uri`）は実機未確認（12.3） |
| エラーの返し方 | `client_id` / `redirect_uri` が確定するまでは 400 の画面、それ以降は `error` + `state` を付けてリダイレクト | RFC 6749 4.1.2.1。未検証の `redirect_uri` へは絶対に遷移しない |
| PKCE の方式 | `S256` のみ（大文字小文字は既存 `McpPkce` に合わせて許容）。`code_challenge` の形式（43〜128 の unreserved）も発行前に検査 | 交換できないコードを発行しない |
| scope | 空白区切りの既知 scope のみ。空は `invalid_scope`（既定 scope を勝手に付けない） | 要求と発行の積のみ許可（5 章 10） |
| `resource` | 要求値がこの店舗の `/mcp`（末尾 `/` の差のみ許容）と一致しなければ `invalid_target`。未指定ならこの店舗の URL を保存 | 他店の URL を持つトークンを発行しない |
| `state` | 要求値をそのまま引き回す。512 文字超は反射せず `state` なしでエラー | URL への無制限の反射を避ける |
| CSRF | `_token`（`Eccube\Common\Constant::TOKEN_NAME`）を `AbstractController::isTokenValid()` で検証 | 既存の管理画面・会員画面と同じ方式 |
| 同意 POST の再検証 | hidden フィールドを信用せず GET と同じ検証を再実行 | 画面の値を改竄されても検証を通った値しか使わない |
| レート制限 | `RateLimitService` に `authorize`（60/min）、`token`・`revoke`（60/min）、`register`（10/h）。バケット幅は `WINDOW_SECONDS` で上書き | 設計 5 章 8。DCR は書き込みを伴うので長い窓にする |
| https 強制 | `ShopContextService::getBaseUrl()` で `X-Forwarded-Proto: https` を検出したら https に補正。`McpHttpController::resolveBaseUrl` の重複を削除 | `/.well-known` が http を広告するとクライアントが接続できない |
| メタデータ | `Cache-Control: public, max-age=300`。CORS は `mcp_allowed_origins` 設定時のみ許可 Origin に返す（`Vary: Origin`）。未設定ならヘッダなし | 公開情報。ブラウザベースのクライアント（MCP Inspector）は店舗が許可 Origin を設定して使う |
| メタデータの発見経路 | ルート形とパス挿入形（`/mcp`）の両方で同じ文書を返し、401 の `WWW-Authenticate` に `resource_metadata` を付ける | MCP の認可仕様は 401 通知 / パス挿入形を起点にする。どちらか一方しか無いと実クライアントが認可サーバーを見つけられない |
| `/mcp` の受け付ける資格情報 | 静的トークン（`Authorization: Bearer` / `X-MCP-Token`）**または** OAuth アクセストークン（`Authorization: Bearer` のみ）。未提示は静的トークン未設定でも 401（公開モードなし。#23） | 既存の管理用トークンを残しつつ、ChatGPT は OAuth で通す。`X-MCP-Token` は OAuth の運搬形式ではないので OAuth 検証の対象外 |
| 認証失敗の記録 | 監査ログ（`mcp.auth`）と warning ログに理由コード（`missing_token` / `invalid_token` / `rate_limited`）と IP の SHA-256 だけを残す | トークン値・Authorization ヘッダ・リクエストボディは記録しない（#23） |
| scope の割り当て | `Service/McpToolScopeMap.php` が唯一の正本。商品カタログ 7 ツールは `catalog.read`、注文読み取り 2 ツールは `orders.read`、注文書き込み 2 ツールは `orders.write`、`initialize` / `tools/list` / `notifications/*` / `ping` は有効なトークンで可、不足は 403（JSON-RPC `-32003` + `insufficient_scope`）。静的トークンは制限なし | ツールを追加したときの漏れは `McpToolScopeMapTest` が検出する |
| OAuth トークンの `resource` 束縛 | 発行時の `resource` が `<店舗>/mcp` と一致しないトークンは 401（末尾 `/` の差のみ許容、比較は `hash_equals`） | 他店の URL を持つトークンを通さない |
| `iss`（RFC 9207） | 認可応答（成功・エラーとも）に `iss=<店舗のベース URL>` を付ける | 複数の認可サーバーを扱うクライアントの mix-up 対策 |
| 監査ログ | `plg_ai_chat_assistant_mcp_audit` に `oauth.authorize.approve` / `.deny` / `oauth.authorize`（失敗）/ `oauth.token.<grant>` / `oauth.revoke` を記録。IP は SHA-256 でハッシュ化 | 既存のツール監査と同じテーブル・同じ扱いに揃える。記録失敗は応答に影響させない |
| 同意画面の「未確認」表示 | 組み込み既定クライアントだけを確認済みとし、DCR / CIMD は「未確認のアプリ」と明示。redirect_uri の origin を必ず表示し、DCR は登録日時と登録元 IP の SHA-256（先頭 12 桁）を出す | `client_name` は自称できるため、名前だけを見せると正規アプリを装える（#29）。IP は平文で保存しない |
| DCR の無効化設定 | `mcp_oauth_dcr_enabled`（既定 1 = 有効）。無効時は `invalid_client_metadata` で拒否し、登録行を作らない。CIMD は `mcp_oauth_cimd_enabled` のまま | 後方互換のため既定は有効。DCR は未認証で書き込める入口なので、店舗側で閉じられるようにする（#29） |
| 失効 UI | 設定画面に「接続中のアプリ」（接続元・会員メール・scope・接続日時・有効期限）を出し、POST で `revokeById()` | 会員が同意を撤回できないと運用できない。代理店・店舗側からの解除も同じ画面で行える |
| プラグインマイグレーションの実行 | `PluginManager::install` / `update` / `enable` から `AbstractPluginManager::migration()` を呼ぶ | EC-CUBE 4.2 のコアはプラグインの `DoctrineMigrations` を**呼ばない**。エンティティを持たないテーブル（今回の `mcp_oauth` など）は schema-update でも作られない |

未対応（今回のスコープ外）: レート制限カウンタのアトミック化。

### 11.2 ログイン誘導の実装（EC-CUBE 4.2 の実装に合わせた方式）

```text
GET /authorize（未ログイン）
  → 検証（不正ならここでエラー）
  → setLoginTargetPath('<authorize の GET URL>')
      = flash 'eccube.login.target.path' に保存
  → 302 /mypage/login
      → Mypage/login.twig が hidden name="_target_path" に描画
      → ログイン成功 → DefaultAuthenticationSuccessHandler がその URL へ遷移
  → GET /authorize（ログイン済み）→ 同意画面
```

`?return_url=` は EC-CUBE 4.2 のコアでは解釈されないため使っていない。セッションに戻り先を保存できない環境では、同意画面ではなく「ログイン後にこのページを開き直してください」とログイン／再開リンクを出す案内画面（`oauth_error.twig`）にフォールバックする。

### 11.3 実機チェックリスト

2026-12-04 に EC-CUBE 4.2（Docker、SQLite）でブラウザ（Playwright）と curl を通した。結果は下のチェックに反映している。実測のログは 12 章。

#### A. ルートと DI

- [x] `php bin/console debug:router` に OAuth の 7 ルート（authorize GET/POST、register、token、revoke、metadata 2）が出る（全体で 40 ルート、プラグイン有効化後も既存ルートは不変）
- [x] `/.well-known/oauth-protected-resource`・`.../mcp`・`/.well-known/oauth-authorization-server` が 200 で JSON を返し、`resource` / `issuer` が店舗オリジンになる
- [x] 不正トークンでの `/mcp` の 401 に `WWW-Authenticate: Bearer realm="mcp", error="invalid_token", resource_metadata="<店舗>/.well-known/oauth-protected-resource/mcp"` が付き、その URL も 200
- [ ] **実機 ChatGPT の `/authorize` に来る `client_id` / `redirect_uri` が `McpOAuthClientRegistry` の既定値と一致するか**（未確認。違えば 400 の画面で止まる）

#### B. ログイン誘導（11.2）

- [x] 未ログインで `/authorize?...` を開くと `/mypage/login` に 302
- [x] ログイン画面の HTML に `name="_target_path"` があり、値が元の `/authorize?...`（クエリ含む）
- [x] ログイン成功後に同意画面へ自動で戻る
- [x] ログイン済みで開くと同意画面がそのまま表示される

#### C. 同意画面（Twig）

- [x] 店舗名・接続元（ChatGPT）・要求 scope（表示ラベル + 説明 + `catalog.read`）・ログイン中の会員メールが表示される
- [x] 実テーマで描画エラーが出ない（**初回は 500 になった**ので `default_frame.twig` の継承をやめ、自己完結の HTML にした。12.2）
- [x] テーマのヘッダー・フッターは出ない（自己完結の画面）。導線として問題ないことを目視確認
- [ ] ブラウザの戻る／再読み込みで二重送信してもコードが 2 回発行されない（未対応。コードは単回使用なので 2 本目は交換できないが、発行自体は防いでいない）
- [ ] 別テーマでの見た目（未確認）

#### D. CSRF と拒否

- [x] 拒否ボタン → `redirect_uri?error=access_denied&state=...&iss=...`
- [x] 許可ボタン → `redirect_uri?code=...&state=...&iss=...` で、`state` が GET で渡した値と一致
- [x] `_token` 改竄で POST → 403、コード発行なし（実機）

#### E. コード交換と `/mcp`

- [x] `code` を `POST /token`（`code_verifier` 付き）で交換でき、`access_token` / `refresh_token` / `scope` が返る
- [x] 同じ `code` の再交換が `invalid_grant` になり、発行済みトークンも失効する（DB の `revoked_at` を確認）
- [x] 交換した Bearer で `/mcp` の `initialize` / `tools/list` / `tools/call` が 200
- [x] scope 不足（`orders.read` のみ同意）での `tools/call` が 403（JSON-RPC `-32003` + `insufficient_scope`）、同じトークンの `tools/list` は 200
- [ ] MCP Inspector からの接続（未確認）
- [ ] 実機 ChatGPT（Pro）のコネクター登録 → 同意 → 接続（未確認）

#### F. 異常系

- [x] 不正な Bearer → 401 `invalid_token`
- [x] 未登録 `client_id` / 未登録 `redirect_uri` → 400 の画面（リダイレクトしない。Unit で固定）
- [x] `response_type=token` / `code_challenge_method=plain` / 未知 scope → `error` 付きで `redirect_uri` へ（Unit で固定）
- [x] 他店の `resource` → `invalid_target`（Unit で固定）
- [x] `/authorize` を 60 回/分 超で 429（実機。61 回目ではなく 60 回目の要求で 429）

#### G. 管理画面

- [x] 設定画面に「接続中のアプリ」が表示され、接続元・会員メール・scope・接続日時・有効期限が出る
- [x] 解除ボタンで失効し、「接続を解除しました。」のフラッシュと空の一覧になる

---

## 12. 実機確認の記録（2026-12-04）

EC-CUBE 4.2（`Tests/Docker/dbs`）にプラグインを入れて実施した。

### 12.1 通しで確認できたこと

| 手順 | 結果 |
| --- | --- |
| `/authorize`（未ログイン） | 302 → `/mypage/login`、`_target_path` に authorize の URL |
| 会員ログイン | 同意画面へ自動復帰 |
| 同意画面 | 店舗名・ChatGPT・「商品情報の参照（catalog.read）」・会員メールを表示。テーマのヘッダー／フッターなし |
| 許可 | `code` + 一致する `state` + `iss` で `redirect_uri` へ |
| 拒否 | `error=access_denied` + `state` + `iss` |
| `/token` | 200・`Bearer`・`scope=catalog.read` |
| `/mcp` | `initialize`（protocolVersion 2025-06-18）/ `tools/list`（7 ツール）/ `tools/call get_tags` が 200 |
| コード再利用 | `invalid_grant`。発行済みトークンも失効 |
| scope 不足 | 403、`WWW-Authenticate: ... error="insufficient_scope", scope="catalog.read"` |
| 不正トークン | 401、`error="invalid_token"` + `resource_metadata` |
| 管理画面 | 一覧表示と解除が動作 |
| MCP SDK クライアント | `initialize` → `tools/list`（9 ツール、スキーマ検証通過）→ `tools/call` が成功 |
| 注文履歴（OAuth） | 会員本人の注文のみ返る。他人の注文番号は「存在しない」と同一応答 |
| CSRF 改竄 | 403・コード発行なし |
| `/authorize` レート制限 | 60 回/分で 429 |

監査ログ（`plg_ai_chat_assistant_mcp_audit`）に `oauth.authorize.approve` / `oauth.token.authorization_code`（ok / error）が記録されることを確認。

### 12.2 途中で見つけて直したこと

- **EC-CUBE 4.2 のコアはプラグインの `DoctrineMigrations` を実行しない**（`AbstractPluginManager::migration()` を用意するだけで呼び出し側が無い）。エンティティを持たない `plg_ai_chat_assistant_mcp_oauth` は `eccube:plugin:schema-update` でも作られず、**本番でも OAuth が動かない状態**だった。`PluginManager::install/update/enable` から `migration()` を呼ぶよう修正した。
- マイグレーションの DDL は **MySQL 専用だった**。`DoctrineMigrations/PlatformDdl.php` に方言差を集約し、MySQL / PostgreSQL / SQLite の 3 つで同じ結果になるようにした（`BIGSERIAL` / `INTEGER PRIMARY KEY AUTOINCREMENT` / `TIMESTAMP(0) WITH TIME ZONE` / 索引は PG・SQLite では `CREATE INDEX IF NOT EXISTS`）。MySQL で 2 テーブルが作成されること、PostgreSQL と SQLite で 10 テーブル・索引 22・UNIQUE 2 が作られ、`0` へダウングレードできることを実機で確認した。
- **同意画面が実テーマで 500 になっていた**。このルートはページ管理（`dtb_page`）に未登録のため `Page` が空になり、テーマの `meta.twig` が `Page.url` で URL を生成する際に `InvalidParameterException` を投げる。`default_frame.twig` の継承をやめ、自己完結の HTML に変更した（テーマ非依存）。
- **ツール定義の `inputSchema.properties` が配列で出力されていた**（引数の無い `get_tags` が `"properties": []`）。公式 MCP SDK のクライアントはこれを JSON Schema 違反として `tools/list` 全体を拒否する。`ProductToolDefinition::all()` で空の `properties` を `{}` に正規化した。
- 検証環境（Docker）で **Web が prod コンテナで動いていた**。`.env` が `APP_ENV=prod` で、Apache からは compose の環境変数が見えないため。`SetEnv APP_ENV dev` を入れて解決した。これはデプロイ時の `cache:warmup --env=prod` の重要性を示す（プラグイン追加後に prod キャッシュを作り直さないと、古い DI 定義で動く）。

### 12.3 未確認として残したこと

- 実機 ChatGPT（Pro）からの接続と、その際の `client_id` / `redirect_uri` の実値（公開ドキュメントの値とは一致を確認済み）
- ~~注文明細の実データでの確認~~ → **確認済み**。ブラウザで実際に購入（`PurchaseFlow` 経由）して作った注文で、明細・送料・支払方法が返ることを確認した。あわせて購入処理中（`order_no` 未採番）の受注が履歴に混ざる不具合を見つけ、マイページと同じ `incomplete_order_status_hidden` フィルタを適用して修正した
- MCP Inspector からの接続（公式 MCP SDK のクライアントでの接続・`tools/list`・`tools/call` で代替）
- 注文の書き込み系（カート投入・注文確定）。1.3.0 で `prepare_order` / `place_order` に `orders.write` を割り当て済み。設計判断（ドラフトの持ち方）は `Documents/ORDER_TOOLS_DESIGN.md` に ER 付きで整理した

---

## 13. OpenAI / ChatGPT の要件との突き合わせ（2026-12 時点の公開ドキュメント）

`developers.openai.com/plugins/build/auth` の要件を、この実装と 1 対 1 で確認した。

| 要件 | この実装 | 備考 |
| --- | --- | --- |
| `GET /.well-known/oauth-protected-resource` を公開 | 実装済み（ルート形と `.../mcp` のパス挿入形の両方） | |
| 401 の `WWW-Authenticate` からメタデータを指す | 実装済み（`resource_metadata`、トークン提示済みで無効なら `error="invalid_token"`） | |
| AS メタデータ（`issuer` / `authorization_endpoint` / `token_endpoint`） | 実装済み | |
| `code_challenge_methods_supported` に `S256` | 実装済み | 欠けると MCP クライアントは接続しない |
| `registration_endpoint`（DCR） | 実装済み（`/oauth/register`、公開クライアントのみ） | |
| `client_id_metadata_document_supported`（CIMD） | 実装済み（`true`） | |
| `token_endpoint_auth_methods_supported` | `["none"]` | PKCE のみの公開クライアント。`private_key_jwt` は未対応 |
| `authorization_response_iss_parameter_supported` | `true` | **これが true のときだけ ChatGPT は安定した redirect URI `https://chatgpt.com/connector_platform_oauth_redirect` を使う** |
| 成功・エラーすべての認可応答に `iss` | 実装済み。値はメタデータの `issuer` と同一 | 不一致だと ChatGPT は認可応答を拒否する |
| `resource` をフロー全体で引き回し、トークンに束縛 | 実装済み。要求値と自店 `/mcp` の一致を要求し、発行後に照合 | トークンは不透明文字列なので `aud` クレームは持たない。代わりに DB の `resource` 列で照合する |
| PKCE `S256` 必須 | 実装済み（`plain` は発行時点で拒否） | |
| クライアント識別（CIMD の `client_id`） | `https://chatgpt.com/oauth/client.json` を既定に登録 | OpenAI の changelog（2026-08-21）と認証ドキュメントの記載と一致 |
| ツール単位の `securitySchemes` | 実装済み（商品 7 は `oauth2` + `catalog.read`、注文読み取り 2 は `oauth2` + `orders.read`、注文書き込み 2 は `oauth2` + `orders.write`） | サーバー既定値に依存しない（#41 で商品系も実挙動に合わせた） |
| ツール単位の認可エラー（`_meta["mcp/www_authenticate"]`） | **未対応**。認証は接続時（401）に済ませ、scope 不足は HTTP 403 + `insufficient_scope` で返す | 同じ接続で scope を後から増やす導線（再同意）は ChatGPT 側で自動化されない可能性がある。注文系を有効化するときに要検討 |
| プロフィールツール（`_meta["openai/profile"]`、複数アカウント） | **未対応**（任意） | 1 店舗 1 会員の接続が前提なら必須ではない。必要になったら `get_profile` を追加する |
| mTLS / egress IP 制限 | 未使用（任意） | |

「実機 ChatGPT で未確認」の残りは、**コネクター登録時の `client_id` / `redirect_uri` の実値**だけ。どちらも上記ドキュメントの値と一致することを確認したので、差異が出る可能性は低い。

---

## 14. 注文履歴ツール（読み取り）

`orders.read` を要求する 2 ツールを追加した。書き込み系（`prepare_order` / `place_order`）は 1.3.0 で実装済み（[ORDER_TOOLS_DESIGN.md](ORDER_TOOLS_DESIGN.md)）。

| ツール | 引数 | 返すもの | scope |
| --- | --- | --- | --- |
| `get_order_history` | `limit`（既定 5 / 最大 20） | `order_no` / `order_date` / `total`（税込）/ `payment_method` / `status` / `items`（先頭 3 行の商品名と数量）/ `items_omitted` | `orders.read` |
| `get_order_detail` | `order_no` | 上記 + 明細全件（`name` / `code` / `quantity` / `total`）/ `shipping`（都道府県と住所1の先頭 20 文字）/ `payment`（入金日）/ `shipping_status`（発送日）/ `amounts`（小計・送料・手数料・値引き・合計） | `orders.read` |

**不変条件**

- 「誰の注文か」は **OAuth で認証した会員 ID だけ**で決める。`Request` 属性 `mcp_oauth_customer_id` に `McpHttpController` が設定し、`McpHttpService::handleToolsCall(..., ?int $customerId)` → `ProductToolExecutor::execute(..., ?int $customerId)` と受け渡す。**ツール引数から会員 ID を受け取る経路は作らない**（AI が他人の ID を指定できない）。
- 会員を特定できない場合（静的トークン、または会員 ID を持たない OAuth トークン）は、注文系ツールを実行せず「OAuth が必要」というエラー結果を返す。`tools/list` には常に 11 ツールを出す（`_meta.securitySchemes` が `oauth2` なので、クライアントは接続時に認可が要ると判断できる）。
- 一覧・詳細とも `['Customer' => $customerId]` を **クエリ条件**に入れる。他人の `order_no` は「存在しない」と完全に同じ応答にする。
- 個人情報は返さない: 氏名・カナ・会社名・郵便番号・住所2・電話・メール・備考。住所1も先頭 20 文字で切る。
- `OrderRepository` は nullable 注入。未注入の環境（チャット単体など）では注文ツールだけ「注文機能は未設定です」を返し、他は動く。

**既知の制約**

- EC-CUBE の `OrderItem::isProduct()` は `order_item_type_id` を厳密比較する。SQLite などの型が緩い経路では明細が落ちうるため、明細の実データ確認は MySQL 上で `PurchaseFlow` から注文を作って行うこと（今回は未実施）。
- `ChatApiController` のチャット経由では会員 ID を渡していないため、注文ツールは「OAuth が必要」を返す。チャットから注文履歴を扱うなら、チャット側でログイン会員を `execute()` に渡す設計変更が要る。


---

## 15. 商品・カテゴリの除外（#41・G11）

OpenAI のプラグインガイドライン 5.1 / 5.2（物理商品のみ・禁止品目）に対応するため、管理画面の「外部AI接続（MCP）」に次の設定を追加した。

| 設定 | 保存先 | 振る舞い |
| --- | --- | --- |
| 除外カテゴリ（複数選択・任意） | `Config::mcp_excluded_category_ids`（カンマ区切りの ID） | 選んだカテゴリ（子孫カテゴリを含む）に属する商品を、カタログ 7 ツールと注文 2 ツールの結果から除外する |
| ダウンロード商品を注文対象外（既定: 有効） | `Config::mcp_exclude_download_products`（1 = 除外、0 = 許可） | EC-CUBE の販売種別（`mtb_sale_type`）名に「ダウンロード」または「download」を含む商品を、`prepare_order` / `place_order` の対象から除外する（カタログの閲覧は許可） |

- 判定は `Service/ProductExclusionPolicy` に集約する。カタログは SQL で除外し、注文は `OrderCatalogService`（`prepare_order` / `place_order` の両方が通る）が拒否する。
- カテゴリ階層は `dtb_category.parent_category_id` をたどって子孫を展開する。
- ダウンロード商品は EC-CUBE 4 が販売種別（マスターデータ管理の `mtb_sale_type`）で通常商品と分ける運用に合わせ、販売種別名で判定する。ダウンロード商品の注文除外は既定で有効。
- 除外に失敗した場合も内部情報を返さず、注文は `Product "%s" is not available for ordering through this assistant.` を返す。
- 3 DB（SQLite / MySQL / PostgreSQL）のマイグレーションは `DoctrineMigrations/Version20261227000000.php`（`PlatformDdlTrait` 経由）。

---

## 16. 注文の紐付けと経路（channel）

MCP 経由の注文を集計できるよう、注文確定時のドラフトに受注の注文番号と経路を記録する。

| 列 | 値 | 記録タイミング |
| --- | --- | --- |
| `order_no` | 作成した受注の `dtb_order.order_no` | `place_order` 成功時の `OrderDraftRepository::markPlaced()` |
| `channel` | `mcp_direct`（MCP 直接接続）/ `mcp_gateway`（ゲートウェイ経由） | 同上 |

- 追加マイグレーションは `DoctrineMigrations/Version20261227000001.php`（`order_no VARCHAR(255)`・`channel VARCHAR(16)`・`idx_order_draft_order_no`）。
- 経路は `/mcp` のリクエストヘッダ `X-Ec-Cube-Client` で判定する。値が `gateway` なら `mcp_gateway`、未指定・未知の値なら `mcp_direct`（`Controller/McpHttpController::CLIENT_HEADER`）。ゲートウェイは店舗への `/mcp` 呼び出しすべてにこのヘッダを付ける（ゲートウェイ実装計画 §2 D14）。
- 認可の条件ではないため、ヘッダの有無でリクエストを拒否しない。
- 管理画面のレポート（`Controller/Admin/ReportController`）が `OrderDraftRepository::fetchOrderStats()` で受注と結合し、経路別の件数・売上合計（税込）・キャンセル件数を集計する。売上は確定時の提示額（`plg_ai_chat_assistant_order_draft.total`）、キャンセルは `OrderStatus::CANCEL` で判定する。

---

## 17. MCP の公開設定と規約確認

店舗が MCP を公開するかどうか（`mcp_enabled`）と、ChatGPT プラグインのガイドラインを確認したか（`mcp_terms_acknowledged`）を `plg_ai_chat_assistant_config` に持つ。

| 列 | 型・既定 | 意味 |
| --- | --- | --- |
| `mcp_enabled` | `SMALLINT DEFAULT 1 NOT NULL` | 0 のとき MCP の入口をすべて 404 にする（既定は 1 = 有効で従来と同じ） |
| `mcp_terms_acknowledged` | `SMALLINT DEFAULT 0 NOT NULL` | 1 のとき取扱商品の条件を確認済み（既定は 0 = 未確認） |

- 追加マイグレーションは `DoctrineMigrations/Version20261227000002.php`（`PlatformDdlTrait` 経由）。
- 判定は `Service/McpAvailability` に集約する。`isEnabled()` は設定行が無い・DBが読めない・未注入のときに **true**（従来の動作を変えない）、`isTermsAcknowledged()` は同じ状況で **false**（未確認側に倒す）。
- 管理画面の「外部 AI 接続（MCP）を有効にする」「当店の取扱商品が上記の条件を満たしていることを確認しました」はチェックボックスで、`DashboardController` が**チェックの有無だけ**で 1/0 を保存する（未送信を「維持」とは解釈しない）。

### 17.1 `mcp_enabled = 0` のゲート（全入口 404 `mcp_disabled`）

停止中は、入口ごとに次の応答を返す。HTTP のステータスは **404** にし、機械向けのコード `mcp_disabled` を含める。認証・認可より先に判定するので、正しいトークンを持っていても通らない。

| 入口 | コントローラ | 停止中の応答 |
| --- | --- | --- |
| `GET /.well-known/mcp.json`・`/mcp`（POST/GET/OPTIONS） | `McpHttpController` | 404 `{"error":"mcp_disabled","message":"MCP is disabled for this store."}`（no-store） |
| `GET /.well-known/oauth-protected-resource`（パス挿入形も）・`GET /.well-known/oauth-authorization-server` | `McpOAuthMetadataController` | 同上 |
| `POST /ai-chat-assistant/oauth/register` | `McpOAuthRegisterController` | 404 `{"error":"mcp_disabled","error_description":"..."}`（no-store。登録もしない） |
| `POST /ai-chat-assistant/oauth/token`・`/oauth/revoke` | `McpOAuthController` | 同上（認可コードは消費しない） |
| `GET /ai-chat-assistant/oauth/authorize`・`POST`（同意） | `McpOAuthAuthorizeController` | 404 で `oauth_error.twig`（`error: mcp_disabled`、メッセージ「この店舗では外部 AI 接続（MCP）が停止されています。」）。ログイン誘導もしない |

- メタデータを返したままにすると、クライアントは認可サーバーを見つけて認可フローに入ってしまう。停止の意思表示は各入口の 404 で行う（Discovery を含め何も広告しない）。
- 停止と再開でトークン・同意の記録は削除しない（停止中は使えないだけ）。
- `OPTIONS`（CORS preflight）も同じく 404 にする。ブラウザからの直呼びも止まる。

### 17.2 `mcp_terms_acknowledged` と Discovery の `termsAcknowledged`

- `GET /.well-known/mcp.json` のトップレベルに `termsAcknowledged`（bool）を追加した（`McpHttpService::buildWellKnownPayload()`、`McpAvailability::isTermsAcknowledged()` を読む）。
- **ゲートウェイの掲載条件**であり、`/mcp` の認証・認可の条件ではない。未確認の店舗でも自分で ChatGPT に接続して使うことはできる。
- ゲートウェイはテナント登録時に `termsAcknowledged: true` と `mcp_enabled`（入口が 404 でないこと）を確認し、満たさない店舗は掲載対象外にする（[GATEWAY_IMPLEMENTATION_PLAN.md](GATEWAY_IMPLEMENTATION_PLAN.md) §5 A・D）。
- 関連する商品側の制限は §15（除外カテゴリ・ダウンロード商品の注文除外）。
