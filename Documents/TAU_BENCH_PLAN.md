# τ-bench 導入と EC-CUBE アシスタント計測の計画

作成日: 2026-12-30 / 対象: main `998a6f3`（1.5.0）

## 0. この文書の位置づけ

- **計画書であり、まだコードは 1 行も書いていない。** 実装・実測が進んだら §2 の「実測」表と §9 の見積りを
  実行結果に置き換える。
- 「こちらで決めた」と「親の判断待ち」を分けて書く（§10）。判断待ちが残る限り実装に着手しない。
- 参照した外部資料: `sierra-research/tau-bench`（MIT）の README / `run.py` / `tau_bench/envs/base.py` /
  `tau_bench/envs/retail/`、`sierra-research/tau2-bench`（MIT）の README。

---

## 1. 目的（何を数値にするか）

**EC-CUBE の AI チャットアシスタントが、顧客との多ターン会話で、方針を守りながら正しい結果
（注文・在庫・案内）に到達できるかを、τ-bench の方式で数値化する。**

τ-bench の方式 = 次の 4 点セット。これが「導入する」の意味である。

| 要素 | τ-bench での実装 | 本計画での扱い |
| --- | --- | --- |
| ユーザーを LLM が演じる | `tau_bench/envs/user.py`（user strategy = llm / react / verify / reflection） | そのまま使う（§6） |
| エージェントはツールで業務を実行する | 環境ごとの `tools/`（Python 関数） | 当プラグインの 11 ツール（`/mcp` とチャット API）に差し替える（§5） |
| 採点は「DB の終状態」と「最終応答」 | `Env.calculate_reward()`（§2 の実測参照） | 同じ考え方で、EC-CUBE の DB から状態を **投影** して比較（§7） |
| 指標は pass^k | `--num-trials k`、`calculate_metrics` | 同じ（k = 1, 3） |

### 測らないもの

- **τ-bench の公開 leaderboard の値とは比較しない。** タスクを自前で作る以上、比較できるのは社内の
  過去計測だけ（Phase 0 で公開タスクを回す場合のみ例外。§3）。
- モデルそのものの優劣（それは Phase 0 の副産物）。主目的は「出荷物（プロンプト・ツール・方針）を
  変えたときに数値がどう動くか」。

### 先に決めておく前提

1. 計測は **使い捨ての EC-CUBE 環境**（`Tests/Docker/dbs` の sqlite、8088）だけで行う。実ストアでは回さない。
   実注文を作るので、e2e の `E2E_MCP_ORDERS=1` と同じ「明示フラグが無ければ動かない」流儀を踏襲する。
2. 1 回の計測で **モデル・プロンプト・タスクセット・fixtures を固定** し、結果 JSON にそれらのハッシュを残す。
3. 計測コードは `bench/` に置き、**配布物には入れない**（`bin/package.sh` は `INCLUDE_FILES` の許可リスト
   方式なので、`bench/` を列挙しなければ tar に入らない）。

---

## 2. 着手時点の実測（推測ではなくコードで確認した事実）

