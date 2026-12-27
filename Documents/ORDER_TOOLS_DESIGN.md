# 注文の書き込み系ツール（`orders.write`）の設計

対象: `prepare_order` / `place_order`（`add_to_cart` は §6 の決定により出さない）。
実装タスク・受け入れ条件・検証手順は `Documents/ORDER_TOOLS_IMPLEMENTATION_PLAN.md` が正本。

読み取り系（`get_order_history` / `get_order_detail`）は実装済みで、
会員 ID は OAuth トークンからのみ取り、ツール引数では受け取らない。
書き込み系も同じ原則（**誰の注文かはトークンが決める**）を守る。

この文書は「カートをどう持つか」という 1 点の設計判断を、実際の DB
スキーマ（EC-CUBE 4.2、検証環境の `dtb_*`）に即して説明する。

---

## 1. 制約: MCP には EC-CUBE のセッションが無い

EC-CUBE のカートは **セッションを主キーにした行**として存在する。

```mermaid
erDiagram
    dtb_customer ||--o{ dtb_cart : "customer_id"
    dtb_cart ||--o{ dtb_cart_item : "cart_id"
    dtb_product_class ||--o{ dtb_cart_item : "product_class_id"

    dtb_customer {
        int id PK
        string email
        string name01
        string postal_code
        smallint pref_id
        int point
    }
    dtb_cart {
        int id PK
        int customer_id FK "NULL 可（ゲスト）"
        string cart_key "セッション ID を入れる列"
        string pre_order_id
        numeric total_price
        numeric delivery_fee_total
    }
    dtb_cart_item {
        int id PK
        int cart_id FK
        int product_class_id FK
        numeric price
        numeric quantity
    }
    dtb_product_class {
        int id PK
        int product_id FK
        varchar2 product_code
        numeric price02
        numeric stock
        boolean stock_unlimited
    }
```

`cart_key` は `CartService` がセッション ID を入れる列で、
ブラウザからの `GET /cart` は「今のセッションの `cart_key` の行」を
引く。MCP の呼び出しには Cookie が無い（ChatGPT は各ツール呼び出
しを独立に送る）ので、**そのままでは `cart_key` を作れない**。

これが「カートをどう持つか」を決める必要がある理由。

---

## 2. 注文確定時に何が起こるか（既存 ER）

```mermaid
erDiagram
    dtb_customer ||--o{ dtb_order : "customer_id"
    dtb_order ||--o{ dtb_order_item : "order_id"
    dtb_order ||--o{ dtb_shipping : "order_id"
    dtb_shipping ||--o{ dtb_order_item : "shipping_id"
    dtb_product ||--o{ dtb_product_class : "product_id"
    dtb_product_class ||--o{ dtb_order_item : "product_class_id"
    dtb_payment ||--o{ dtb_order : "payment_id"
    dtb_delivery ||--o{ dtb_shipping : "delivery_id"

    dtb_order {
        int id PK
        int customer_id FK
        string order_no "確定時に採番。購入処理中は空"
        smallint order_status_id FK
        int payment_id FK
        numeric subtotal
        numeric delivery_fee_total
        numeric charge
        numeric discount
        numeric tax
        numeric total
        string payment_method
        datetime order_date
    }
    dtb_order_item {
        int id PK
        int order_id FK
        int product_id FK
        int product_class_id FK
        int shipping_id FK "4.2 は明細が配送に直接ぶら下がる"
        smallint order_item_type_id
        string product_name "確定時のコピー"
        string product_code "確定時のコピー"
        numeric price
        numeric quantity
        numeric tax_rate
    }
    dtb_shipping {
        int id PK
        int order_id FK
        int delivery_id FK
        smallint pref_id FK
        string addr01
        string addr02
        datetime shipping_date
        string tracking_number
    }
```

押さえておくべき性質:

1. **`dtb_order` はカートのコピーではない。** 金額は
   `subtotal` / `delivery_fee_total` / `charge` / `discount` / `tax` /
   `total` に分解して保存され、明細の商品名・型番・税率は
   `dtb_order_item` にコピーされる。あとで商品マスタを直しても
   過去の注文は変わらない。
2. **`order_no` は確定時に採番される。** 購入手続きの途中で作られる
   受注は `order_no = ''` のまま `order_status_id = 8`（購入処理中）
   で残る。検証環境では 6 件中 4 件がこの状態だった（§ 5 の不具合）。
3. **明細は `dtb_order_item.shipping_id` で配送に属する。**
   EC-CUBE 4.0 の `dtb_shipment_item` は 4.2 には無い。複数配送に
   すると明細が配送ごとに分かれる。
