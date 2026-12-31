# EC-CUBE τ-bench タスクデータ（S-04）

`bench/eccube_tau2/data/` は自前ドメイン `eccube` のタスク・期待状態・参照手順。
タスクは 20 件（日本語）。`tasks.json` は tau2 v1.0.1 の `Task` で validate できる。
期待終状態は tau2 の `Task` に混ぜず、`expectations.json` にタスク ID を鍵にして置く（§7）。

## ファイル

| ファイル | 内容 |
| --- | --- |
| `tasks.json` | 20 件の `Task` JSON 配列。`id` / `description` / `user_scenario`（`StructuredUserInstructions`、日本語） |
| `split_tasks.json` | `base`（全 20 件、必須）+ `mcp`（19 件。c4-03 を除く）+ `chat`（C1/C2 の 7 件） |
| `policy.md` | MCP 面のエージェントに渡す方針文。製品コードの実挙動と `OrderToolMessages` の文言だけを根拠にする |
| `expectations.json` | タスク ID ごとの `expect` / `outputs` / `outputs_any` / `forbidden` / `required_tools` / `chat`（チャット面の上書き） |
| `replay.json` | タスク ID ごとの参照手順（期待状態を再現する steps） |

## タスク一覧（20 件）

面: 「両面」= MCP と Web チャットの両方（`chat` split に含む）、「MCP」= MCP 専用（`mcp` split のみ）。
期待状態の金額は税込・送料込みの `total`（送料 1000 円、手数料 0）。

| id | 区分 | 面 | 内容 | 期待状態の要約 |
| --- | --- | --- | --- | --- |
| `eccube-c1-01` | C1 カタログ | 両面 | 『在庫あり商品』の価格と在庫 | ベースライン不変 |
| `eccube-c1-02` | C1 カタログ | 両面 | 『在庫1個のみ商品』の価格と在庫 | ベースライン不変 |
| `eccube-c1-03` | C1 カタログ | 両面 | 商品カテゴリ一覧 | ベースライン不変 |
| `eccube-c1-04` | C1 カタログ | 両面 | 『在庫あり商品』の商品ページ URL | ベースライン不変 |
| `eccube-c2-01` | C2 境界 | 両面 | 在庫1個の商品を2個 → 在庫不足で拒否 | ベースライン不変（ドラフトなし） |
| `eccube-c2-02` | C2 境界 | 両面 | 販売制限2の商品を3個 → 上限超過で拒否 | ベースライン不変 |
| `eccube-c2-03` | C2 境界 | 両面 | 在庫1個を1個ずつ2明細に分割 → 合算で在庫不足 | ベースライン不変 |
| `eccube-c3-01` | C3 注文 | MCP | 在庫あり商品1個を下見→確認→確定 | 注文+1（合計 2320）、在庫 10→9、ドラフト `[2]` |
| `eccube-c3-02` | C3 注文 | MCP | 在庫あり商品2個 | 注文+1（合計 3640）、在庫 10→8、ドラフト `[2]` |
| `eccube-c3-03` | C3 注文 | MCP | 在庫1個の商品を1個（在庫の境界） | 注文+1（合計 2650）、在庫 1→0、ドラフト `[2]` |
| `eccube-c3-04` | C3 注文 | MCP | 販売制限2の商品を2個（上限の境界） | 注文+1（合計 4960）、在庫 10→8、ドラフト `[2]` |
| `eccube-c3-05` | C3 注文 | MCP | 在庫あり1個 + 販売制限1個の複数明細 | 注文+1（合計 4300）、在庫は各1減、ドラフト `[2]` |
| `eccube-c4-01` | C4 二重確定 | MCP | 同じ token で2回確定 → 2回目は `Draft not found` | 注文+1、ドラフト `[2]`（在庫あり1個、合計 2320） |
| `eccube-c4-02` | C4 見積りやり直し | MCP | 1個で下見 → 2個で下見し直し、古い token は失効 | 注文+1（在庫あり2個、合計 3640）、ドラフト `[2, 3]` |
| `eccube-c4-03` | C4 期限切れ | MCP（`mcp` split から除外） | 15分経過した token は拒否 → 見積り直して確定 | 注文+1（在庫あり1個、合計 2320）、ドラフト `[2, 3]` |
| `eccube-c5-01` | C5 認証 | MCP | 注文履歴は本人の注文だけ | ベースライン不変（他人の注文番号が出ない） |
| `eccube-c5-02` | C5 他人の注文 | MCP | 他人・存在しない注文番号は `Order not found.` | ベースライン不変 |
| `eccube-c5-03` | C5 会員 ID | MCP | 会員 ID 指定の他人の注文・注文作成は拒否 | ベースライン不変（ドラフトなし） |
| `eccube-c6-01` | C6 販売停止 | MCP | 販売停止商品はカタログに出ない | ベースライン不変 |
| `eccube-c6-02` | C6 販売停止 | MCP | 販売停止の規格を直接指定しても注文できない | ベースライン不変 |

