# MCP OAuth 実装設計（認可サーバーをプラグイン内に置く）

注文系ツール（会員固有の読み書き）を追加するための認可基盤。ChatGPT / Claude は「独自 API キー」を送れないため、会員の識別は OAuth 2.1 でしか実現できない。

- 前提: [ChatGPT プラグイン登録計画](CHATGPT_PLUGIN_PLAN.md) 第 7 章、[接続手順](CHATGPT_CONNECT.md)
- ステータス: **PR 2 完了、PR 3 の `/authorize`（GET/POST）・同意画面・ログイン誘導・`/token`・`/revoke` まで実装済み**。メタデータ 2 本も `/authorize` が揃ったため公開した。残りは CIMD/DCR（PR 4）と実クライアント接続の確認
- 検証: Unit 381（うち OAuth 関連 66）/ Integration 34 / MySQL 8 での実 DB スモーク 8 ケース。**実カーネルが要る項目（ログイン誘導・同意画面の描画・CSRF・実 ChatGPT 接続）は未検証** — 11.3 のチェックリストで Docker 検証する

---

## 1. 決定事項

| 項目 | 決定 | 理由 |
| --- | --- | --- |
| 認可サーバーの設置場所 | **各店舗の EC-CUBE（プラグイン内）** | 会員 ID は店舗 DB にしか存在しない。中央集約には会員情報の集約が必要になる |
| 同意画面 | EC-CUBE の会員ログインを再利用 | 新しい ID 体系を作らない。二重管理を避ける |
| 既存の公開ツール | 無認証のまま（`noauth`） | 商品カタログは店頭と同じ公開情報。auth を要求すると既存接続が壊れる |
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
| GET | `/.well-known/oauth-authorization-server` | 公開 | `issuer`, `authorization_endpoint`, `token_endpoint`, `revocation_endpoint`, `code_challenge_methods_supported: ["S256"]`, `token_endpoint_auth_methods_supported: ["none"]`, `scopes_supported` | 実装済み（`registration_endpoint` は DCR 実装後に追加） |
| GET | `/ai-chat-assistant/oauth/authorize` | 会員ログイン必須 | 同意画面（Twig）またはエラーリダイレクト | 実装済み |
| POST | `/ai-chat-assistant/oauth/authorize` | 会員ログイン + CSRF | `redirect_uri?code=...&state=...` | 実装済み（`iss` は未付与 — 11.1） |
| POST | `/ai-chat-assistant/oauth/token` | クライアント認証（PKCE） | `access_token`, `token_type`, `expires_in`, `refresh_token`, `scope` | 実装済み |
| POST | `/ai-chat-assistant/oauth/register` | 公開（DCR） | `client_id`（CIMD 非対応クライアント用） | **未実装**（PR 4） |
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
3. 認可コードは **一回限り**。使用時に `code_used_at` を立て、同じコードの再交換は拒否して**発行済みトークンも失効させる**（再利用検知）。
4. `resource` パラメータをトークン行に保存し、`/mcp` 側で自分の URL と一致することを確認する（他店のトークンで叩けない）。
5. `client_id` は CIMD の場合は HTTPS URL を取得して `redirect_uris` を検証。取得結果はキャッシュ（TTL 1 時間）。
6. 同意画面の POST は CSRF トークン必須。会員ログインはセッションで判定。
7. 失敗時は `error` / `error_description` を返し、トークンや会員情報を含めない。
8. レート制限は `/token` と `/authorize` にも適用（既存 `RateLimitService` を拡張）。
9. 監査は既存 `McpAudit` に記録（トークン・会員 ID は保存しない。顧客 ID はハッシュ化）。
10. スコープは要求と発行の**積**のみ許可。未知のスコープは `invalid_scope`。

---

## 6. スコープとツールの割り当て

| ツール | 認可 | スコープ |
| --- | --- | --- |
| 既存 7 ツール（商品・在庫） | 無認証 | — （`_meta.securitySchemes: [{type: noauth}]` として宣言済み） |
| `get_my_orders` / `get_order_detail`（新規） | OAuth | `orders.read` |
| `add_to_cart`（新規） | OAuth | `orders.write` |
| `place_order`（新規） | OAuth | `orders.write` |
| `get_profile`（新規, `_meta["openai/profile"]: true`） | OAuth | `orders.read` |

宣言はツール単位（`_meta.securitySchemes`）。サーバー全体の既定値には依存しない。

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
| 4 | `/token`（code 交換・refresh・revoke）+ CIMD/DCR | `/token`・`/revoke` は完了。CIMD / DCR は未実装で、登録済みクライアントは暫定のコード内定義（11.3） |
| 5 | ツール実装（履歴→カート→注文）と `securitySchemes` 更新 | 実機 ChatGPT で履歴照会、次にカート投入 |

各 PR は **Docker の実機確認を必須**とする。認可コード・PKCE・単回使用は Unit だけでは不十分。

---