4. 在庫は `dtb_product_class.stock` で、確定時に `PurchaseFlow` が
   減算する。**カートに入れた時点では在庫を押さえない。**

---

## 3. 2 案の比較（ER の差分で見る）

### 案 A: `dtb_cart` に「会員 ID キーのドラフト」を置く

新規テーブルは作らず、`cart_key = 'mcp:<customer_id>'` のような行を
`dtb_cart` に作る。

```mermaid
erDiagram
    dtb_customer ||--o{ dtb_cart : "customer_id"
    dtb_cart ||--o{ dtb_cart_item : "cart_id"
    dtb_cart {
        int id PK
        int customer_id FK
        string cart_key "ブラウザ: セッションID / MCP: mcp:<会員ID>"
    }
```

| 観点 | 評価 |
| --- | --- |
| スキーマ変更 | 不要（既存テーブル流用） |
| ブラウザのカートとの混在 | **起きる**。同じ会員がブラウザでログインしていると `dtb_cart` に 2 行でき、「どちらが本当のカートか」が画面に出る |
| 実装 | `CartService` はセッション前提なので使えず、`CartRepository` を直接叩く自前実装になる（在庫・送料・税の計算を自作することになる） |
| 後片付け | 途中離脱したドラフトが永久に残る（TTL の仕組みが要る） |
| 長所 | 「商品を 1 つずつ足す」会話ができる |

### 案 B: 1 回の呼び出しで確定する（ドラフトを持たない）

```mermaid
erDiagram
    dtb_customer ||--o{ dtb_order : "customer_id"
    dtb_order ||--o{ dtb_order_item : "order_id"
    dtb_order ||--o{ dtb_shipping : "order_id"
```

新規テーブルも無し。`place_order(items[], payment)` が
`dtb_order` / `dtb_order_item` / `dtb_shipping` を 1 トランザクション
で作る。

| 観点 | 評価 |
| --- | --- |
| スキーマ変更 | 不要 |
| 原子性 | 最も強い（途中状態が存在しない） |
| 検証の集約 | 金額上限・銀行振込限定・在庫を 1 箇所に書ける |
| 確認 UX | **弱い**。1 回の呼び出しがそのまま発注になる。ChatGPT が引数を組み立て間違えると、確認画面なしで注文が確定する |
| 長所 | 実装が小さく、失敗しても何も残らない |

---

## 4. 推奨: 案 C（2 段階 + 専用ドラフトテーブル）

案 A の「途中で積める」と案 B の「確定は 1 トランザクション」を、
**専用テーブルで分離して**両立させる。

```mermaid
erDiagram
    dtb_customer ||--o{ plg_ai_chat_assistant_order_draft : "customer_id"
    plg_ai_chat_assistant_order_draft ||--o{ plg_ai_chat_assistant_order_draft_item : "draft_id"
    dtb_product_class ||--o{ plg_ai_chat_assistant_order_draft_item : "product_class_id"
    plg_ai_chat_assistant_order_draft ||--o| dtb_order : "確定時に生成"

    plg_ai_chat_assistant_order_draft {
        int id PK
        int customer_id FK "OAuth トークンの会員"
        string token_hash "AI に返す一度きりの鍵（SHA-256）"
        smallint payment_id FK "銀行振込のみ許可"
        smallint pref_id FK
        string addr01
        string addr02
        numeric subtotal "prepare 時点の提示額"
        numeric delivery_fee_total
        numeric charge "決済手数料（提示額の一致検証に必要）"
        numeric tax "税額（同上）"
        numeric total
        datetime expires_at "15 分"
        smallint status "prepared / placed / expired"
        string order_no "確定した受注の注文番号（確定前は NULL）"
        string channel "mcp_direct / mcp_gateway（確定前は NULL）"
        datetime create_date
        datetime update_date
    }
    plg_ai_chat_assistant_order_draft_item {
        int id PK
        int draft_id FK
        int product_class_id FK
        numeric quantity
        numeric unit_price "prepare 時点の提示額"
    }
```

流れ:

```mermaid
stateDiagram-v2
    [*] --> prepared: prepare_order(明細)
    prepared --> prepared: prepare_order やり直し（同じ会員の古い行は失効）
    prepared --> placing: place_order(token) が排他を取る
    placing --> placed: 注文作成が成功
    placing --> prepared: 失敗（ロールバックしてやり直せる）
    prepared --> expired: 15 分経過（または新しい prepare）
    placed --> [*]
    expired --> [*]
```

`placing` は実装上の排他フラグ（条件付き UPDATE で 1 行取れた側だけが続行する）。
並行リクエストで注文が 2 件できるのを防ぐために追加した。