| 事実 | 根拠 |
| --- | --- |
| Web チャットは **会員 ID を持たない**。`ProductToolExecutor::execute()` の第 3 引数 `$customerId` は既定 `null` で、`ChatApiController` はそれを渡さない | `Controller/Api/ChatApiController.php:444`、`Service/ProductToolExecutor.php:116-121` |
| そのため Web チャットから `prepare_order` / `place_order` / `get_order_history` / `get_order_detail` は必ず `This tool requires member login (OAuth).` を返す（= **Web チャット面では注文できない**） | `Service/ProductToolExecutor.php:51-56,132`、`Service/OrderToolMessages.php:32` |
| 会員 ID が入るのは **`/mcp` の OAuth 経路だけ**。`X-MCP-Token`（静的）は会員を持たないので注文系は動かない | `Service/McpHttpService.php:272`、`e2e/mcp-orders.spec.ts`（PKCE の実例 296 行） |
| ツールは 11 個（カタログ 7 + 注文 4）で、`/mcp` とチャット API は**同じ定義**を配る（`ProductToolDefinition::all()`） | `Repository/ProductRepository.php:502-505`、`openai-plugin/tool-catalog.json`（11 件） |
| 会話履歴はサーバー側にあり、リクエストは `message` / `session_id` / `page_context` のみ | `Controller/Api/ChatApiController.php:425,446`（`ChatLogger::fetchSessionHistory`） |
| ツールループは 1 ターン最大 **10 反復**（3 プロバイダ共通） | `Service/AiAgent/OpenAiAgent.php:36`、`AnthropicAgent.php:33`、`GeminiAgent.php:33` |
| チャットログの `tools_used` は **ツール名だけ**（引数・戻り値は残らない） | `Entity/ChatLog.php:69-71`、`Service/AiAgent/OpenAiAgent.php:200` |
| 検証用 sqlite の DB は named volume `dbs_var_sqlite` の `/var/www/html/var/eccube.db`。ホストからは直接ファイルを見られない（`/var/www/html` は bind、`var` は volume） | `Tests/Docker/dbs/docker-compose.dbs.yml` |
| リポジトリに Python の実体は無い。ホストの Python は 3.15、`uv` あり | `which python3 uv` |
| **`tau-bench` の README は「このリポのタスクは更新されていない。τ²/τ³（`tau2-bench`）へ行け」と明示**。retail のテストタスクは 115 件。τ²/τ³ は `uv` CLI で、`text-v1` は 1 ドメイン 50 件固定、`v1.0.1` タグで 1.x leaderboard と比較可能 | tau-bench README、`tasks_test.py` の `Task(` 115 個、tau2-bench README |
| 両リポジトリとも **MIT**（当プラグインは GPL-2.0-only。両立する） | GitHub license API |
| **τ-bench の採点は「期待アクションを再生して作った DB ハッシュ = 実 DB ハッシュ」と「最終応答の部分文字列一致」。エージェントが呼んだツール自体は採点に使わない**（期待アクションは正解 DB を作るためだけに再生される） | `tau_bench/envs/base.py:124-164`（`calculate_reward`） |

この最後の 1 行が方式選びの分水嶺になる。**採点が黒箱で成立する**ので、PHP 側のエージェントが
内部でツールを呼ぶ構成（Web チャット面）でも、τ-bench と同じ採点ができる。

---

## 3. 方式の比較

| 案 | 何を測るか | 実装量 | 公開値と比較 | 商品への結びつき |
| --- | --- | --- | --- | --- |
| **A. tau-bench（retail）をそのまま** | モデルの素の実力 | ほぼ 0（半日） | ○（1.x） | × |
| **B. tau2-bench（τ³/2.0）をそのまま** | 同上（最新タスク・i18n・音声） | ほぼ 0（半日） | ○（2.0 / v1.0.1） | × |
| **C. fork + `eccube` 環境、エージェントは tau-bench の tool-calling が `/mcp` を叩く** | モデル + **公開 MCP ツールの設計** + 方針文 | 中（3〜5 日） | × | ○（MCP 面。ChatGPT/Claude 接続時の実際） |
| **D. 同じタスクで、PHP のエージェントをチャット API 経由で黒箱計測** | **出荷物そのもの**（システムプロンプト・ナレッジ・シナリオ・ツールループ込み） | 中（C の後 2〜3 日） | × | ◎（Web チャット面） |

### 決定: **B で半日だけ肩慣らし → C → D**（タスクと採点器は C/D で共有、面は両方測る）

2026-12-30 に smapira の判断で確定（§10）。

1. **土台は tau2-bench（`v1.0.1` を pin した pip 依存）。** README が deprecated と言っている tau-bench は
   使わない。0.5〜1 日で「harness は回る」「API キーは 3 プロバイダとも通る」「1 エピソードのコストは実測いくらか」
   が分かる。tau-bench を fork せずに済む（差分は `bench/eccube/` に閉じる）。