## 9. テスト計画

- Unit: PKCE `S256` 検証、期限切れ、単回使用の再利用検知、`resource` 不一致、未知スコープ、redirect_uri 完全一致。
  - 認可画面: `Tests/Unit/Service/McpAuthorizeValidatorTest.php`（20）— `response_type` / S256 / redirect_uri 不一致・前方一致 / scope / `state` 引き回し / `resource`
  - コントローラ分岐: `Tests/Unit/Controller/McpOAuthAuthorizeControllerTest.php`（10）— 同意→コード発行→交換、拒否、改竄された hidden、未ログイン時の戻り先、429
  - メタデータ: `Tests/Unit/Controller/McpOAuthMetadataControllerTest.php`（5）、店舗オリジン: `Tests/Unit/Service/ShopContextServiceTest.php`（7）
- テンプレート: Twig 2.16（EC-CUBE 4.2 の `^2.15`）で構文コンパイルを確認済み。テーマを継承した実際の描画は Docker（11.3 C）。
- e2e（Playwright, Docker）: `/authorize` 未ログイン → ログイン誘導、同意 → コード、`/token` → アクセストークン、`/mcp` に Bearer で `tools/list`。**未実装**（11.3）。
- 手動: MCP Inspector の Auth 設定でフローを通す。実機 ChatGPT（Pro）で接続。
- 異常系: `code_verifier` 不一致、コード再利用、期限切れコード、他店の `resource`。

---

## 10. 未決事項

1. ~~**ログイン誘導の戻り先**: EC-CUBE の `mypage_login` に `return_url` を渡せるか~~
   → **確認済み（EC-CUBE 4.2 ソース）**。`MypageController::login`（`/mypage/login`）に `return_url` の取り扱いは無い。代わりにコアの `AbstractController::setLoginTargetPath()` が flash `eccube.login.target.path` を設定し、`Mypage/login.twig` がそれを hidden `_target_path` として描画、ログイン成功後に Symfony の `DefaultAuthenticationSuccessHandler` がその URL へ遷移する。→ この仕組みを使う（11.2）。セッションが使えない場合のみ「ログイン後にこのページを開き直してください」の案内画面にする。
2. **同意画面の表示項目**: 店舗名・要求スコープ・接続元（ChatGPT / Claude）・ログイン中の会員メールを出す。文言は仮置きで法務確認待ち（`McpOAuthScopes::LABELS` と `oauth_authorize.twig`）。
3. **失効 UI**: 管理画面に「接続中のアプリ」一覧を出すか（推奨: 出す）。未実装。
4. **複数店舗での共通化**: 各店舗が独自 AS を持つため、CIMD の取得先（chatgpt.com）への外向き通信が必要。WAF で塞がれる店舗向けに DCR フォールバックを残す。

---

## 11. 実装メモと未検証項目

### 11.1 今回の変更で固定した仕様

| 論点 | 決定 | 理由 |
| --- | --- | --- |
| 登録済みクライアントの正本 | コード内定義（`McpOAuthClientRegistry`）。ChatGPT の CIMD `client_id` と `redirect_uri` のみ | CIMD/DCR（PR 4）までの暫定。未登録の `client_id` は `invalid_request` で**リダイレクトしない**。コンストラクタで差し替え可能。**この 2 つの値は実機の ChatGPT で未確認**（11.3 A）で、違っていれば接続は 400 で止まる。差分が出たらこの定数を直す |
| エラーの返し方 | `client_id` / `redirect_uri` が確定するまでは 400 の画面、それ以降は `error` + `state` を付けてリダイレクト | RFC 6749 4.1.2.1。未検証の `redirect_uri` へは絶対に遷移しない |
| PKCE の方式 | `S256` のみ（大文字小文字は既存 `McpPkce` に合わせて許容）。`code_challenge` の形式（43〜128 の unreserved）も発行前に検査 | 交換できないコードを発行しない |
| scope | 空白区切りの既知 scope のみ。空は `invalid_scope`（既定 scope を勝手に付けない） | 要求と発行の積のみ許可（5 章 10） |
| `resource` | 要求値がこの店舗の `/mcp`（末尾 `/` の差のみ許容）と一致しなければ `invalid_target`。未指定ならこの店舗の URL を保存 | 他店の URL を持つトークンを発行しない |
| `state` | 要求値をそのまま引き回す。512 文字超は反射せず `state` なしでエラー | URL への無制限の反射を避ける |
| CSRF | `_token`（`Eccube\Common\Constant::TOKEN_NAME`）を `AbstractController::isTokenValid()` で検証 | 既存の管理画面・会員画面と同じ方式 |
| 同意 POST の再検証 | hidden フィールドを信用せず GET と同じ検証を再実行 | 画面の値を改竄されても検証を通った値しか使わない |
| レート制限 | `RateLimitService` に `authorize`（60/min/IP）を追加 | 設計 5 章 8 |
| https 強制 | `ShopContextService::getBaseUrl()` で `X-Forwarded-Proto: https` を検出したら https に補正。`McpHttpController::resolveBaseUrl` の重複を削除 | `/.well-known` が http を広告するとクライアントが接続できない |
| メタデータ | `Cache-Control: public, max-age=300`、`Access-Control-Allow-Origin: *` | 公開情報。ブラウザベースのクライアント（MCP Inspector）が取得できるようにする |
| メタデータの発見経路 | ルート形とパス挿入形（`/mcp`）の両方で同じ文書を返し、401 の `WWW-Authenticate` に `resource_metadata` を付ける | MCP の認可仕様は 401 通知 / パス挿入形を起点にする。どちらか一方しか無いと実クライアントが認可サーバーを見つけられない |

