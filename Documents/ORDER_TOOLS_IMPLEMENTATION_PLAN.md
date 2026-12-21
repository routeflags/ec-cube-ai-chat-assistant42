# 注文書き込みツール（`orders.write`）実装計画

作成日: 2026-12-05 / 対象: main `f77458b`（1.2.0）

## 0. この文書の位置づけ

- **設計判断の正本は `Documents/ORDER_TOOLS_DESIGN.md`**（案 C = 2 段階 + 専用ドラフトテーブル、
  1 配送のみ、ポイント 0 固定、値引きなし、`add_to_cart` を出さない）。本書はその決定を
  変更せず、**Bdd のタスク・受け入れ条件・検証手順**に落とすための文書である。
- 実装中に出た「設計書に書かれていない小さな判断」は §5 に追記し、親の判断待ちと
  「こちらで決めた」を分けて残す。

---

## 1. 着手時点の実測（推測ではなく実行結果）

| 項目 | 実測 | 確認方法 |
| --- | --- | --- |
| Unit | 541 tests / 1699 assertions OK | `php vendor/bin/phpunit Tests/Unit` |
| Integration | 40 tests / 269 assertions OK | `php vendor/bin/phpunit Tests/Integration` |
| `make verify` | 5 チェック緑（route 40 >= 28） | `./bin/verify-plugin.sh` |
| PHPCS | **243 errors / 14 files**（うち 231 は `Tests/Stubs`、残り 2 件は `bin/bump-version.php` と `McpOAuthAuthorizeControllerTest.php`） | `php vendor/bin/phpcs --standard=phpcs.xml.dist --report=summary` |
| PHPMD | 既存違反あり（例: `ProductToolExecutor` クラス複雑度 66 > 65、`PageContextService::parse` 循環 12） | `php vendor/bin/phpmd Service,Repository,Entity,Controller text phpmd.xml` |
| e2e | **既に 9 tools**（`T-01`/`T-03` が `body.tools.length === 9`）。「7 ツールのまま」は古い前提。残作業は OAuth 注文系 spec のみ | `grep -n "toBe(9)" e2e/mcp.spec.ts` |
| Matrix | ホストに `mysqladmin` / `pg_isready` が無く、MySQL / PG は skip（SQLite のみ実行） | `which mysqladmin psql pg_isready` → 空 / `brew services list` → 該当なし |
| 検証コンテナ | `eccube-verify-dbs-eccube-{sqlite,mysql,pg}-1` 稼働、8088/8089/8090 いずれも 200。マウント元は**親 worktree の `Tests/Docker/dbs/{sqlite,mysql,pg}`** | `docker inspect` |
| テスト実行環境 | 自 worktree に `vendor/` が無い。親 worktree の `vendor` をコピー + `composer dump-autoload` で 541/40 が再現できた（§6） | 実行結果 |
| PHP | 8.2.33（ホスト） / コンテナは php:8.1 | `php -v` / `docker exec ... php -v` |

EC-CUBE コア（4.2 / Symfony 5.4）側の前提も実コードで確認した:

- `Eccube\Service\PurchaseFlow\PurchaseFlow::validate()/commit()`。`calculateAll()` が
  subtotal / total / tax / charge / delivery_fee を再計算する（`src/Eccube/Service/PurchaseFlow/PurchaseFlow.php`）。
- `shopping` フローの登録内容（`app/config/eccube/packages/purchaseflow.yaml`）:
  itemValidators = Delivery/ProductStatus/PriceChange/ClassCategory、
  holderValidators = StockMultiple/SaleLimitMultiple/EmptyItems、
  holderPreprocessors = Tax / **OrderNoProcessor** / DeliveryFee / DeliveryFeeFreeByShipping / PaymentCharge / Tax、
  postValidators = PointRate/AddPoint/Payment/PaymentTotalLimit/PaymentTotalNegative/PaymentChargeChange/DeliveryFeeChange/TaxRateChange、
  purchase = PreOrderId/Point/StockReduce/CustomerPurchaseInfo/OrderUpdate。
- `OrderNoProcessor` は **`$Order->getId()` が null だと何もしない** → 確定時は「一度 persist して id を採番 → validate → commit」の順が必須。
- `Payment` は `method_class` / `visible` / `charge` を持つ。`Eccube\Service\Payment\Method\Cash` が銀行振込・代引の実装クラス。
- `Customer` は `name01/name02/addr01/addr02/phone_number/Pref` を持つ（既定届け先の判定に使う）。
- `ProductClass` は `stock/stock_unlimited/sale_limit/price02` を持つ。

---

## 2. スコープ

| 優先 | 内容 | 状態 |
| --- | --- | --- |
| P0 | `prepare_order` / `place_order`（`orders.write`）+ ドラフト 2 テーブル + テスト | 本計画の主対象 |
| P1 | `make verify` に PHPCS 組込み、Matrix 追加、CI は**親の承認待ち** | 実施（CI 以外） |
| P2 | ドキュメント整合（5 本） | 実施 |
| P3 | `.env` 自動用意、`make package`、実機 ChatGPT は不可 | 一部実施 |

非スコープ（設計書 §6 で確定済み・触らない）: 複数配送、ポイント利用、クーポン/値引き、`add_to_cart`、
会員 ID のツール引数受け取り、外部 HTTPS 公開に依存する実機 ChatGPT 接続。

---

## 3. BDD タスク一覧

記法: **Given**（前提） / **When**（操作） / **Then**（期待する振る舞い）。
「対象」は触るファイル。

### T-01 ドラフトテーブル 2 つとマイグレーション

- **Given** 3 DB（MySQL / PostgreSQL / SQLite）のいずれかで未適用のプラグイン
- **When** `bin/console doctrine:migrations:migrate` を流す
- **Then** 2 テーブルが同じ意味のスキーマで作られ、`down` で両方消える

| テーブル | 列 | 制約 |
| --- | --- | --- |
| `plg_ai_chat_assistant_order_draft` | `id`, `customer_id`, `token_hash`(64), `payment_id`(管理者設定の支払方法), `pref_id`, `addr01`(255), `addr02`(255), `subtotal`, `delivery_fee_total`, `charge`, `tax`, `total`, `expires_at`, `status`(smallint), `create_date`, `update_date` | UNIQUE(`token_hash`), INDEX(`customer_id`) |
| `plg_ai_chat_assistant_order_draft_item` | `id`, `draft_id`, `product_class_id`, `quantity`, `unit_price` | INDEX(`draft_id`) |