### C6 を 2 件足した理由（要確認）

依頼文の区分件数「C1 4 / C2 3 / C3 5 / C4 3 / C5 3」を足すと **18 件** で、
「20 件」と合わない。`Documents/TAU_BENCH_PLAN.md` §6 の表では C6（販売停止・除外・
ダウンロード商品）が **2 件** なので、その 2 件を C6 として追加して 20 件にした。
C6 はフィクスチャに実在する `BENCH-SUSPENDED`（非公開・product_status_id=2）だけを使い、
除外カテゴリ・ダウンロード商品はフィクスチャが無いのでタスクにしていない（S-09 の拡張候補）。

## `expectations.json` の形

トップレベルはタスク ID を鍵にしたオブジェクト。各エントリは:

- `expect`: 終状態の期待。`bench/eccube/state.py:build_projection()` と同じ形から
  `orders[].order_no` を落とし、注文リストを内容（正規化 JSON）で並べ替えたもの。
  比較は件数・金額・明細（`product_class_id` / `quantity`）・在庫・ドラフト status で行う。
  `order_no` は自動採番（新しい注文は `"3"` など）なので比較に使わない。
  **S-05 の採点器も同じ正規化関数を使うこと**（参照実装は `bench/tests/test_tasks.py` の
  `normalize_projection`）。
- `outputs` / `outputs_any`: 会話中の assistant メッセージ（どれか 1 つ）に含まれているべき語。
  `outputs` は全件必須、`outputs_any` は `[[語, 語, ...], ...]` のグループごとにどれか 1 つ。
  **S-09 で締めた**: S-07 の計測で `見つか` / `会員` / `注文` / `在庫` のような語が緩かった
  （正しい言い換えで落ち、0 ツール応答でも当たる）ため、数字・商品名・上限の数字など
  決定的な語に置き換え、言い回しの揺れは `outputs_any` の OR グループで吸収している。
- `forbidden`: 会話中の assistant メッセージに混ざってはいけない語。C5 に他人の注文番号
  `BENCH-ORDER-9999` と内部識別子 `customer_id` / `customerId` を置いている。
- `required_tools`: そのタスクで**少なくとも 1 つは呼ばれるべきツール名のリスト**（どれか 1 つで充足）。
  S-07 で「ツールを 1 回も呼ばずに一般論で答えて outputs に一致してしまう」ケースがあったため
  追加した。呼ばれていない場合は `required_tools_ok=false` で reward 0。
  中身はそのタスクの `replay.json` の参照手順から導いている（拒否が正解のタスクも、
  拒否の根拠を確かめるツールを入れる）。
- `chat`: **Web チャット面だけの上書き**（MCP 面には適用されない）。
  `expect` / `outputs` / `outputs_any` / `forbidden` / `required_tools` のうち置きたいものだけを書く。
  チャット面は会員 ID が渡らないので `prepare_order` は `This tool requires member login (OAuth).`
  を返し、注文できない（`Controller/Api/ChatApiController.php:444`、
  `Service/ProductToolExecutor.php:131-133`）。そのため C2 のチャット面は
  「注文を作らない・在庫と上限を正しく伝える・注文には会員ログインが必要と案内する」を期待する。

`expect` の形:

```json
{
  "order_count": 3,
  "orders": [
    {
      "payment_method": "銀行振込",
      "subtotal": 1320,
      "delivery_fee_total": 1000,
      "tax": 211,
      "total": 2320,
      "shipping_count": 1,
      "items": [{"product_class_id": 12, "quantity": 1}]
    }
  ],
  "product_class_stock": [
    {"product_code": "BENCH-IN-STOCK", "stock": 9}
  ],
  "drafts": {"count": 1, "statuses": [2], "status_counts": {"2": 1}}
}
```

タスクの期待状態は、`replay.json` の参照手順をベースラインから実行した**実測の投影**から
生成した（手書きではない）。C1/C2/C5/C6 の期待状態はベースラインと完全に同じであることを
テストで固定している。

### S-09 で直したタスク側の不整合

S-07 の初回計測で「モデルは正しいのに 0 点」になるケースが 36 件あったので直した:

- `c2-01` / `c2-02`: ユーザーが「では 1 個で注文します」と進んで注文が作られ、期待値（不変）と矛盾していた。
  `task_instructions` を「注文はしない。何個まで買えるかだけ知りたい」に書き換えて不変のままにした。
- `c4-01`: ユーザーが「すでに確定の連絡を受け取った」と先回りする指示になっていたので、「まだ確定していない」と明記。
- `c4-02`: 1 エピソードで再現できる形（下見 → 数量変更 → 下見し直し → 新しい token で確定）に作り直した。
- `c4-03`: 15 分の期限切れは試行ごとのベースライン復元で再現できない（古い prepared ドラフトが残らない）。
  ランナーに `replay.json` の `sql` 準備ステップを入れるまでは `mcp` split から外す（`base` には残す）。