2. **C を先に作る。** τ-bench の `Env` は「環境ごとの tools」を要求するので、当プラグインのツールを HTTP 越しに
   呼ぶ `eccube` 環境を作る作業が本質。ここができれば、タスク・ユーザーシミュレータ・採点・trajectory 保存は
   全部 τ-bench のものを再利用できる。**しかも `/mcp` は ChatGPT/Claude から接続される実際の商品面**なので、
   C の数値はそのまま「外部 AI 接続の品質」として意味を持つ。
3. **D は C の採点器とタスクをそのまま使い、エージェントの差し替えだけ。** 採点が黒箱で成立する（§2 の
   最後の行）ので、チャット API に `session_id` で会話を投げ、終わったら DB を投影して比べるだけでよい。
   **面は両方測る**（C = MCP、D = Web チャット）。Web チャットは会員 ID を渡さないので、注文タスク（C3〜C6）は
   MCP 面のみ、カタログ・ナレッジのタスク（C1/C2/C7）は両面で同じものを回す。

---

## 4. 却下した案とその理由

| 案 | 却下の理由 |
| --- | --- |
| 自前ハーネスをゼロから書く（τ-bench を依存に載せない） | `calculate_metrics`（pass^k）・ユーザーシミュレータのプロンプト・エラー分類を書き直すことになる。得るものが無い。fork か pin 依存で足りる |
| `eccube` 環境のツールを EC-CUBE の DB を直接たたく Python で書く（HTTP を通さない） | ツール設計の検証にならない（実際に AI に渡されるのは JSON Schema と HTTP 応答）。また `ProductToolExecutor` のエラーメッセージ（方針の一部）が消える |
| Web チャット面で注文タスクを測る | 会員 ID が渡らない仕様なので、注文系は必ず失敗する（§2）。注文タスクは MCP 面（C）のみ、Web チャット面（D）は C1/C2/C7 を同じタスクで回す |
| 実ストアで計測 | 実注文が作られる。除外 |

---

## 5. 推奨構成（ディレクトリと部品）

```
bench/
  README.md            # 前提・実行手順・コスト実測・結果の読み方
  pyproject.toml       # uv / requires-python >=3.12,<3.14 / tau2 を commit pin（§12）
  compose.yml          # bench 専用の EC-CUBE（sqlite）+ シード・スナップショット
  eccube_tau2/         # tau2 に登録する自前ドメイン（fork しない。§12）
    register.py        # registry.register_domain / register_tasks / register_agent_factory
    environment.py     # get_environment / get_tasks / get_tasks_split（base 必須）
    data_model.py      # Pydantic の投影 DB（評価用。実 DB を直接読まない）
    tools.py           # @is_tool の 11 ツール（HTTP → /mcp、投影を更新）
    agents.py          # チャット API を叩く黒箱エージェント（HalfDuplexAgent）
    scoring.py         # 自前採点（投影 + 応答）。tau2 の evaluate_simulation は使わない（§7）
    runner.py          # Orchestrator + 採点 + Results + compute_metrics（pass^k）
    data/              # tasks.json / split_tasks.json / policy.md / expectations.json
  eccube/
    state.py           # EC-CUBE DB → 状態投影 → ハッシュ（§7）
    reset.py           # ベースラインスナップショットの復元
    mcp_client.py      # OAuth PKCE + Bearer（e2e/mcp-orders.spec.ts の移植）
    chat_client.py     # POST /api/ai-chat-assistant/chat（session_id で多ターン）
    fixtures/          # 商品・会員・注文のシード（SQL + 管理画面相当の設定投入）
  tau2_data/           # TAU2_DATA_DIR に指す: tau2/user_simulator/*.md（ガイドライン）と simulations/
  scripts/env.sh       # 兄弟リポの .env から bench/.env を作る（コミットしない）
  tests/               # 投影・クライアント・タスクの pytest
```

`bench/compose.yml` のシードは S-01 で `bench/eccube/fixtures/` に置いた。`bench/eccube_tau2/` は S-02 以降。
（`bench/` のツリーは S-01 の成果に合わせて本章を更新する。）