- 期待する振る舞い
  - DDL は `DoctrineMigrations/PlatformDdl.php` の既存 API（`createTable` / `unsignedInt` / `datetime` / `dropTable`）だけを使い、DB 分岐を書かない。
  - **設計書 §4 の ER に対する追加列は `charge` と `tax` の 2 つ**。理由: 提示額と確定額の一致検証（`place_order` 手順 4）で `total` だけを見ると、手数料や税の内訳が変わったケースを「一致」と誤判定するため。設計書側にも同じ理由を 1 行追記する。
  - 氏名・電話番号はドラフトに持たない（確定時に `Customer` から取る）。個人情報の複製を増やさないため。

### T-02 エンティティ / リポジトリ

- **Given** プラグインの Entity / Repository 構成（`Entity/ChatLog.php`、`Repository/ChatLogRepository.php` の流儀）
- **When** `OrderDraft` / `OrderDraftItem` と `OrderDraftRepository` を追加する
- **Then** 既存の流儀（`declare(strict_types=1)`、`@ORM\` アノテーション、`LifecycleCallbacks` で `create_date`/`update_date`）に揃う

- 振る舞い
  - `OrderDraft::STATUS_PREPARED = 1` / `STATUS_PLACED = 2` / `STATUS_EXPIRED = 3` / `STATUS_PLACING = 4`（`placing` は確定処理中の排他フラグ。設計書の `prepared / placed / expired` に対応し、`placing` は実装追加）
  - `OrderDraftRepository::findByTokenHashForCustomer(string $hash, int $customerId): ?OrderDraft` — **会員条件を必ずクエリに入れる**（他人の token を引けない）。
  - `OrderDraftRepository::expirePreparedForCustomer(int $customerId): int` — 同会員の `prepared` を `expired` に倒す。
  - `OrderDraftRepository::claimForPlacement(...)` — `status=prepared` かつ `expires_at > now` を条件にした原子的更新（二重実行対策）。UPDATE の affected rows = 1 を「取れた」と判定する。

### T-03 `prepare_order` 正常系（既定の届け先）

- **Given** OAuth トークン（`orders.write`）で認証済みの会員。既定届け先（Pref + addr01）あり。商品 A（`product_class_id=1`, 在庫 5, 販売制限なし, 公開）
- **When** `prepare_order` に `{items:[{product_class_id:1, quantity:2}]}` を渡す
- **Then** 金額内訳・明細・届け先・支払方法と**一度きりの token** が返り、DB には SHA-256 だけが入る

- 届け先は会員の既定の届け先だけを使う。`shipping` 引数は受け取らない（2026-12-22 の独立レビューで廃止）。

- 期待する振る舞い
  - 返る `token` は生値。DB の `token_hash` は `hash('sha256', $token)`。生値は DB・ログ・監査に残さない。
  - `expires_at` は作成 + 15 分。`note` で「15 分以内に `place_order`、token は 1 回だけ」を AI に伝える。
  - 金額は EC-CUBE 本体と同じ計算（`PurchaseFlow` の shopping フロー `validate` を一時 `Order` に対して実行して得た値）をスナップショットする。**一時 `Order` は persist も flush もしない**（T-05 の R-01）。
  - 同会員の古い `prepared` ドラフトは `expired` に倒す（行は消さない。監査のため）。
  - 応答に `customer_id` は含めない。

### T-04 `prepare_order` 異常系

| シナリオ | Given / When | Then（応答 `error`） |
| --- | --- | --- |
| 未ログイン | 会員 ID なしで呼ぶ | `This tool requires member login (OAuth). ...`（既存 `MEMBER_LOGIN_REQUIRED` と同一文言） |
| 明細なし | `items: []` | `items must not be empty.` |
| 明細の形が不正 | `items: [{quantity:1}]` | `items[i].product_class_id is required.` |
| 数量不正 | `quantity: 0` / `-1` / 小数 | `items[i].quantity must be a positive integer.` |
| 存在しない規格 | `product_class_id: 999999` | `Product class 999999 is not available.` |
| 非公開 | 商品の `ProductStatus` が公開以外 | `Product is not on sale.`（商品名は返す） |
| 在庫不足 | 在庫 1 に数量 2 | `Not enough stock for "<商品名>". Available: 1.` |
| 販売制限超過 | `sale_limit = 2` に数量 3 | `Quantity exceeds the sale limit for "<商品名>". Limit: 2.` |
| 届け先なし | 会員に Pref / addr01 が無い | `This member has no shipping address. Ask the shop to register one.` |
| 支払方法 | 管理者が設定した 1 件（`Config::mcp_order_payment_id`）。未設定・不正なら注文系ツールを閉じる | `Ordering is not available on this shop.` |
| 上限超過 | 合計 50,001 円、または `rule_max` 超過 | `Order total exceeds the limit (50000 JPY).` / `Order total exceeds the payment limit.` |
| 下限未満 | `rule_min` 未満 | `Order total is below the payment limit.` |

- 共通の振る舞い
  - 検証順は「引数 → 会員 → 明細 → 商品/在庫 → 届け先 → 支払方法 → 合計上限」。
    上限判定は税・送料・手数料込みの `total` で行う。
  - 検証に失敗したときは**ドラフトを作らない**（途中状態を残さない）。
  - 例外にせず `['error' => ...]` を返す（既存 9 ツールと同じ。AI が読み返して修正できる）。
    想定外の例外だけが `isError: true` になる。

### T-04b 支払方法は「管理者の明示設定 + 実行時の検証」（2026-12-05 決定）

（T-04 の支払方法の行を独立したタスクに切り出したもの）

**名前・並び順による推定は行わない。** AI にも決めさせない（ツール引数に payment を足さない）。
理由: 実測で `dtb_payment` は 4 件とも `method_class = Eccube\Service\Payment\Method\Cash`（郵便振替・現金書留・銀行振込・代金引換）で、**クラスでは銀行振込を特定できない**。
名前で推定すると実行時の判断に文字列依存が戻るため、**保存された ID** を正本にする。

| # | 振る舞い |
| --- | --- |
| 1 | `Entity/Config` に `mcp_order_payment_id`（`integer`, `unsigned`, nullable）を追加。既存の `mcp_access_token` / `mcp_allowed_origins` と同じ流儀（getter/setter 付き） |
| 2 | マイグレーションで `plg_ai_chat_assistant_config` に列追加（3 DB、`hasColumn` ガード、`down` で削除）— 既存 `Version20260910000000` のパターンに合わせる |
| 3 | 管理画面（`settings.twig` の MCP カード + `DashboardController`）に select を 1 つ追加。候補は **`Cash` クラスの可視支払方法のみ** |
| 4 | 未設定時の表示: 保存済み ID が無いあいだは select を未選択で描く。`payment_method` が銀行振込に一致するものが**ちょうど 1 件**のときは候補名をヒント文で出すだけ（入力補助。保存するまで注文ツールは閉じたまま。1.3.1 で修正）。0 件・複数件は候補も出さない |
| 5 | `prepare_order` と `place_order` の**両方**で同じ検証を通す（place は prepare 後に設定が変わった場合に備えて必須） |

実行時の検証（1 か所に集約し、prepare / place で共有する）:

1. `mcp_order_payment_id` が設定されている（未設定 → 閉じる）
2. その ID の `Payment` が取得でき、`visible` が真
3. `method_class` が `Eccube\Service\Payment\Method\Cash`（将来カード等が設定されたら拒否）
4. `PaymentRepository::findAllowedPayments([$delivery], true)` の結果に含まれる。`$delivery` は `OrderDeliveryResolver` が選ぶ、受注に使う配送（`sort_no` 最上位）と同じ 1 件
5. `rule_min` が非 null なら合計 ≥ `rule_min`、`rule_max` が非 null なら合計 ≤ `rule_max`（比較は手数料込みの `total`）
6. 合計 ≤ 50,000 円（プラグインの上限。**5 と 6 の両方**を満たす必要がある）

管理画面の候補（`OrderPaymentSettings`）は、各 visible 配送に紐づく `Cash` 支払方法の**和集合**にする（`findAllowedPayments()` の積集合は使わない）。

- 代引は **管理者が明示的に選べば許可する**（名前で除外しない）。「代引は発送が先になり、入金前に出荷される」旨を
  `Documents/ADMIN_MANUAL.md` と設計書に警告として書く。
- テスト（T-09 の一部）: `Tests/Unit/Controller/Admin/DashboardControllerTest.php` に
  「候補が `Cash` クラスのみ」「未設定は select 未選択で候補はヒント文のみ」「保存されるのは ID」「0/複数件は候補なし」を追加。
  マイグレーションは `Tests/Unit/DoctrineMigrations/` の既存パターン（方言テスト）に 1 件追加。
- エラー応答: 未設定・取得不可・非表示・クラス違い・`findAllowedPayments` 対象外は**ユーザー向けに同一の汎用文言**
  （`Ordering is not available on this shop.`）を返し、**理由の詳細はログにだけ**出す（設定ミスを AI 経由で晒さない）。
  在庫不足・上限超過・`rule_max` 超過・金額変更は区別できる文言を返す（利用者の次の行動が違うため）。

### T-05 token の発行と保存

- **Given** 正常な `prepare_order` 呼び出し
- **When** 2 回連続で呼ぶ
- **Then** 2 回目の token だけが有効で、1 回目のドラフトは `expired`

- 期待する振る舞い
  - token は `random_bytes(32)` の base64url（43 文字）。推測不能であること。
  - DB には SHA-256 hex（64 文字）のみ。**生 token で引くクエリは書かない**（常に hash してから引く）。`token_hash` には UNIQUE 制約。
  - TTL は 15 分固定（定数 `DRAFT_TTL_MINUTES = 15`）。
  - 期限切れ行の掃除は cron を作らず、`prepare_order` 時の「同会員の古い行を expired に倒す」で足りる（D-14）。

### T-06 `place_order` 正常系

- **Given** T-03 で得た有効な token（同一会員・期限内・金額未変更・在庫あり）
- **When** `place_order` に `{token: ...}` を渡す
- **Then** `dtb_order` / `dtb_order_item` / `dtb_shipping` が 1 トランザクションで作られ、`order_no` が採番され、ドラフトが `placed` になる

- 期待する振る舞い
  - 手順は設計書 §4 のとおり。実装上の順序は（R-05〜R-18 反映済み）
    `draft 取得（status/期限）→ 条件付き UPDATE で確保 → 商品/在庫/制限・SaleType 単一・明細の数量/単価（`OrderDraftItem` との照合）→
     支払方法（`draft.payment_id` 一致含む）→ draft の金額で上限（5 万円と `rule_min`/`rule_max`）を検証 →
     一時 `Order` を組み立てて **persist + flush**（id 採番）→ `validate()`（再計算と `order_no`）→ 金額一致検証（5 金額の `equals()`）→
     `prepare()`（在庫減算）→ `commit()`（`OrderStatus`・`order_date`・購買情報）→ `flush` → ドラフト `placed` → commit。
     失敗時は savepoint までロールバックし、ドラフトを `prepared` に戻す（入れ子でなければ `rollBack()`）。
  - **支払方法はツール引数から受け取らない**。ドラフトの `payment_id` も Config の現在値と一致することを確かめる。
  - 金額一致検証は `subtotal / delivery_fee_total / charge / tax / total` の 5 つを突き合わせる。
  - 応答は `order_no`, `order_date`, `amounts`, `items`, `placed: true`, `note`。
  - 注文完了メールは EC-CUBE 店頭と同じ `MailService::sendOrderMail()` を**コミット後**に呼び、
    失敗しても注文は成立させる（ログのみ）。`try/catch` で握る理由: メール設定不備で
    確定済み注文を巻き戻さないため（§5 の決定 D-03）。

