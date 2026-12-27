# ChatGPT / Claude との接続手順（自店で試す）

AI Chat Assistant の MCP サーバー（`/mcp`）を、ChatGPT または Claude に接続して自店の商品を質問できるようにする手順。所要 5〜10 分。

- 対象: プラグイン 1.3.2 以降（ツール 11 個。注文の読み取り・書き込みは OAuth 必須）
- オーナー向けの設定・利用ガイド全体: [CHATGPT_OWNER_GUIDE.md](CHATGPT_OWNER_GUIDE.md)
- 前提: 店舗が **HTTPS** で公開されていること（自己署名証明書不可）。
  公開 URL が無い開発中は [7. 検証環境を一時公開して試す](#7-検証環境dockerを一時公開して試す) を使う
- UI の名前は変更されやすい。見つからない場合は画面内の検索で「MCP」「コネクタ」「プラグイン」を探す

---

## 0. 先に接続可否を確かめる

推奨: 先に環境変数 `AI_CHAT_BASE_URL` に店舗の正規 URL（例: `https://shop.example.com`）を設定しておく。未設定でも動くが、偽の Host ヘッダで OAuth のメタデータや通知メールのリンクが作られないよう `framework.trusted_hosts` も設定する（`ADMIN_MANUAL.md` 付録D）。

ブラウザで次を開き、`tools` が 11 件返ればサーバー側は準備できている（`transport.url` が公開 URL になっていることも確認する）。

```text
https://<店舗ドメイン>/.well-known/mcp.json
```

開けない・404 の場合は先に [トラブルシューティング](#4-うまくいかないとき) を見る。

---

## 1. ChatGPT に接続する

### 1.1 必要なもの

- ChatGPT の **Plus / Pro / Business / Enterprise / Edu**（無料プランは不可）
- Business / Enterprise / Edu の場合: 管理者がワークスペース設定で「MCP を使ったプラグイン作成」を許可していること

### 1.2 手順

1. ChatGPT（Web）にログインする
2. 設定 → **アプリとコネクター**（または「コネクター」）→ 下部の **詳細設定** を開く
3. **開発者モード** を ON にする（警告が出たら内容を確認して続行）
4. **プラグイン**（旧「コネクター」）→ **＋** → **カスタム MCP サーバーを追加**
5. 入力する
   - 名前: 店舗名（例: ○○商店 AI アシスタント）
   - 説明: 任意（例: 「商品検索・注文履歴」）
   - サーバー URL: `https://<店舗ドメイン>/mcp`
   - 認証: 空欄のままでよい。初回接続時にサーバーの OAuth（`401` と
     `WWW-Authenticate`）を見つけて、**会員ログイン → 同意**へ自動で進む。
     ChatGPT は独自ヘッダを送れないため、管理画面で接続トークンを設定
     していても ChatGPT では OAuth が使われる
6. リスク警告を確認して **作成** し、そのプラグインを **インストール** する
7. 認証を求められたら店舗の会員でログインし、同意画面で許可する
   （表示は公開するスコープ = `catalog.read` / `orders.read` / `orders.write`）
8. 会話入力欄で `@` を押し、作成したプラグインを選んでから質問する

### 1.3 動作確認の例

```text
この店の初心者向けの商品を探して
```

```text
一番安いのはどれ？在庫はある？
```

---

## 2. Claude に接続する

1. Claude（Web / Desktop）にログインする
2. 設定 → **コネクター** → **カスタムコネクターを追加**
3. 名前と URL（`https://<店舗ドメイン>/mcp`）を入力して接続する
4. 会話でツールを使うよう依頼する

---

## 3. 接続後に見えるはずのもの

| 項目 | 期待値 |
| --- | --- |
| ツール数 | 11 |
| ツール名 | 商品カタログ 7: `search_products` / `get_product_detail` / `get_stock` / `get_categories` / `get_category_products` / `get_tags` / `search_by_tag`。注文 4: `get_order_history` / `get_order_detail` / `prepare_order` / `place_order` |
| 認可宣言 | 11 ツールすべて `_meta.securitySchemes` が `oauth2`。商品カタログ 7 は `catalog.read`、注文履歴 2 は `orders.read`、注文 2 は `orders.write`（`/mcp` は常に認証必須） |
| 安全注釈 | 商品カタログ 7 ツールは読み取り専用（`readOnlyHint: true`）。`prepare_order` は `readOnlyHint: false`、`place_order` は `destructiveHint: true` + `oauth2/orders.write` |
| 価格 | 税抜表示 |
| 商品 URL | 店舗の商品詳細ページの絶対 URL |

---

## 4. うまくいかないとき

| 症状 | 原因の候補 | 対処 |
| --- | --- | --- |
| 「接続できません」 | 店舗が HTTP / ベーシック認証 / WAF で保護されている | HTTPS で公開し、`/mcp` と `/.well-known/mcp.json` を認証不要で通す |
| 404 | EC-CUBE のルーティングに載っていない | プラグインを有効化し、キャッシュを削除する |
| 接続できるが「ツールが利用可能になっていない」 | OpenAI（ChatGPT）の MCP クライアントは JSON-RPC を `Content-Type: application/octet-stream` で送るため、古い版では `POST /mcp` が 415 を返し `tools/list` を取れない | 1.3.2 以降に更新する（`application/octet-stream` を JSON として受け付ける） |
| 接続できるがツールが出ない | プロトコルバージョンの不一致 | 1.1.3 以降に更新する（要求値の交渉に対応） |
| 429 が頻発する | レート制限は未認証は IP 単位、OAuth は会員単位（既定 120 req/min、`get_stock` 60、`prepare_order` 20、`place_order` 5） | 利用が少ない店舗では通常起きない。頻発する場合は共有 IP の範囲（プロキシ設定）や同一会員の連打を確認する |
| 商品 URL が `https://www.example.com/...` になる、OAuth のメタデータが偽のホストを指す | 店舗の URL が正しく取得できていない | 環境変数 `AI_CHAT_BASE_URL` に正規 URL（例: `https://shop.example.com`）を設定する（未設定時は Symfony の router context を使う。リクエストの Host ヘッダは使わない）。あわせて `framework.trusted_proxies` を設定する（`Documents/LOCAL_VERIFICATION.md` のプロキシ節） |
| 価格が税込で案内される | EC-CUBE の `price02` は税抜保存 | 仕様。ツール説明にも税抜と明記済み |

---

## 5. セキュリティ上の注意

- 商品カタログは **読み取り専用**。注文の読み書きは OAuth で会員を認証した場合のみで、会員本人の注文に限られる（`prepare_order` / `place_order` は管理者が支払方法を設定した場合のみ有効）。
- エンドポイントは公開されている。誰でも店舗の商品カタログを読める状態になる（店頭に並んでいる情報と同じ）。
- 接続はいつでも解除できる。解除後は相手側からツールは見えない。
- 注文機能は認証（OAuth）が必須。詳細は [MCP OAuth 実装設計](MCP_OAUTH_DESIGN.md) と [注文ツール設計](ORDER_TOOLS_DESIGN.md)。

### 接続トークンを設定する

管理画面の「外部AI接続（MCP）」の **接続トークン** 欄の横にある **「トークンを生成」** を押すと、
32 文字のランダムなトークン（`bin2hex(random_bytes(16))` 相当）が入力欄に作られる。

- 生成しただけでは保存されない。値をコピーしてクライアントに設定し、画面の **「保存する」** を押すまで DB は変わらない
- 32 文字未満のトークンは保存できない（生成ボタンの出力は 32 文字）
- 設定済みのときはマスク表示（`設定済み (••••xxxx)`）になり、新しいトークンを入力しない限り変更されない
- 空欄のまま保存しても既存のトークンは消えない。削除するときは「トークンを削除する（無認証に戻す）」にチェックして保存する（削除しても `/mcp` は公開されず、認証必須のまま）

### 接続を絞りたい場合

管理画面の「外部AI接続（MCP）」で接続トークンと CORS 許可オリジンを設定できる。ただし:

- **ChatGPT / Claude は独自ヘッダ（`X-MCP-Token`）や API キーを送れない**。代わりに OAuth で接続する（接続トークンの有無に関わらず、未認証のリクエストは 401 になり、401 → 認可サーバー発見 → 会員の同意、の順で自動的に進む）。
- CORS 許可オリジンは、ブラウザから直接 `/mcp` を呼ぶ場合だけ必要。未設定のあいだは `Access-Control-Allow-Origin` を返さないため、ブラウザからの直呼びはできません。ChatGPT / Claude はサーバー間通信なので影響を受けません。
- ブラウザで `/.well-known/mcp.json` を開く確認は使えない（Discovery は公開のままだが、`tools/list` は常に認証必須）。代わりに:

```bash
curl -s -X POST https://<店舗ドメイン>/mcp \
  -H 'Content-Type: application/json' \
  -H "Authorization: Bearer <token>" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

### OAuth の同意画面とアプリ登録の制限

- 同意画面には **認可コードの送り先（リダイレクト先の origin = scheme + host + 必要ならポート）** が必ず表示されます。
- `client_name` はアプリの自称です。組み込みの既定クライアント（ChatGPT など）以外は **「未確認のアプリ」** と表示され、動的登録（DCR）のアプリは登録日時と登録元 IP ハッシュ（先頭 12 桁）も表示されます。
- **注文を確定できる権限（`orders.write`）** を要求するアプリでは、同意画面に注意が強く表示されます。身に覚えのないアプリには許可しないでください。
- 新しいアプリの登録（DCR）と CIMD は、管理画面の「外部AI接続（MCP）」で独立して無効にできます（既定はどちらも有効）。無効にしても、組み込み既定クライアントと登録済みアプリの接続はそのまま使えます。

### 接続トークンと OAuth の使い分け

`/mcp` は次のどちらでも受け付けます（接続トークンが未設定なら OAuth のアクセストークンのみ。未認証は常に 401）。

- 管理画面で設定したトークン（`Authorization: Bearer <token>` または `X-MCP-Token: <token>`）— 社内ツール・ブラウザ・ローカルエージェント向け
- この店舗の OAuth で発行されたアクセストークン（`Authorization: Bearer <access_token>`）— ChatGPT / Claude 向け

ChatGPT / Claude は 401 を受けると `WWW-Authenticate` の `resource_metadata` から認可サーバーを見つけ、会員ログイン → 同意 → トークン発行まで自動で進む。発行されたトークンには発行時の `resource`（この店舗の `/mcp`）が束縛され、scope はツールごとに検査される（商品系は `catalog.read`）。

そのため、**接続トークンを設定しても ChatGPT からは引き続き接続できる**（お客様が同意した場合のみ）。接続を完全に止めたい場合は、トークンを設定した上で ChatGPT 側のコネクタを削除するか、管理画面の「接続中のアプリ」から個別に解除する。

**接続トークンを未設定にしても `/mcp` は公開されません**（常に認証が必要。未認証の呼び出しは静的トークンも OAuth アクセストークンも持たないため 401）。商品カタログを読むにも、接続トークンを付けるか OAuth で会員同意する必要があります。`GET /.well-known/mcp.json`（Discovery）と `OPTIONS /mcp` だけは認証なしで応答します。

---

## 6. 解除方法

- ChatGPT: 設定 → アプリとコネクター → 対象のプラグイン → 削除
- Claude: 設定 → コネクター → 対象のコネクター → 切断

---

## 7. 検証環境（Docker）を一時公開して試す

`localhost` や LAN のアドレスは ChatGPT（OpenAI 側のサーバー）からは届かない。
開発中の検証ショップをインターネットへ一時的に出して試す場合は、
`cloudflared`（アカウント不要）か `ngrok` を使う。所要 2〜3 分。

```bash
# 検証ショップ（例: docker compose で 8088 に出しているもの）を公開する
cloudflared tunnel --url http://localhost:8088 --no-autoupdate
# 出力された https://xxxx.trycloudflare.com が公開 URL
```

1. 出た URL で次を開き、`transport.url` が公開 URL になっていることを
   確認する（`https://<tunnel>/.well-known/mcp.json`）
2. **検証ショップの `.env` に `TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR` を追加する**
   （EC-CUBE 4.2 は `index.php` がこの環境変数を見て `X-Forwarded-Proto` を信頼する）。
   未設定だと EC-CUBE が `http://` のフォーム action を出力し、ブラウザが
   「安全でないフォーム」として会員ログインの送信を止める（**ログインできない**）。
   `Tests/Docker/dbs/docker-compose.dbs.yml` の生成 `.env` には入っているが、
   既存のコンテナでは自分で追記してキャッシュを消す:
   ```bash
   docker exec <container> bash -lc 'echo "TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR" >> /var/www/html/.env'
   docker exec <container> bash -lc 'cd /var/www/html && APP_ENV=prod APP_DEBUG=0 php bin/console cache:clear --no-warmup --env=prod'
   ```
3. ChatGPT に **`https://<tunnel>/mcp`** をサーバー URL として登録する
   （手順は [1.2](#12-手順) と同じ）
4. 同意画面で検証ショップの会員（例: `shopper@example.com`）でログインして許可する
5. `@` で呼び出して、商品検索 → 注文履歴 →（支払方法を設定していれば）注文の下見を試す

### 注意（検証ショップ専用）

- トンネルを開いている間は、**検証ショップ全体（管理画面・会員登録・
  OAuth の同意画面・`/register`）がインターネットから到達可能**になる。
  管理パスワードが既定のままなら、検証用の使い捨て環境以外で開かない。
- `trycloudflare.com` の URL は**毎回変わる**。cloudflared を再起動した
  ら、ChatGPT のコネクタの URL も付け替える。
- アカウント無しの quick tunnel は稼働保証なし。本番の接続確認には使わない
  （本番は店舗の HTTPS URL をそのまま登録する）。
- 公開 URL は店舗の URL 解決（`ShopContextService::getBaseUrl`）にも使われる。
  `/.well-known/mcp.json` や認可サーバーメタデータに載る URL が公開 URL に
  なっていれば正しく設定できている。
- 終わったら cloudflared を `Ctrl-C` で止める（トンネルが閉じれば公開は終わる）。