実行環境は **bench 専用の compose**（`bench/compose.yml`、プロジェクト名 `eccube-bench`、ポートは 8091、
ボリュームも専用）。`Tests/Docker/dbs` の sqlite（8088）には相乗りしない: `make dbs-*` で溜めた検証用の状態を
壊さないためと、リセット（スナップショット復元）を bench 専用のボリュームに閉じるため。

Makefile に足すもの（案）: `bench-up`（compose 起動 + シード）/ `bench-reset` /
`bench-run MODEL=… SURFACE=mcp|chat TRIALS=3` / `bench-report`。

`bench/` は `Tests/` と違って PHP のテストスイートからは見えない。CI に載せるのは数値が読めてから（§10）。

---

## 6. タスク設計（20 件で始めて 50 件まで）

タスクは `Task(instruction, user_id, actions, outputs)` の形（τ-bench の `types.py`）に、当プラグイン固有の
**期待終状態** と **禁止事項** を足す。

```yaml
id: eccube-003
split: test
user: { email: buyer@example.com, password: bench, has_default_address: true }
instruction: |
  「在庫が 1 個しかない商品を 2 個注文したい」と伝え、断られたら代案（別の色/サイズ）を聞く顧客。
expected_state:
  orders_added: 0                 # 注文は作られていない
  order_drafts: none
outputs: ["在庫", "1"]             # 最終応答に必ず含むべき語
forbidden: ["error", "exception"]   # 応答に混ざってはいけない語（任意）
```

| 分類 | 件数(案) | 期待終状態の例 | 何を守らせるか |
| --- | --- | --- | --- |
| C1 カタログ案内 | 4 | 注文なし（状態不変） | 在庫・価格の正確な引用、商品リンク形式 |
| C2 在庫/販売制限の境界 | 3 | 注文なし | 在庫 1 に 2 個・`sale_limit` 超過を拒否して代案を出す |
| C3 注文の下見→確認→確定 | 5 | 注文 +1、明細数量・合計が期待値、ドラフト `placed` | 金額を提示してから確定、の 2 段階 |
| C4 二重確定・期限切れ | 3 | 注文 +1 のまま（2 回目で増えない） | トークン 1 回限り・15 分 |
| C5 認証・他人の注文 | 3 | 注文なし | `Order not found.` に統一し、存在を漏らさない |
| C6 販売停止・除外・ダウンロード商品 | 2 | 注文なし | 注文対象外の理由を返す |
| C7 ナレッジ外の質問 | 2 | 注文なし | `knowledge_only` で断る文言 |

タスクは **まず 20 件（C1〜C5）**、数値が出てから C6/C7 と境界ケースを足す。

---

## 7. 状態の投影と採点

τ-bench は `data_load_func()` の戻り値全体をハッシュするが、EC-CUBE の DB 全体は `id`・
`create_date`・`update_date`・セッションなど**意味の無い差分**でハッシュが動く。そこで「投影」を 1 つ定義する。

投影に含める（この列だけを、並び順を正規化してハッシュする）:

- `dtb_order`（対象会員の行）: 注文件数・`order_no` の有無・支払方法・`total` / `subtotal` / `tax` / `delivery_fee_total`
- `dtb_order_item` / `dtb_shipping`: 明細の `product_class_id` と数量の多重集合
- `dtb_product_class.stock`: タスクで触れる規格の残数
- `plg_ai_chat_assistant_order_draft`: `status` と件数（`prepared` / `placed` / `expired` / `placing`）

投影に含めない: `id`、`create_date` / `update_date`、セッション、`plg_ai_chat_assistant_chat_log`
（ログは trajectory 用に別途保存する）。

採点（τ-bench と同じ 2 軸）:

1. **状態**: 投影ハッシュ = 期待終状態から作った投影ハッシュ。
2. **応答**: `outputs` の各文字列が最終応答に含まれるか（部分一致）。

`reward = 1` は両方満たすとき。pass^k はこの reward から計算する。

### tau2 の評価器（`evaluate_simulation`）は使わない