### T-07 `place_order` 異常系

| シナリオ | Given / When | Then |
| --- | --- | --- |
| token 不正 | ランダム文字列 | `Draft not found. Call prepare_order again.`（存在しない/他人の token を区別しない） |
| 期限切れ | `expires_at` を過去にした draft | `Draft not found. ...`（同上。期限切れと不在を区別しない） |
| 二重実行 | 同じ token で 2 回目（並行呼び出しを含む） | 1 回目は成功、2 回目は `Draft not found. ...`、注文は 1 件だけ。条件付き UPDATE（`status = placed` は成功時のみ）の回帰テストとして書く（R-03） |
| 金額不一致 | prepare 後に商品価格を変更 | `Prices have changed. Call prepare_order again.`、注文は作られない |
| 在庫不足 | prepare 後に在庫を減らす | `Not enough stock ...`、注文は作られない |
| 上限超過（再検証） | draft の金額が 5 万円超（apply 前のチェック） | `Order total exceeds the limit (50000 JPY).`（apply は呼ばれない） |
| 支払方法が変わった（T-04b の 5 条件） | prepare 後に `mcp_order_payment_id` を未設定/非表示/クラス違いに変更 | `Ordering is not available on this shop.`（理由の詳細はログのみ） |
| `rule_max` 超過 | draft の金額が `rule_max` 超（apply 前のチェック） | `Order total exceeds the payment limit.` |
| `rule_min` 未満 | draft の金額が `rule_min` 未満（apply 前のチェック） | `Order total is below the payment limit.` |
| 未ログイン | 会員 ID なし | `MEMBER_LOGIN_REQUIRED` |
| 引数なし | `{}` | `token is required.`（`input_schema.required` 経由） |