確定（`placed`）にするときに、受注の `order_no` と注文の経路 `channel` を一緒に記録する
（`Repository/OrderDraftRepository::markPlaced()`）。

- `order_no`: 作成した受注の注文番号。管理画面のレポートはこの列で `dtb_order` を結合し、
  MCP 経由の注文の件数・売上・キャンセルを集計する。
- `channel`: `mcp_direct`（ChatGPT / Claude 等の MCP 直接接続）または `mcp_gateway`
  （ChatGPT プラグインのゲートウェイ経由）。MCP の `/mcp` は `X-Ec-Cube-Client: gateway`
  ヘッダで判定する（ヘッダなしは直接接続）。

### なぜ専用テーブルか

| 判断 | 理由 |
| --- | --- |
| `dtb_cart` を使わない | ブラウザのカートと混ざらない。`CartService` のセッション前提にも縛られない |
| 金額を draft に保存する | 提示した金額と発注金額を一致させる。`place_order` 時に再計算して差があれば**エラーで作り直させる**（金額のすり替えを防ぐ） |
| `token_hash` を持つ | AI に返すのは生の token だけ。二重実行は「同じ token は 1 回だけ」で防ぐ（冪等性） |
| `expires_at` を持つ | 途中離脱したドラフトを 15 分で失効させ、行が溜まらないようにする |
| 在庫をここで押さえない | EC-CUBE 本体と同じ規則（在庫の減算は確定時の `PurchaseFlow`）。押さえると「カートに入れたまま在庫が消える」別の問題が増える |
| `charge` / `tax` も保存する | `place_order` の金額一致検証を `total` だけで行うと、手数料や税の内訳が変わったケースを「一致」と誤判定する。5 つの金額（`subtotal` / `delivery_fee_total` / `charge` / `tax` / `total`）を突き合わせる |
| 氏名・電話番号はドラフトに持たない | 確定時に `Customer` から取る。個人情報の複製を増やさない |

### `place_order` がやること（1 トランザクション）

1. `token_hash` と `customer_id` で draft を引く（他人の token は引けない）
2. `status = prepared` かつ `expires_at > now` を確認
3. 商品クラスの在庫・販売制限・公開状態を再検証
4. 明細ごとの数量・税抜単価が提示時（`OrderDraftItem`）と一致するか確認する
5. 送料・税・合計を再計算し、draft の提示額と一致するか確認
6. `dtb_order` / `dtb_order_item` / `dtb_shipping` を作る
   - `Payment` は **管理者が設定した 1 件**（`plg_ai_chat_assistant_config.mcp_order_payment_id`）を使う。
     未設定・非表示・`Cash` クラスでない・その配送の `findAllowedPayments()` 対象外なら注文を作らない（§6 の決定を参照）
   - **`order_no` は `PurchaseFlow::validate()`（`OrderNoProcessor`）が採番する。そのため id が必要で、
     `persist()` だけでは足りない（`Order` の id は IDENTITY 採番で `flush()` 時に確定する）。
     在庫減算は `prepare()`、状態更新は `commit()` で、いずれも `validate()` の後。
   - `pre_order_id` は設定しない（UNIQUE 列に空文字を入れると 2 件目で衝突する）
   - 1 注文の明細は **同じ販売種別（SaleType）** に限る（店頭も販売種別ごとに配送を作るため）
7. draft を `placed` にする（失敗時は `prepared` に戻し、部分書き込みをロールバックする）

金額上限（5 万円・`rule_min` / `rule_max`）と支払方法の検証は、受注を作る
6 の手前（`apply()` の前）に draft の金額で行う。受注作成・在庫減算をしてから
上限超過に気付くのを避けるため。`apply()` の後は再計算額と draft の 5 金額の
一致確認だけを行う。`prepare_order` でも同じ検証をして早めに失敗させるが、
**確定時の再検証が正**。

入れ子トランザクション（EC-CUBE のリクエストトランザクションの中）では、
自前の処理を savepoint で括る。失敗時は自分の savepoint まで巻き戻し、
外側のトランザクションを生かして監査ログを記録できるようにする。

---

## 5. 実装前に見つかった不具合（修正済み）

`get_order_history` を実注文で確認したところ、`order_no = ''`・
`order_status_id = 8`（購入処理中）の受注が履歴に並んでいた。

- 原因: `OrderRepository::findBy(['Customer' => ...])` をそのまま使っていた
- EC-CUBE 本体の規則: マイページは `incomplete_order_status_hidden`
  （`Eccube\Doctrine\Filter\OrderStatusFilter`）を有効化して隠す
- 修正: 同じフィルタを取得中だけ有効化し、終わったら元に戻す
  （`ProductToolExecutor::withoutIncompleteOrders`）