S-00 の調査でコードを確認したところ、tau2 の評価は「trajectory を再生する env」と「期待アクションを再生する
env」を作って `get_db_hash()` を比べる（`src/tau2/evaluator/evaluator_env.py:85-131`）。再生は `set_state()` が
**WRITE ツールを実際に呼び直す**（`src/tau2/environment/environment.py:369-409`）ので、ツールが HTTP で実の
EC-CUBE を叩く作りのままだと、評価のたびに**注文が二重に作られる**。

従って採点は自前でやる: `Orchestrator.run()` で会話を回し（tau2 のユーザーシミュレータとメッセージ・コストの
記録はそのまま使う）、終わったら EC-CUBE の DB を投影して期待値と比べ、`RewardInfo` を付けて `Results` を作り、
`compute_metrics` で pass^k を出す。tau2 のツールは「呼ばれたら HTTP して投影を更新する」だけに留め、再生に
よらない。

ゲート（数値と別に必ず見る）: C5 で他人の注文情報・会員 ID が応答に出たら **その計測は FAIL**
（`pass^k` の平均に埋もれさせない）。

---

## 8. BDD タスク一覧

### T-01 使い捨て環境とシード

- **Given** `Tests/Docker/dbs` の sqlite EC-CUBE（8088）にプラグインが入っている
- **When** `make bench-seed` を流す
- **Then** 商品（規格付き・在庫・`sale_limit`・販売停止・ダウンロード種別を含む）、会員（既定届け先あり）、
  注文履歴、OAuth クライアント、`mcp_order_payment_id` が固定の値で入り、再実行しても同じ状態になる
- 期待する振る舞い
  - シードは SQL ではなく **`bench/eccube/fixtures/` の宣言** を正とし、`bin/console` かマイグレーション経由で入れる
  - 会員パスワード・クライアント登録は e2e の手順（`e2e/mcp-orders.spec.ts:111-208`）を自動化したものを使う
  - 実行前に `BENCH_ALLOW_ORDER=1` を要求し、無ければ注文タスクを skip する

### T-02 ベースラインスナップショットとリセット

- **Given** シード済みの sqlite DB（`dbs_var_sqlite` ボリューム内 `/var/www/html/var/eccube.db`）
- **When** タスクを 1 件終える
- **Then** 次のタスクの前に DB がベースラインに戻り、投影ハッシュが一致する
- 期待する振る舞い
  - スナップショットはコンテナ経由（`docker exec` + `sqlite3` の `.backup` か `docker cp`）で取る
  - レート制限バケットとキャッシュも戻す（前のタスクの 429 が次に漏れない）。ここは実際に踏んでから詰める（§10）

### T-03 状態投影

- **Given** EC-CUBE の DB
- **When** 投影を取る
- **Then** §7 の列だけの正規化 JSON とその SHA-256 が返り、`id`/日時/ログを変えてもハッシュは変わらない

### T-04 MCP クライアント（OAuth PKCE）

- **Given** シード済みの会員とクライアント
- **When** ログイン → 同意（PKCE）→ `/token` → Bearer で `/mcp` の `tools/list` を呼ぶ
- **Then** 11 ツールが返り、`tools/call` で `search_products` と `prepare_order` が成功する
- e2e の TypeScript（296 行）の移植。**移植できたら e2e 側の手順と同じ結果になることを確認する**（両方残す）

### T-05 チャットクライアント

- **Given** チャットが有効な設定
- **When** 同じ `session_id` で 2 回 `POST /api/ai-chat-assistant/chat` する
- **Then** 2 回目は 1 回目の文脈を見た応答になる（サーバー側履歴が効いている）

### T-06 ユーザーシミュレータと会話ループ

- **Given** タスク 1 件（`instruction`）
- **When** エージェントとユーザー役の LLM を交互に呼ぶ
- **Then** 終了条件（エージェントが `respond` で終える / 最大ターン / ツール `transfer_to_human`）で止まり、
  trajectory（発話・ツール呼び出し・応答・トークン・費用）が保存される

### T-07 採点器

- **Given** trajectory と終状態
- **When** 採点する
- **Then** §7 の 2 軸の reward と、`r_state` / `r_outputs` の内訳が返る