- 例外を投げた場合も**トランザクションをロールバック**し、ドラフトを `prepared` のまま残す
  （利用者がやり直せるようにする）。`placed` に倒すのは注文作成が成功したときだけ。
- 注記: `apply()` の前に draft の金額で上限を検証するため、prepare 後に価格が上がって
  再計算額が 5 万円超になった場合は、apply 後の 5 金額一致チェックで
  `Prices have changed. Call prepare_order again.` になる（draft 自体が 5 万円超なら
  apply 前に `Order total exceeds the limit (50000 JPY).`）。

### T-08 ツール定義・scope・ディスパッチ・DI

- **Given** 既存 9 ツールの定義・scope・配線
- **When** 2 ツールを追加する
- **Then** `tools/list` が 11 件を返し、`orders.write` 無しのトークンでは 403 `insufficient_scope`、
  静的トークンでは「会員ログインが必要」が返る

| 変更点 | 期待する振る舞い |
| --- | --- |
| `ProductToolDefinition` | `prepare_order` / `place_order` を追加。`security_schemes` は `[{type: oauth2, scopes: [orders.write]}]`。`prepare_order` は `readOnlyHint: false, destructiveHint: false`、`place_order` は `destructiveHint: true, idempotentHint: false` |
| `McpToolScopeMap` | 2 ツールに `McpOAuthScopes::ORDERS_WRITE` を割当（既存の「ツールを追加したら 1 行足す」契約） |
| `ProductToolExecutor` | `MEMBER_REQUIRED_TOOLS` に 2 ツールを追加し、`match` に分岐追加。**引数 `customer_id` は無視**する（`$customerId` 引数のみが正） |
| `McpHttpService` | 変更不要（`ProductToolExecutor` へ委譲済み）。ツール数のハードコードがあれば 11 に |
| `Resource/config/services.yaml` | 新サービスを明示定義（`$productRepository` 等の名前付き注入）。`ProductToolExecutor` のコンストラクタに新サービスを nullable で追加 |
| `Service/RateLimitService` | `LIMITS` に `prepare_order`（20/分）と `place_order`（5/分）を追加（R-04）。既定 120/分のままでは発注の連打を止められない |

- ツール説明文（AI が読む）に必ず含めること
  - 「注文は会員本人のもの。会員 ID は OAuth トークンから決まる」
  - `prepare_order` は「まだ注文しない。金額と token を返すだけ」
  - `place_order` は「取り消せない。token は 1 回だけ、15 分で失効」

### T-09 Unit テスト

| ファイル | ケース（期待する振る舞い） |
| --- | --- |
| `Tests/Unit/Service/OrderWriteToolsTest.php` | T-03 正常系、T-04 の 9 異常系、T-04b の支払方法検証 6 件（未設定 / 削除済み ID / 非表示 / `Cash` でないクラス / `findAllowedPayments` 対象外 / `rule_max` 超過）、token が SHA-256 で保存される、TTL 15 分、古いドラフト失効 |
| `Tests/Unit/Service/OrderPlacementTest.php` | T-06 正常系（`order_no` 反映・`placed`）、T-07 の 10 異常系、二重実行で注文が 1 件、金額不一致で注文が作られない、支払方法が prepare 後に変更された場合 |
| `Tests/Unit/Service/ProductToolDefinitionTest.php`（更新） | 11 ツール、`orders.write` 宣言、`place_order` が destructive |
| `Tests/Unit/Service/McpToolScopeMapTest.php`（更新） | 全ツールが scope 表に載る（漏れ検知） |
| `Tests/Unit/Service/ProductToolExecutorTest.php`（更新） | `customer_id` 引数を無視、未ログインで拒否 |

- EC-CUBE の `Order` / `ProductClass` / `Payment` / `PurchaseFlow` は既存 `Tests/Stubs` の流儀でスタブ化する。
  本体クラスを組み立てられないものは `Tests/Stubs/Eccube/...` に追加し、**実装クラスではなくインタフェース越しに呼ぶ**。

### T-10 Integration（DI 配線）

- **Given** `Tests/Integration/ServiceWiringTest.php` の静的配線検証
- **When** 新サービス・新引数を追加
- **Then** `services.yaml` の `arguments` とコンストラクタの名前・型・必須数が一致する

### T-11 Matrix（3 DB）

- **Given** 3 DB のいずれか
- **When** ドラフト用マイグレーションを適用し、`OrderDraftRepository` の各クエリを実行
- **Then** token hash の UNIQUE、会員条件つき取得、期限切れ判定、`expired` への倒し込みが 3 DB で同じ結果になる

（実装: `Tests/Matrix/OrderDraftRepositoryMatrixTest.php`。`claimForPlacement()` の 2 回目 false、期限切れ false、`release()`、`markPlaced()`、`expirePreparedForCustomer()`、`findByTokenHashForCustomer()` の会員跨ぎを 3 DB で固定）

- 注記: `incomplete_order_status_hidden`（EC-CUBE の Doctrine フィルタ）は EC-CUBE カーネルが要るため
  Matrix（プラグイン単体）では再現できない。**この点は Matrix の対象を我々のスキーマに限定し、
  フィルタの効きは Docker 実機（T-16）で確認する**。理由を `Tests/README.md` に残す。

### T-12 e2e（OAuth 注文系 spec）

- **Given** Docker の EC-CUBE（会員・商品・銀行振込が投入済み）
- **When** `e2e/mcp-orders.spec.ts` を実行
- **Then** 同意 → `/token`（PKCE）→ Bearer 付き `/mcp` で `prepare_order` → `place_order` → `get_order_history` に反映、が HTTP で通る

- 期待する振る舞い
  - 既存 `e2e/mcp.spec.ts` は触らない（9 tools のまま）。ただし `// T-04: POST /mcp tools/call x7` という**古いコメント**は `x9` に直す（親の指摘）。
  - 環境変数（`E2E_MCP_ORDERS_BASE_URL` 等）が無い場合は `test.skip` で graceful skip（既存流儀に合わせる）。
  - 実注文を作るため、実行は明示フラグ時のみ。
  - e2e の tool 数検証を 11 に更新するのは `mcp.spec.ts` 側の 1 行（`toBe(9)` → `toBe(11)`）だが、
    **P0 のツール追加と同じコミットで行う**（片方だけ古くならないように）。