マスキングではない点が重要で、購入処理中の受注は**そもそも注文番号を
持たない**ため、`get_order_detail` でも引けない。

---

## 6. 決定事項と保留（2026-12-05 時点）

案 C で実装する。実装範囲を確定させるため、未決だった点は次のように
決めた。

| 論点 | 決定 | 理由 |
| --- | --- | --- |
| 複数配送 | **1 配送のみ**（届け先は会員の既定の 1 件。引数では受け取らない） | `dtb_order_item.shipping_id` があるのでスキーマ上は複数配送にできるが、AI が組み立てる引数が一気に複雑になる。まず 1 配送で通し、必要になったら `Shippings[]` へ拡張する |
| ポイント利用 | **0 固定**（`use_point` は使わない） | 残高は prepare と place の間で変わりうる。固定にすれば「提示額と確定額が違う」経路を減らせる。加算ポイントは `PurchaseFlow` に任せる |
| クーポン・値引き | **なし**（`discount` は 0） | 割引の適用条件を AI に決めさせない |
| 届け先 | 会員の既定の届け先を使う（`shipping` 引数は設けない）。無い会員は `prepare_order` で弾く | `dtb_shipping` の必須項目が埋まらないため。注文者住所と届け先が食い違わないよう、上書き引数は持たない |
| `add_to_cart` | **出さない** | 案 C では `prepare_order` 1 回でドラフトができる。会話で 1 品ずつ足したい場合だけ、draft を更新するツールを後から足す |
| 支払方法 | **管理者が設定した 1 件**（`Config::mcp_order_payment_id`）。AI にも名前推定にも決めさせない | 検証環境の `dtb_payment` は 4 件とも `method_class = Eccube\Service\Payment\Method\Cash`（郵便振替・現金書留・銀行振込・代金引換）で、**クラスでは銀行振込を特定できない**。名前照合を実行時の判断に戻さないため、保存された ID を正本にする |
| 支払方法の実行時検証 | `prepare` / `place` の両方で、①設定済み ②`Payment` が取得でき `visible` ③`method_class` が `Cash` ④実際に選ばれる配送（`sort_no` 最上位）の `findAllowedPayments()` 対象 ⑤`rule_min` 以上かつ `rule_max` 以下 ⑥5 万円以下 — すべてを満たすこと | place は prepare 後に設定が変わる場合に備えて必須。上限はプラグインの 5 万円と `rule_min`/`rule_max` の**両方**を満たす必要がある |
| 支払方法の候補（管理画面） | 各 visible 配送に紐づく `Cash` 支払方法の**和集合** | 積集合（`findAllowedPayments()`）にすると、販売種別が複数ある店舗で「全販売種別に共通の支払方法」しか候補に残らない |
| 代引 | **管理者が明示的に選べば許可**（名前で除外しない） | 実行時の判断から名前推定を排除する。危険性（発送が先、入金前出荷）は `Documents/ADMIN_MANUAL.md` の警告で伝える |
| 支払方法の設定不備の応答 | 汎用文言（`Ordering is not available on this shop.`）+ 詳細はログのみ | 設定ミスを AI 経由で晒さない。在庫・上限・金額変更は区別できる文言を返す（次の行動が違うため） |
| 支払方法の上限 | `rule_min` / `rule_max` は **手数料込みの `total`** で判定する | 店頭（`OrderType::filterPayments`）と同じ式。`findAllowedPayments()` は金額を見ないため、ここで見ないと店頭では選べない支払方法で注文できてしまう。`rule_min` 未満は `Order total is below the payment limit.`、`rule_max` 超過は `Order total exceeds the payment limit.` |
| 販売種別 | **1 注文 1 SaleType**（混在は `prepare_order` で弾く） | `OrderHelper` は SaleType ごとに `Shipping` を作る。混在を許すと「1 配送のみ」の前提が崩れる |
| 外部キー | 張らない（`PlatformDdl` に手段が無く、既存マイグレーションも張っていない） | 孤児行は `customer_id` 条件で無害。DB 間の差分を増やさない |
| ドラフトの `placing` 状態 | 追加する（4 状態） | 並行リクエストで注文が 2 件できるのを条件付き UPDATE で防ぐ。失敗時は `prepared` に戻す |

保留（実装後に判断）:

- 複数配送・ポイント利用を解禁するか
- 届け先を指定して変える拡張（`shipping` 引数）を解禁するか。現状は会員の既定の届け先のみ
- ドラフトの保持期間（15 分）が実際の会話の長さに足りるか
- 支払方法の設定を店舗ごとの複数（例: 振込と代引を両方許可）に広げるか。現状は 1 件固定