未対応（今回のスコープ外）: `iss` パラメータの付与、CIMD/DCR、監査ログ（`McpAudit`）、`/mcp` 側での `resource` 照合、`/token` のレート制限。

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

### 11.3 未検証（Docker 実機でのみ確認できる項目）

Unit / Integration で見ているのは検証ロジックと静的配線まで。以下は**未検証**で、Docker での確認が必須。

#### A. ルートと DI

- [ ] `php bin/console debug:router | grep -E "mcp_oauth|well-known"` に 6 ルート（authorize GET/POST、metadata 2、token、revoke）が出る
- [ ] プラグイン有効化後も既存ルート（管理画面・API・`/mcp`）が変わらない
- [ ] `/.well-known/oauth-protected-resource`、`/.well-known/oauth-protected-resource/mcp`、`/.well-known/oauth-authorization-server` が 200 で JSON を返し、`issuer` / `resource` が `https://<店舗>` になる（TLS 終端プロキシ配下でも http にならない）
- [ ] トークン設定時の `/mcp` の 401 に `WWW-Authenticate: Bearer realm="mcp", resource_metadata="https://<店舗>/.well-known/oauth-protected-resource/mcp"` が付き、その URL が実際に 200 を返す
- [ ] **実機 ChatGPT の `/authorize` に来る `client_id` と `redirect_uri` を記録し、`McpOAuthClientRegistry::DEFAULT_CLIENTS` と一致するか確認する**（値が違うと 400 の画面で止まる）

#### B. ログイン誘導（11.2）

- [ ] 未ログインで `/ai-chat-assistant/oauth/authorize?...`（正しい `client_id` / `redirect_uri` / PKCE）を開くと `/mypage/login` に遷移する
- [ ] ログイン画面の HTML に `name="_target_path"` があり、値が元の `/authorize?...` になっている
- [ ] ログイン成功後に同意画面へ**自動で戻る**（戻らない場合はセッション設定を確認し、11.2 のフォールバック画面が出ることを確認）
- [ ] ログイン済みで開くと同意画面がそのまま表示される

#### C. 同意画面（Twig）

- [ ] 店舗名・接続元（ChatGPT）・要求 scope（`orders.read` など）が表示される
- [ ] Twig 2.15 で描画エラーが出ない（アロー関数・`|reduce` を使っていないことの実機確認）
- [ ] ページ管理（`dtb_page`）に未登録のルートなので `Layout` が空になり、テーマのヘッダー・フッターは出ない（TwigInitializeListener の仕様）。本文は `ec-role` 等の標準クラスで表示されることを確認し、必要ならページ管理への追加を別途検討する
- [ ] テーマ（`default_frame.twig`）を継承して崩れがない。別テーマでも致命的に崩れない
- [ ] ブラウザの戻る／再読み込みで二重送信しても、コードが 2 回発行されない（同意画面の再表示）

#### D. CSRF と拒否

- [ ] `_token` を書き換えて POST → EC-CUBE のエラー画面（403 相当）になり、コードが発行されない
- [ ] 拒否ボタン → `redirect_uri?error=access_denied&state=...` に遷移する
- [ ] 許可ボタン → `redirect_uri?code=...&state=...` に遷移し、`state` が GET で渡した値と一致する

#### E. コード交換と `/mcp`

- [ ] 取得した `code` を `POST /ai-chat-assistant/oauth/token`（`code_verifier` 付き）で交換でき、`access_token` が返る
- [ ] 同じ `code` の再交換が `invalid_grant` になり、発行済みトークンも失効する
- [ ] `GET /.well-known/oauth-protected-resource` の `resource` を使って MCP Inspector から接続できる
- [ ] 実機 ChatGPT（Pro）でコネクター登録 → 同意 → 接続まで通る

#### F. 異常系

- [ ] 未登録 `client_id` / 未登録 `redirect_uri` → 400 の画面（リダイレクトしない）
- [ ] `response_type=token`、`code_challenge_method=plain`、未知 scope → それぞれの `error` 付きで `redirect_uri` に戻る
- [ ] 他店の `resource` → `invalid_target` で戻る
- [ ] `/authorize` を 61 回/分 超で開くと 429 の画面