### T-13 `make verify` に PHPCS を組込む

- **Given** `bin/verify-plugin.sh` は 5 チェック
- **When** 6 チェック目に PHPCS を追加
- **Then** プラグイン本体コードの PHPCS エラー 0 で緑、違反を入れると赤

- 前提として必要な整備（実測に基づく）
  - `phpcs.xml.dist` に `Tests/Stubs` の除外を追加（EC-CUBE コアからの移設スタブで、本プラグインのコードではない）。
  - `bin/bump-version.php` の 1 件（ヘッダ空行）を `phpcbf` で修正。
  - `Tests/Unit/Controller/McpOAuthAuthorizeControllerTest.php` の「1 ファイル 1 クラス」違反は、
    テスト用ヘルパクラスを許容する規則除外（`Tests/*` に対して `PSR1.Classes.ClassDeclaration.MultipleClasses` を除外）で解消し、理由を config にコメント。
  - 実行は `--warning-severity=0`（エラーのみ）。警告は既存に 56 件あり、緑条件に入れない。

### T-14 PHPMD は見送り（理由を残す）

- **Given** `phpmd.xml` と既存違反（`ProductToolExecutor` クラス複雑度 66 など）
- **When** `make verify` への組込みを検討
- **Then** 見送り、理由を `Documents/KNOWN_ISSUES.md` と Makefile のコメントに残す

- 理由: 既存コードが閾値超過しており、ゲートにすると「新規変更と無関係な失敗」で常時赤になる。
  循環的複雑度の低減は別タスク（リファクタ）として切り出す。

### T-15 ドキュメント整合（P2）

| ファイル | 何を直すか |
| --- | --- |
| `Documents/MCP_OAUTH_DESIGN.md` | 状態表の「`/register` 未実装」「注文ツール本体は未実装」を実態へ。§6 のツール表を 11 ツールへ。§8 PR 表の 5 を完了に |
| `Documents/CHATGPT_PLUGIN_PLAN.md` | ステータス「計画（コード変更は未着手）」→ 実態 |
| `Documents/KNOWN_ISSUES.md` | 「Unit 333 / Integration 26」「対象 1.1.3」→ 実測値・現行バージョン。PHPMD 見送りの理由を追記 |
| `Tests/README.md` §4 | 保留リストの 14〜19 を実装状況へ（14/15 実装済み、16/17 実装、18/19 は設計で決着） |
| `Documents/CHANGELOG.md` | 1.2.0 に追記（リリース済みのため、必要なら 1.2.1 を切る — §5 判断依頼） |
| `Documents/ORDER_TOOLS_DESIGN.md` | §4 ER に `charge`/`tax` 列、§6 に実装済みの注記 |
| `e2e/README.md` | 9 tools → 11 tools、OAuth 注文 spec の追記 |

### T-16 Docker 実機検証

既に親が 3 DB で手動確認した実測値（推測ではなく実測。私の再検証時の比較基準として使う）:

| DB | 注文 | 金額 | 購入処理中の受注 | 履歴 |
| --- | --- | --- | --- | --- |
| SQLite | `7` | 12,660 円（明細 2 行） | 4 件 | 除外される |
| MySQL | `7` | 4,080 円（明細 1 行） | 1 件 | 除外される |
| PostgreSQL | `3` | 10,240 円（明細 1 行） | 2 件 | 除外される |

- **Given** 稼働中の 3 コンテナ（SQLite / MySQL / PG）
- **When** 自分のプラグインを `docker cp` で入れ、`cache:clear --no-warmup` してから
  同意 → `/token` → `prepare_order` → `place_order` → `get_order_history` を叩く
- **Then** 3 DB で注文が作られ、履歴に出て、購入処理中の受注が混ざらない

- 注意: コンテナは**親 worktree** をマウントしている共有物。検証は 1 本ずつ直列に実行し、
  終わったら元のファイルへ戻す（他者の作業を壊さない）。

### T-17 検証コンテナの `.env` 自動用意（P3）

- **Given** Apache は compose の `environment:` を PHP に渡さず、実効値はコンテナ内 `/var/www/html/.env`
- **When** `.env` が無い
- **Then** `index.php` が `.env.install` を読み `APP_ENV=install` になり `/` がインストーラーへ 302 する

- 期待する振る舞い: `Tests/Docker/dbs/docker-compose.dbs.yml` の起動コマンドで
  `.env.dist` から `.env` を用意し、各サービスに `APP_ENV` / `DATABASE_URL` を書く（既存があれば触らない）。

### T-18 パッケージ（P3）

- **Given** `make package`
- **When** 1.2.0（または §5 で決めた版）の tarball を作る
- **Then** `Documents/` と `Tests/` を除いた配布物になり、`PluginManager.php` を含み、`app/Plugin/AiChatAssistant42` に展開できる
  （1.3.1 で `bin/package.sh` の同梱リストに `PluginManager.php` を追加。欠けると新規インストールが停止する）

- 管理画面アップロードはブラウザ操作が要るため、**tarball の中身検証まで**を本作業の完了条件とする。

---

## 4. 受け入れ条件（検収チェックリスト）

1. `php vendor/bin/phpunit Tests/Unit` が全件 OK（1.3.1 時点 632 / 2010、会員単位レート制限込み 634 / 2015）
2. `php vendor/bin/phpunit Tests/Integration` が全件 OK
3. `./bin/verify-plugin.sh` が 6 チェック緑（PHPCS 込み）
4. `php vendor/bin/phpcs --standard=phpcs.xml.dist --warning-severity=0` が 0 errors
5. `tools/list` が 11 件、`_meta.securitySchemes` が `orders.write` を宣言
6. `orders.write` 無しトークンで 403、静的トークンで「会員ログインが必要」
7. ツール引数に `customer_id` を入れても他人の注文を操作できない（Unit で固定）
8. 5 万円超・`rule_max` 超・支払方法の未設定/不正・住所なし・在庫不足・期限切れ・二重実行・金額不一致のすべてで注文が作られない
9. 正常系で `order_no` が採番され、`get_order_history` に出る（Docker 実機）
10. 3 DB でマイグレーションが通り、`down` で戻る
11. ドキュメントの古い記述（未実装・旧テスト件数）が残っていない

---

## 5. 判断（こちらで決めた / 親の判断待ち）

### こちらで決めた（設計書の範囲内の実装詳細）