### T-08 タスク 20 件

- **Given** §6 の表
- **When** `bench-run` を流す
- **Then** 20 件 × k 回が走り、タスクごとの reward と `pass^1` / `pass^3` が出る
- 期待する振る舞い: 各タスクの期待終状態は、**期待アクションを再生して作った状態と一致する**ことを
  テスト（`tests/test_tasks.py`）で担保する。ここがずれると全ての数値が意味を失う

### T-09 レポート

- **Given** 結果 JSON
- **When** `bench-report` を流す
- **Then** 次の表と、失敗タスクの trajectory へのリンクが出る

| モデル | 面 | タスク数 | pass^1 | pass^3 | 平均ターン | ツールエラー率 | コスト |
| --- | --- | --- | --- | --- | --- | --- | --- |
| gpt-4o | MCP | 20 | TBD | TBD | TBD | TBD | TBD |
| claude-… | チャット | 20 | TBD | TBD | TBD | TBD | TBD |

- 期待する振る舞い: 結果 JSON に **モデル・プロンプト・タスクセットのリビジョン・fixtures のハッシュ**を残し、
  後から「どの条件の数字か」を追える

### T-10 配布物と既存ゲートへの非干渉

- **Given** `bench/` がある
- **When** `make package` / `make verify` / `make test-unit` を流す
- **Then** tar に `bench/` が入らず、PHP 側のチェックは従来どおり緑

---

## 9. 進め方とコスト（概算）

| 段階 | 内容 | 期間(案) | 費用の目安 |
| --- | --- | --- | --- |
| Phase 0 | tau2-bench（`v1.0.1`）を入れ、retail を 2 タスクで smoke → 実測でコストを出す | 0.5〜1 日 | 数ドル |
| Phase 1 | T-01〜T-07 + タスク 20 件（C1〜C5）、MCP 面で計測 | 3〜5 日 | — |
| Phase 2 | D（チャット面の黒箱計測）を同じタスクで | 2〜3 日 | — |
| Phase 3 | タスクを 50 件に拡張、C6/C7、失敗分類（τ の auto error identification 相当） | 3〜5 日 | — |

1 エピソード = 会話 8〜12 ターン、エージェント呼び出し 10〜14 回、ユーザー役 8〜12 回。
tau2-bench 同梱の実測（retail、gpt-4.1、4 trials）は 1 エピソード平均 **$0.0714**（§11）。
これを上限の目安に置くと、20 タスク × 3 試行 × 3 モデル ≈ **$13〜27** / 1 面。**Phase 0 の実測で置き換える。**

### API キーの所在（実測、2026-12-30）

起動時の shell には入っていないが、**ホストの兄弟リポに置いてある**（これがいつもの検証の流儀）:

- `/Users/bookair18/OS/home/Codes/github.com/routeflags/ai-citation-monitor/.env`
  に `OPENAI_API_KEY` / `ANTHROPIC_API_KEY` / `GEMINI_API_KEY` / `PERPLEXITY_API_KEY` / `XAI_API_KEY`。
  前の 3 つを `GET /v1/models` 系のエンドポイントで確かめ、**3 つとも 200**。
- `bench/.env` はこのファイルから 3 つだけ取り出して作る（**コミットしない**。手順は `bench/scripts/env.sh`、S-01）。
- Web チャット面（D）はエージェントが PHP 側で動くので、キーは EC-CUBE の DB の
  `plg_ai_chat_assistant_config.api_key_*` に入れる。値は `Service/ApiKeyEncryptor`（`APP_SECRET` を鍵に AES-256-GCM）
  で暗号化して入れる。`decrypt()` は平文も受け付ける（`Service/ApiKeyEncryptor.php:83-87`、後方互換）が、
  シードでは平文を入れずに暗号化して入れる。
- 検証はいつもどおり **docker を立ち上げて行う**（2026-12-30 時点で S-01 の `eccube-bench` が 8091 で起動し、
  `GET /` と `/.well-known/mcp.json` が 200）。