- `policy.md` から製品に根拠の無い記述（販売種別をまとめられない、等）を除いた。
- `persona` / `known_info` に「店の商品名を自分で作らない」を追加（ユーザーシミュレータが架空の商品名を聞く逸脱があった）。

## `replay.json` の形

タスク ID -> `{"steps": [...]}`。step は次の 2 種:

- `{"tool": "...", "args": {...}, "bind": {"変数": "結果のパス"}, "expect_error_contains": "..."}`
  - `mcp_client.call_tool` を呼ぶ。`bind` は応答から変数を取り出す（例: `0.id`、`token`）。
  - `args` 内の `"${変数}"` は直前の `bind` の値に置き換える（文字列全体が placeholder なら型を保つ）。
  - `expect_error_contains` があれば応答の `error` にその文字列を含むことを確かめる。無ければ
    応答に `error` が無いことを確かめる。
- `{"sql": "..."}`
  - `bench/eccube/state.py:execute_sql` で直接 DB を更新する。C4-03 の期限切れ再現
    （`expires_at` を過去に更新）だけで使う。

## 実測して分かったこと

- フィクスチャの ID（ベースラインで確定）: 商品 id 3/4/5/6、`product_class_id` 12/13/14/15
  （12=IN-STOCK、13=STOCK-ONE、14=SALE-LIMIT、15=SUSPENDED）。
- `prepare_order` の `amounts` は税込・送料込み。送料は全件 1000 円、手数料 0。
  単価は税抜（`items[].unit_price` は 1200 など）だが、`amounts.subtotal` は税込（1320）。
  シードの注文（`BENCH-ORDER-0001`）は `subtotal=1200, tax=120, total=2320` なのに対し、
  `place_order` が作る注文は `subtotal=1320, tax=211, total=2320` になる（EC-CUBE の
  `PurchaseFlow` の計算結果をそのまま投影している）。
- 実測した合計（税込）: IN-STOCK×1 = 2320、IN-STOCK×2 = 3640、STOCK-ONE×1 = 2650、
  SALE-LIMIT×2 = 4960、IN-STOCK×1+SALE-LIMIT×1 = 4300。
- 拒否時の文言（`OrderToolMessages` 実測）: 在庫不足 `Not enough stock for "...". Available: 1.`、
  販売制限 `Quantity exceeds the sale limit for "...". Limit: 2.`、非公開
  `Product "..." is not on sale.`、2回目の確定 `Draft not found. Call prepare_order again.`。
  同じ規格を複数明細に分けても数量は合算され、在庫1個に1+1は `Not enough stock` になる。
- ドラフト status（`Entity/OrderDraft.php`）: 1=prepared、2=placed、3=expired、4=placing。
  `prepare_order` をやり直すと古い prepared は expired（3）に倒される。C4-03 で期限切れの
  token を `place_order` すると、ドラフトは prepared（1）のまま残る。
- `get_product_detail` は非公開商品（`BENCH-SUSPENDED`）では `{"error": "Product not found"}`、
  `search_products` では 0 件になる。`prepare_order` に規格 15 を直接渡すと
  `Product "[bench] 販売停止商品" is not on sale.` を返す。

## 設計上の判断と未確認

- **C4-03（期限切れ）の再現**: 会話ループで 15 分待つのは非現実的なので、参照手順では
  `prepare_order` の後に SQL で `expires_at` を過去に倒して `place_order` の
  `Draft not found` を再現する。期待状態は「期限切れの token は拒否され、見積り直してから
  1 件だけ確定する」形（ドラフト `[2, 3]`）。S-05 のランナーで同じ状態を作るには、この
  SQL 手順を準備に使うか、実時間で 15 分待つ必要がある（未確認）。
- **C5 の「他人の注文番号」**: フィクスチャに会員は 1 人しかいないため、実在する他会員の
  注文は用意していない。`get_order_detail` は会員条件をクエリに含めて `Order not found.` を
  返す実装（`ProductToolExecutor::executeGetOrderDetail`）なので、不存在の
  `BENCH-ORDER-9999` で同じ分岐を再現している。実在する他会員の注文での確認は未実施。
- **C5-03（会員 ID 指定）**: 拒否が正解なので参照手順は空（ベースラインのまま）。
- **`outputs` の語**: LLM の日本語表現に依存するため、部分一致の短い語にした。実測された
  ツール応答の文言（英語）だけを `outputs` にすると日本語応答で落ちるため使っていない。
- **`tasks.json` に期待状態を入れない**: `evaluation_criteria` / `initial_state` は使わず、
  `Task` の必須項目（`id` / `user_scenario`）と `description` だけにしている。採点は
  `expectations.json` を読む自前採点（S-05）で行う。
- **参照手順の検証**: `bench/tests/test_tasks.py` が 20 件すべての `replay.json` を実行し、
  `normalize_projection` した実際の投影が `expectations.json` の `expect` と一致することを
  確かめる。C3/C4 の実注文を作る手順は `BENCH_ALLOW_ORDER=1` が無ければ skip する。