| # | 決定 | 理由 |
| --- | --- | --- |
| D-01 | ドラフトに `charge` と `tax` を追加 | 提示額と確定額の一致検証を `total` だけで行うと誤判定するため（T-01） |
| D-02 | 氏名・電話はドラフトに保存せず、確定時に `Customer` から取る | 個人情報の複製を増やさない（T-01） |
| D-03 | 注文完了メールはコミット後に送り、失敗しても注文は成立させる | 店頭と同じ通知を保ちつつ、メール不備で確定済み注文を巻き戻さない |
| D-04 | 期限切れと token 不在は同じ文言 | 区別しても利用者の次の行動（`prepare_order` やり直し）が変わらないため |
| D-05 | PHPCS は「Tests/Stubs 除外 + エラーのみ」でゲート化 | 231 件は EC-CUBE コアの移設スタブで、本プラグインの品質指標にならない |
| D-06 | PHPMD はゲート化しない | 既存違反が閾値超過。混ぜると無関係な失敗で常時赤（T-14） |
| D-07 | Matrix の注文テストは「ドラフトのスキーマ/リポジトリ」に限定 | `incomplete_order_status_hidden` はカーネル依存でプラグイン単体では再現できない（T-11） |
| D-08 | e2e の注文 spec は明示フラグ時のみ実行 | 実注文を作るため、通常の検証で副作用を出さない |
| D-09 | 支払方法は**管理者の明示設定（ID）+ 実行時検証**。名前・並び順で推定しない | 実測で `dtb_payment` の 4 件はすべて `Cash` クラスで、クラスでは銀行振込を特定できない。名前照合を実行時の判断に戻さないため（T-04b） |
| D-10 | 代引も管理者が選べば許可（警告を文書に書く） | 実行時の判断から名前推定を排除するため。危険性は運用文書で伝える |
| D-11 | 支払方法の設定不備はユーザー向けに汎用文言、詳細はログのみ | 設定ミスを AI 経由で晒さない（在庫・上限は区別する） |
| D-12 | ツールの失敗は `['error' => ...]` を返す（`McpHttpService` が既存規則どおり `error` キーを見て `isError: true` を付ける） | 既存 9 ツールと同じ流儀。AI が読み返して修正できる |
| D-13 | `place_order` の応答・ログに `token` / `token_hash` を含めない | 万一の漏洩経路を増やさない（テストで固定） |
| D-14 | 期限切れドラフトの掃除は `prepare_order` 時の同会員失効で足りる（cron を作らない） | 行数が増え続けない。運用部品を増やさない |

### 親の判断（**回答済み 2026-12-05**）

| # | 論点 | 回答 |
| --- | --- | --- |
| Q-01 | バージョン | **1.3.0**（`make bump LEVEL=minor`）。**実装とテストが緑になってから**バンプする（途中でバンプすると検証件数の記述がぶれる） |
| Q-02 | `.github/workflows`（CI） | **追加しない**（未追跡・親の管理下。導入は別スレッド） |
| Q-03 | 実機 ChatGPT 接続 | **不可として文書に残す**（設計書 13 章の確定値は維持） |
| Q-04 | `place_order` 成功時のメール送信 | **送る**（commit 後、失敗はログのみ）。追加条件: 検証環境の `MAILER_DSN` が外部 SMTP を指していないことを確認し、失敗ログに注文番号と例外を含める。**実メールを飛ばさない** |
| Q-05 | 支払方法の設定 UI の置き場所 | **既存の MCP カード内** |

### レビューで追加された実装条件（2026-12-05）

| # | 条件 |
| --- | --- |
| R-01 | `prepare_order` は `Order` を **persist も flush もしない**。一次 `Order` を組み立てて `validate()` → 金額を読む → 捨てる（`OrderNoProcessor` は id があると `order_no` を採番するため） |
| R-02 | `place_order` は **persist が validate より前**（`OrderNoProcessor` の前提）。順序をコード上のコメントでも明示する |
| R-03 | 二重実行の排他は**条件付き UPDATE**（`SET status = placing WHERE id = ? AND status = prepared AND expires_at > now`）で affected rows = 1 を取った側だけ続行。失敗時は `prepared` に戻す。SQLite でも動く形にする |
| R-04 | `RateLimitService::LIMITS` に `prepare_order` 20/分、`place_order` 5/分を追加。キーは当初 IP 単位のまま（会員単位化は follow-up）とし、その制約を `Documents/KNOWN_ISSUES.md` に 1 行追加。**1.3.1 追補で会員単位キーに解決済み**: OAuth の `customer_id` があれば `cust.<id>`、静的トークンは `tok.<hash>`、未提示は `ip.<ip>` |

### Plan Architect のレースで判明した計画の誤り（実コード根拠、2026-12-05）

| # | 誤 → 正 | 根拠 |
| --- | --- | --- |
| R-05 | 「persist で id 採番」→ **`persist` + `flush`** で採番 | `Order::$id` は `strategy="IDENTITY"`（`src/Eccube/Entity/Order.php:327-329`）。flush しないと id は null |
| R-06 | 「commit で `order_no`・在庫減算」→ **`order_no` は `validate()`、在庫は `prepare()`、commit は status/日付/購買情報** | `purchaseflow.yaml` の holder_preprocessors、`StockReduceProcessor::prepare()`、`OrderUpdateProcessor` |
| R-07 | `PurchaseContext` は **`new PurchaseContext(clone $Order, $Customer)`** | 無引数だと `PaymentChargeChangeValidator` 等が `getOriginHolder()` で fatal |
| R-08 | **`PurchaseFlow::rollback()` は呼ばない** | `PreOrderIdValidator::rollback()` がセッション（`CartService`）前提で例外 |
| R-09 | `pre_order_id` は **設定しない**（`''` も不可） | `dtb_order.pre_order_id` は UNIQUE。2 件目で衝突 |
| R-10 | 商品・支払・配送・都道府県は**リポジトリから取得した managed entity** を使う | `StockMultipleValidator` 等が `find()` し直す |
| R-11 | `OrderItem::price` は `getPrice02()`。**`getPrice02IncTax()` は使わない** | 後者は非永続の transient プロパティで null |
| R-12 | **1 注文 1 SaleType** を検証して弾く | `OrderHelper` は SaleType ごとに Shipping を作る（構造が変わる） |
| R-13 | `rule_max` / `rule_min` は **手数料込みの `total`** で比較（`total + charge` ではない） | `OrderType::filterPayments` の式と同じ。`rule_min` 未満は `Order total is below the payment limit.` |
| R-14 | place 時に **`draft.payment_id` と現在の設定値の一致**も検証 | prepare 後の設定変更を金額以外でも検出 |
| R-15 | 金額比較は **`(int)` に正規化**してから | PG は `"1500.00"`、SQLite は数値を返す |
| R-16 | `token_hash` の列は **`utf8mb4_bin`**、保存は小文字 hex 固定 | MySQL の既定照合は大文字小文字を無視する |
| R-17 | 索引名は **63 バイト未満**、FK は張らない | PG は長い識別子を黙って切り詰め、`down()` が壊れる |
| R-18 | 明示トランザクション（入れ子は savepoint）+ 失敗時は自分の分だけロールバック | EC-CUBE のリクエストトランザクションは terminate で commit。エラー配列で返すと部分書き込みが残る。DBAL 3.5 の入れ子 `rollBack()` は SQL を発行せず rollback-only を立てるため、savepoint で自分の分だけ巻き戻し、監査ログの flush を生かす（`setNestTransactionsWithSavepoints()` はトランザクション中に呼べないので `createSavepoint()` 等を直接使う） |
| R-19 | Unit では実金額を検証しない（**インタフェースで差し替え**） | `Eccube\` はスタブに置換されるため、自前スタブを検証してしまう |
| R-20 | ツール説明は**中立**にする（「注文できる」と約束しない） | 支払方法未設定の店舗では常に閉じる |

### 保留（将来の拡張・実装後に判断）

- 届け先を指定して変える拡張（`shipping` 引数）を解禁するか。現状は会員の既定の届け先のみ
- 複数配送・ポイント利用を解禁するか
- 支払方法の設定を店舗ごとの複数に広げるか（現状は 1 件固定）

---

## 6. 検証コマンド（実行したもの / するもの）

```bash
# 自 worktree に vendor が無い場合（親 worktree の vendor を複製して autoload を張り直す）
cp -a <親worktree>/vendor ./vendor && composer dump-autoload --no-interaction