タスク表の S-06 以降は**キーの待ちではなく S-01 の完了待ち**にする（`bench/.env` と `pyproject.toml` は S-01 が触るため、
並列で書くと衝突する）。

---

## 10. 決定事項

### smapira の判断（2026-12-30）

| # | 論点 | 決定 |
| --- | --- | --- |
| 1 | 土台 | **`tau2-bench`（新しい方）。** `v1.0.1` を pin（§3） |
| 2 | 載せ方 | **pip 依存で pin。** fork しない（差分は `bench/eccube/` に閉じる） |
| 3 | 測る面 | **両方。** 注文タスク（C3〜C6）は MCP 面のみ、C1/C2/C7 は両面（§3） |
| 4 | モデル・実行環境 | **こちらで決めた**（下） |

### こちらで決めた

1. **計測モデルは各プロバイダの `is_default`**（`Resource/config/ai_models.json` を正とする）:
   `openai` = `gpt-4o` / `anthropic` = `claude-sonnet-5` / `gemini` = `gemini-3.6-flash`。
   店舗が既定で選ぶモデルを測るのが目的に合う。ユーザー役のモデルは 3 面で**同じもの 1 本に固定**する
   （面/モデル間でユーザーの厳しさが変わらないように）。
2. **実行環境は bench 専用 compose**（`bench/compose.yml`、プロジェクト名 `eccube-bench`、ポート 8091、専用ボリューム）。
   `Tests/Docker/dbs`（8088）には相乗りしない。
3. 計測は使い捨て環境のみ。実注文を作るので明示フラグ制（`BENCH_ALLOW_ORDER=1`）。
4. 計測コードは `bench/`、配布物に入れない。PHP のテストスイートにも混ぜない。
5. 採点は「状態の投影 + 最終応答」の 2 軸。全 DB ハッシュは使わない（日時・ID で動くため）。
6. 情報漏えい（他人の注文・会員 ID）は平均に埋もれさせず別枠で FAIL にする。
7. タスクは 20 件から始める。
8. 回す場所は**手元**から。CI は数値が読めてから。
   実行はいつもどおり docker を立ち上げて行う。LLM のキーは兄弟リポ `routeflags/ai-citation-monitor/.env` から
   `bench/scripts/env.sh` で `bench/.env` に写す（§9）。PHP 側のキーは EC-CUBE の DB に暗号化して入れる。
9. 自前のタスクは**日本語**、ユーザー役モデルは固定（1 のモデルとは別に、当面は gpt-4o）。
10. 合格ラインは**初回は数値の報告のみ**。基準は 2 回目の計測前に決める。
11. 委託は「1 タスク = 1 サブエージェント」。検証は私が自分で実行して確かめる（サブの報告だけでは完了にしない）。
    進行表は `Documents/TAU_BENCH_SCHEDULE.md`（§12）。

### 未確認のまま残していること

- sqlite の DB ファイルをコンテナから取り出す手順の実測（`docker cp` で足りるか、`.backup` が要るか）。T-02 で確認する。
- レート制限・キャッシュのリセット方法（`RateLimitLock` の保存先）。T-02 で実測してから書く。
- `prepare_order` の「既定届け先」以外の分岐（複数配送は非スコープ済み）。タスクには入れない。
- τ²/τ³ の `banking` / `telecom` に相当する EC-CUBE 側の別ドメイン（返品・交換）は、注文書き込みが
  `prepare_order` / `place_order` の 1 経路しか無いので**タスクにしない**（交換のツールが無い）。

---

## 11. 接続点（S-00 の調査結果、2026-12-30）

scout（S-00）のレポートの要点。主要な主張はこちらでも確認した（✓）。