php vendor/bin/phpunit Tests/Unit
php vendor/bin/phpunit Tests/Integration
php vendor/bin/phpunit Tests/Matrix          # ホスト既定は SQLite + ローカル MariaDB（PG skip）。3 DB は下のコンテナ手順で
./bin/verify-plugin.sh
php vendor/bin/phpcs --standard=phpcs.xml.dist --warning-severity=0

# Matrix を検証コンテナの 3 DB で実行（プラグイン一式と vendor をコンテナ内 /tmp に置く）
COPYFILE_DISABLE=1 tar --exclude=.git --exclude=node_modules -cf - . | \
  docker exec -i eccube-verify-dbs-eccube-mysql-1 bash -lc \
  'rm -rf /tmp/aichat-matrix && mkdir -p /tmp/aichat-matrix && tar -xf - -C /tmp/aichat-matrix'
docker exec -e MATRIX_MYSQL_URL='mysql://root:root@mysql:3306/matrix_test' \
  -e MATRIX_PGSQL_URL='pgsql://eccube:eccube@postgres:5432/matrix_test' \
  eccube-verify-dbs-eccube-mysql-1 bash -lc \
  'cd /tmp/aichat-matrix && php vendor/bin/phpunit Tests/Matrix'

# Docker 実機（共有コンテナ。直列に実行し、終わったら戻す）
docker cp ./Plugin  eccube-verify-dbs-eccube-sqlite-1:/var/www/html/app/Plugin/AiChatAssistant42
docker exec eccube-verify-dbs-eccube-sqlite-1 bash -c 'cd /var/www/html && php bin/console cache:clear --no-warmup'
```

---

## 7. 進捗ログ

| 日付 | 段階 | 結果 |
| --- | --- | --- |
| 2026-12-05 | 現状調査（LSP / 実コード / コンテナ） | 完了。§1 の実測値を取得 |
| 2026-12-05 | 計画書作成 | 本書 |
| 2026-12-05 | Plan Architect レビュー | 完了。**計画の誤り 16 点**を検出し R-05〜R-20 として反映（`persist` だけでは id が採番されない、`order_no` は `validate()`、在庫は `prepare()`、`PurchaseContext` は clone 必須、`rollback()` 禁止、明示トランザクション必須 等） |
| 2026-12-05 | 実装（P1・P3） | 完了。`make verify` 6 チェック化（PHPCS）・PHPMD 見送りの記録・`.env` 自動用意 |
| 2026-12-05 | 実装（P0） | 完了。ドラフト 2 テーブル・`prepare_order`・`place_order`・支払方法の明示設定・管理画面 select・e2e spec |
| 2026-12-05 | Reviewer 検収 | 完了（差分レビューで `Account/token` が応答に漏れないこと、エラー文言の分類、Unit seam の妥当性を確認） |
| 2026-12-05 | QA（テスト・PHPCS・verify・実機） | 完了。下の検証結果を参照 |
| 2026-12-21 | 独立レビュー指摘の修正（1.3.2） | 完了。入れ子 savepoint・支払方法候補の和集合・`shipping` 引数廃止・`rule_min` 文言・apply 前の上限検証・flush 1 回化・Matrix 追加・配布物の衛生 |

### 検証結果（2026-12-05 実測、1.3.2 / 2026-12-21 追補）

| コマンド / 対象 | 結果 |
| --- | --- |
| `php vendor/bin/phpunit Tests/Unit` | **666 tests / 2126 assertions OK**（着手時 541） |
| `php vendor/bin/phpunit Tests/Integration` | **44 tests / 295 assertions OK** |
| `Tests/Matrix`（検証コンテナの SQLite / MySQL 8 / PostgreSQL 15） | **54 tests / 288 assertions OK**（**スキップ 0**。ホスト既定は SQLite + ローカル MariaDB で 36 / 192） |
| `./bin/verify-plugin.sh` | **6/6 緑**（PHPCS 0 errors） |
| `php vendor/bin/phpcs --standard=phpcs.xml.dist --warning-severity=0` | 0 errors |

1.3.2（独立レビュー指摘の修正）で追加した検証:

| 検証 | 結果 |
| --- | --- |
| e2e `e2e/mcp.spec.ts`（SQLite 8088、トークン未設定で公開モード） | **35 passed**（カタログ・エラー・CORS・レート制限・非破壊。`OPTIONS` と 429 の CORS ヘッダ欠落を修正済み） |
| e2e `e2e/mcp-orders.spec.ts`（SQLite 8088） | **1 passed**（`shipping` 引数なしの `prepare_order` で注文確定まで通る） |
| e2e `e2e/mcp-orders.spec.ts`（PostgreSQL 8090） | **1 passed**（入れ子トランザクションの savepoint を含む経路を PG で実測） |
| 失敗時の監査ログ（SQLite / MySQL、pre-apply の価格変更と post-apply の送料変更） | `place_order / error / ToolError` が残り、`dtb_order` と在庫は増えない。ドラフトは `prepared` のまま |
| 代引（SQLite、`mcp_order_payment_id=4` に一時変更） | `prepare_order` の候補に代金引換が入り、`place_order` で `payment_id=4` の受注ができる（確認後 `3` に戻す） |
| `make package` | 成功。`PluginManager.php` 同梱、`composer.json` の `autoload` は `Plugin\AiChatAssistant42\` のみ |
| `doctrine:schema:validate`（SQLite） | mapping は OK。DB の同期差分は本修正前からある他テーブルの差分（既知、マイグレーションが正本） |

Docker 実機（Bearer 付き `/mcp` 経由、`orders.write` トークン）:

| DB | prepare | place | get_order_history | 補足 |
| --- | --- | --- | --- | --- |
| SQLite (8088) | token + `subtotal 6160 / 送料 1000 / charge 0 / tax 651 / total 7160` | `order_no = 12`, status 1 | `12`, `7`, `TEST-0001` のみ（購入処理中 3〜6 は非表示） | 在庫 90→88、draft status 2 |
| MySQL (8089) | 同金額 | `order_no = 9`, status 1 | `9` のみ（購入処理中 8 は非表示） | 在庫 99→97 |
| PostgreSQL (8090) | 同金額 | `order_no = 5`, status 1 | `5`, `3` のみ（購入処理中 1,2 は非表示） | 在庫 97→95 |

3 DB で確認した異常系・回帰:

| 検証 | 結果 |
| --- | --- |
| `orders.read` のみのトークンで `prepare_order` | **403** + `WWW-Authenticate: ... insufficient_scope, scope="orders.write"` |
| 未認証で `prepare_order` | 会員ログインが必要のエラー |
| 同じ token で 2 回目の `place_order` | `Draft not found. Call prepare_order again.`（注文は増えない） |
| 他人（customer 999）の token で会員 1 のドラフトを確定 | `Draft not found. ...` |
| 期限切れドラフトの確定 | 同上 |
| 金額不一致（別プロセスで `price02` を 2800→2900） | `Prices have changed. ...`、**`dtb_order` は増えない**（8 → 8）、ドラフトは `prepared` に戻る |
| 支払方法未設定 | `Ordering is not available on this shop. Ask the shop to enable ordering.` |
| 5 万円超（93000 円 ×1） | `Order total exceeds the limit (50000 JPY).` |
| 在庫不足 / 販売制限 / 存在しない規格 / 明細空 / token 未指定 | それぞれ固有の文言 |
| `tools/list` | **11 ツール**、`prepare_order` は `readOnlyHint:false`、`place_order` は `destructiveHint:true` + `oauth2/orders.write` |
| マイグレーション down → up | 1.3.0 時点で 3 DB すべて成功（MySQL/PG は `--configuration` でプラグインの migrations を指定、SQLite は当時 13 件を再適用しても冪等だった）。1.3.1 で `Version20261206000000`（`response_mode`）を追加して 14 件になり、`MigrationDialectTest` が 14 本と Config 全列のマイグレーション被覆を固定 |

検証で作った副作用（申し送り）:

- SQLite: 注文 `12`（1 件）を追加。ドラフト表は down/up で空に戻った。`mcp_order_payment_id = 3` を再設定済み。
- MySQL / PG: 設定行（`plg_ai_chat_assistant_config`）が無かったため 1 行追加し、`mcp_order_payment_id = 3` を設定。注文を各 1 件追加（MySQL 9 / PG 5）。
- 検証用に `plg_ai_chat_assistant_mcp_oauth` へアクセストークン行を数件追加（`customer_id` 1 / 2 / 999）。
- 作業中に一時的に `Tests/Docker/dbs` のプラグインを差し替えたが、1.3.1 追補では 3 コンテナのプラグインを HEAD + 会員単位レート制限に同期し、`cache:clear --no-warmup` 済み（親 worktree の `Tests/Docker/dbs` は gitignore 対象）。

### 検証結果（1.3.1 追補 / 2026-12-21 実測）

| コマンド / 対象 | 結果 |
| --- | --- |
| `php vendor/bin/phpunit Tests/Unit` | **634 tests / 2015 assertions OK**（1.3.1 時点 632 / 2010 + 会員単位レート制限 2） |
| `php vendor/bin/phpunit Tests/Integration` | **44 tests / 293 assertions OK** |
| `Tests/Matrix`（SQLite / MySQL 8 / PostgreSQL 15） | **45 tests / 225 assertions OK**（15 シナリオ × 3 DB、**スキップ 0**） |
| `./bin/verify-plugin.sh` | **6/6 緑**（PHPCS 0 errors） |
| e2e `e2e/mcp-orders.spec.ts`（MySQL 8089） | **1 passed**（OAuth 登録 → 同意 → `/token` → `prepare_order` → `place_order` → `get_order_history`。注文 5 → 6 件、id 11 / order_no 11） |

- Matrix の実行方法: ホスト既定 DSN（`127.0.0.1:3306`）はローカル MariaDB に当たり、検証コンテナの MySQL 8 / PostgreSQL 15 には届かない。プラグイン一式（vendor 込み）を `eccube-verify-dbs-eccube-mysql-1` の `/tmp/aichat-matrix` に置き、`MATRIX_MYSQL_URL=mysql://root:root@mysql:3306/matrix_test` / `MATRIX_PGSQL_URL=pgsql://eccube:eccube@postgres:5432/matrix_test` を明示して `php vendor/bin/phpunit Tests/Matrix` を実行した。旧記載の「30 tests / 150 assertions（SQLite のみ）」は実際は SQLite + ホスト MariaDB の 2 DB 分だった（PostgreSQL は未接続）。3 DB 化で 45 tests / 225 assertions、スキップは解消。
- 1.3.1 の修正との整合: `PluginManager.php` は `bin/package.sh` の `INCLUDE_FILES` に含まれる。`Version20261206000000` が `plg_ai_chat_assistant_config.response_mode` を追加し、`MigrationDialectTest` は 14 本・Config 全列を確認。管理画面は未設定時に select を未選択で描き候補をヒント文にのみ出す（`DashboardControllerTest`）。e2e はログイン CSRF の `_csrf_token` / `_token` 両対応と scope `orders.read orders.write` で通過した。
- 1.3.1 追補の e2e（MySQL）で作成した副作用: `dtb_order` 1 件（id 11 / order_no 11）、OAuth クライアント `e2e-mysql`、customer_id=4 のアクセストークン 1 件。