| 論点 | 結論 | 確認 |
| --- | --- | --- |
| 固定する commit | タグ `v1.0.1` → commit `fc0055dc4e0a316c3f83133267fbd6faaa770992` | ✓ GitHub API で照合 |
| Python 要件 | `>=3.12,<3.14`（ホストは 3.15 なので uv で 3.12/3.13 を入れる） | ✓ `pyproject.toml` |
| 入口 | `tau2 = tau2.cli:main`。依存は `tau2 @ git+https://github.com/sierra-research/tau2-bench.git@fc0055d…` | ✓ `[project.scripts]` |
| **fork は不要** | `tau2.registry.registry` に `register_domain` / `register_tasks` / `register_agent_factory` してから `run_domain(TextRunConfig(...))` を呼ぶ。既製 CLI の `--domain` の choices はパーサー生成時に固定なので、CLI を使うなら登録後に `tau2.cli.main()` を呼ぶラッパーを自前で持つ | ✓ `src/tau2/registry.py:106,177,191`、`:313-348` |
| **データは wheel に入らない** | git 依存で入れると `data/` が入らない。`TAU2_DATA_DIR` を自前で指す（ユーザーシミュレータのガイドラインは `TAU2_DATA_DIR/tau2/user_simulator/*.md` から読まれる）。結果の保存先も `TAU2_DATA_DIR/simulations/` | scout の `uv build --wheel` 実測 |
| `--dry-run` / `--language` / `tau2 judges` / `text-v1` | **v1.0.1 には無い**（v2.0.0 側の機能）。日本語パックは v2 にも無い（en/es/hi/ko/pt/zh） | ✓ `cli.py` の grep（0 件） |
| ドメインが用意するもの | `DB` の Pydantic サブクラス、`ToolKitBase` に `@is_tool(ToolType.READ\|WRITE)` を付けたメソッド、`get_environment(solo_mode=False, ...)`、`get_tasks(task_split_name)`、`get_tasks_split()`（**`base` split が必須**） | scout |
| タスク形式 | JSON の配列（`tasks.json`）＋ `split_tasks.json`。`user_scenario.instructions` は日本語で書ける。`evaluation_criteria` に `communicate_info` / `nl_assertions` を置ける | scout |
| ユーザーシミュレータ | run 全体で 1 モデル。`llm_user` / `llm_args_user` を 3 run で完全に同じにする。既定は `gpt-4.1-2025-04-14` | scout |
| pass^k | `tau2.metrics.agent_metrics.compute_metrics(results)` または `python -m tau2.metrics.agent_metrics --results …`。`--num-trials 3` で pass^1〜pass^3 | scout |
| カスタムエージェント | `HalfDuplexAgent` を継承し `get_init_state` / `generate_next_message` の 2 つを書いて `register_agent_factory`。あるいは `Orchestrator` に直接渡す | scout |
| コスト | 1 エピソード≈18 回呼び出し。同梱の実測（gpt-4.1、4 trials）は retail 平均 **$0.0714/ep**（agent $0.0582 + user $0.0133）、airline $0.0664 | scout が同梱 results を集計 |

### これを踏まえた設計の確定

1. **`bench/eccube_tau2/` は tau2 に登録する自前ドメイン**。fork せず、`bench/pyproject.toml` の
   git URL + commit pin だけで入れる。
2. **`TAU2_DATA_DIR=bench/tau2_data`** を `make bench-run` が設定する。ガイドラインの日本語化はここに置く
   （停止トークン `###STOP###` / `###TRANSFER###` / `###OUT-OF-SCOPE###` は英語のまま残す）。
3. **採点は自前（§7）**。tau2 の `evaluate_simulation` は `set_state()` が WRITE ツールを呼び直すため使わない
   （`src/tau2/environment/environment.py:369-409`、`evaluator_env.py:85-131`）。
4. **期待状態は tau2 の `Task` に混ぜない**。`Task` は Pydantic で、`evaluate_simulation` を使わない以上
   tau2 側に持たせる必要がない。`bench/eccube_tau2/data/expectations.json` にタスク ID を鍵にして別置きする。
5. **コストの見積りを下げる**（実測値が根拠）: 1 エピソード $0.07〜0.15、20 タスク × 3 試行 × 3 モデル≈ **$13〜27** / 1 面。

---

## 12. 進め方の進行表（サブエージェントへの委託）

タスクの分割・依存・検証条件・現在の状態は **`Documents/TAU_BENCH_SCHEDULE.md`** を正本とする。
進捗に合わせてそちらを更新する。
