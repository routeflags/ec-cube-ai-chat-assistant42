# bench/esci/ — Amazon ESCI ベンチマーク（Task 1 / 日本語）

EC-CUBE の商品検索・推薦の品質を外部研究と比較できる数字にするための、**独立した
外部評価プログラム**。τ-bench（注文・会話・ポリシー）とは別の評価軸で、**ESCI スコアと
τ-bench の pass^k を合成しない**。

- 計画: [../../Documents/ESCI_BENCH_PLAN.md](../../Documents/ESCI_BENCH_PLAN.md)
- 結果: [../../Documents/ESCI_BENCH_RESULTS.md](../../Documents/ESCI_BENCH_RESULTS.md)
- Issue: [#42](https://github.com/routeflags/ec-cube-ai-chat-assistant42/issues/42)

## 0. 上流データとライセンス

| 項目 | 値 |
| --- | --- |
| 上流 | https://github.com/amazon-science/esci-data |
| 固定 commit | `7916cdf6ab75a462e77f20ab40428a10923998d5` |
| ライセンス | Apache-2.0（帰属と改変は [NOTICE](NOTICE)） |
| 対象 | Task 1（query-product ranking） / `product_locale=jp` / `small_version=1` |

上流の Parquet は **Git に入れない**。`make bench-esci-data` が固定 commit の Git LFS
media URL から `bench/.esci-data/raw/` へ取得し、サイズと SHA-256 を検証する。

| ファイル | バイト数 | SHA-256 |
| --- | ---: | --- |
| `shopping_queries_dataset_examples.parquet` | 51,286,808 | `4a735b693b4a424a6fc67f5be6e4c811495c488bbf66d02a602d308b2744263a` |
| `shopping_queries_dataset_products.parquet` | 1,108,857,465 | `25124442d064d64b26f74082d6fa09438d679efc0c183cf28d19064a2b65a265` |
| `shopping_queries_dataset_sources.csv` | 1,682,802 | `a5fed8ecc016443de40bf3c63098f0e3f23bbe4daa4236f1c38b8c3184778c50` |

上流コード（`ranking/prepare_trec_eval_files.py` 等）は **コピーしていない**。
採点・データ処理・ランナーは仕様から本ディレクトリに独立実装し、製品（GPL-2.0-only）の
コードへは取り込まない。評価の境界は MCP / Web API。

## 1. 環境の分離

| | τ-bench | ESCI |
| --- | --- | --- |
| compose | `bench/compose.yml` | `bench/esci/compose.yml` |
| プロジェクト名 | `eccube-bench` | `eccube-bench-esci` |
| ホストポート | 8091 | **8093**（`ESCI_BENCH_PORT`） |
| EC-CUBE 実体 | `bench/.ec-cube` | `bench/.ec-cube-esci` |
| ボリューム | `bench_*` | `esci_*` |
| DB | SQLite（`/var/www/html/var/eccube.db`） | **PostgreSQL 17**（compose の `postgres` サービス） |
| スナップショット | `/var/www/html/var/bench-baseline.db` | `bench/.esci-data/snapshots/esci-baseline.sql`（`pg_dump`） |
| 商品コード | `BENCH-*` | `ESCI-JP-<product_id>` |

`Tests/Docker/dbs`（`eccube-verify-dbs` / 8088–8090）にも相乗りしない。

### なぜ ESCI だけ PostgreSQL か（実測 2026-12-31）

EC-CUBE の TransactionListener は 1 リクエストを 1 トランザクションで包む。SQLite では
LLM 呼び出し（数秒）を含む並列リクエストが `database is locked`（WAL の
`SQLITE_BUSY_SNAPSHOT`）で衝突し、Track B（`mcp+llm` / `chat+llm`）を並列化できない。
4 並列で試すと 5 件中 3 件が 500 になった。PostgreSQL は行ロックなので並列できる
（4 並列で 4/4 成功を確認）。S4 は約 28,000 エピソードを 8〜16 並列で回すため必須。

### モデル（GPT-6 Luna）の API 制約と設定

実測（2026-12-31、Chat Completions）:

| 項目 | 実測 | ESCI での扱い |
| --- | --- | --- |
| `max_tokens` | 400（`Use 'max_completion_tokens' instead`） | `max_completion_tokens` を送る |
| tools 併用時の `reasoning_effort` | 未指定は 400（`none` を要求） | `reasoning_effort: "none"` を送る |
| `temperature: 0.0` | 400（既定の 1 のみ対応） | 送らない（要求 0.0 は manifest に記録） |
| `seed: 300` | 受け付ける | 送る（openai/* のみ） |

- 製品側: `OpenAiAgent` に `gpt-6` 系の `max_completion_tokens` と、`ai_models.json` の
  モデル定義 `reasoning_effort_with_tools`（例: `"none"`）を読む分岐を追加。
  `AiAgentFactory` が `AiModelRegistry` を OpenAiAgent へ渡す。
- bench 側: `bench/esci/fixtures/ai_models.esci.json`（gpt-6-luna 定義入り）を
  コンテナの `app/PluginData/AiChatAssistant42/ai_models.json` に置く（製品の
  `Resource/config/ai_models.json` は変えない）。シード時に自動で配置し、チャット実行
  時は `--no-seed-fixtures` でもランナーが配置する。

## 2. コマンド

```bash
# 1. 上流データの取得と検証（約 1.2GB、初回のみ。再実行は取得を飛ばす）
make bench-esci-data

# 2. ESCI 専用 EC-CUBE の起動（初回は clone + composer + install で数分）
make bench-esci-up

# 3. 指定クエリの候補商品を投入（fixture JSON を作って upsert → スナップショット）
make bench-esci-seed ESCI_SPLIT=train ESCI_QUERIES=5 ESCI_SEED=300

# 4. 実行（面は明示。既定は LLM なしのベースライン）
make bench-esci-run ESCI_SURFACE=bm25-title ESCI_SPLIT=train ESCI_QUERIES=5
make bench-esci-run ESCI_SURFACE=random     ESCI_SPLIT=train ESCI_QUERIES=5

# 5. 集計だけやり直す
make bench-esci-report ESCI_RUN_DIR=bench/.esci-data/runs/<run-id>

# 後片付け（ESCI のボリュームだけ。bench_* / dbs_* には触れない）
make bench-esci-down
```

直接実行する場合（`PYTHONPATH=bench` が必要）:

```bash
PYTHONPATH=bench uv run --project bench python -m esci.download
PYTHONPATH=bench uv run --project bench python -m esci.fixtures --split train --queries 5 --seed 300
PYTHONPATH=bench uv run --project bench python -m esci.runner run \
  --surface llm-candidates --split train --queries 5 --model openai/gpt-4o \
  --condition title-only --trials 1 --seed 300
PYTHONPATH=bench uv run --project bench python -m esci.runner report --run-dir <dir>
```

### テスト

```bash
uv run --project bench pytest bench/tests
# ESCI だけ: bench/tests/test_esci_*.py
# コンテナを使う冪等性テスト（任意）: ESCI_DOCKER_TESTS=1 uv run --project bench pytest bench/tests/test_esci_fixtures.py
```

## 3. スプリットと抽出

- 既定: `product_locale=jp`, `small_version=1`, `split=test`（3,123 クエリ / 88,789 判断）。
  `train` は 7,284 クエリ / 209,094 判断。件数は上流 README と一致（実測で検証）。
- 結合は `(product_locale, product_id)`。重複ペアは最初の 1 件、商品行が無い候補は
  件数を記録して空テキストで残す（実データではどちらも 0）。
- `dataset.select_queries(ids, n, seed=300)`: ソート済み `query_id` を
  `random.Random(300)` でシャッフルして先頭 n 件、最後に昇順で返す。
  S3 は `n=100, seed=300`。スモークは `train` から 5 件（テストセットを調整しない）。
- 候補の提示順は `dataset.assign_candidate_order(query_id, ids, seed)`。
  `query_id` と `seed` だけから決定的にシャッフルし、**ラベルには依存しない**。

## 4. 採点

上流の重み不一致に対応するため **2 方式を別々に実装**する（常にどちらかを明示）。

| 名前 | gain (E/S/C/I) | 根拠 |
| --- | --- | --- |
| `esci_repo_ndcg` | E=1, S=0.01, C=0.1, I=0 | 固定 commit の `prepare_trec_eval_files.py`（qrels rel E=4,S=2,C=3,I=1）＋ `launch-predictions-task1.sh` の `-m 'ndcg.1=0,2=0.01,3=0.1,4=1'` |
| `esci_challenge_ndcg` | E=1, S=0.1, C=0.01, I=0 | KDD Cup 2022 ESCI Challenge 方式 |

- 式は trec_eval と同じ（線形 gain、`Σ gain / log2(rank+1)`、rank は 1 始まり、
  IDCG は qrels の gain 降順、関連ゼロは 0）。`pytrec-eval-terrier` との一致を
  `bench/tests/test_esci_scoring.py` で固定（gain を 10000 倍の整数にして比較）。
- 補助指標: `nDCG@10`（両方式）、`precision@10` / `recall@10`（関連は既定で **Exact のみ**）、
  `exact@1`、`complete_ranking`、`unjudged_rate`、`fabricated_id_rate`、`duplicate_id_rate`。
- 固定ルール:
  - 重複 ID は最初の 1 件だけ採用（後続は `duplicate_id_count`）
  - 架空 ID は順位の枠を消費（gain 0）して `fabricated_id_rate` に計上
  - 未注釈（qrels に無い）は gain 0 で `unjudged_rate` に計上（**I と見なさない**）
  - 同点は与えられた順を保持
  - 失敗（タイムアウト・API 障害・パース失敗）は **0 点として全クエリ分母に含める**。
    完了分だけの平均は `completed.*` に併記

公開 README の nDCG 0.83 は全体ベースラインなので、日本語 100 件の値と直接比較しない。

## 5. 面（surface）

| surface | track | 内容 |
| --- | --- | --- |
| `random` | A | 候補を seed で決定的にシャッフル |
| `bm25-title` | A | BM25（タイトルのみ） |
| `bm25-full` | A | BM25（タイトル + 説明 + bullet + brand + color） |
| `llm-candidates` | A | クエリ + 候補（コード + テキスト）を 1 回の LLM 呼び出しで並べ替え（`--condition title-only|title+full`） |
| `ec-cube-standard` | B | MCP `search_products`（LLM なし） |
| `mcp+llm` | B | LLM + MCP ツールループ（catalog 系ツールのみ） |
| `chat+llm` | B | Web チャット API（`POST /api/ai-chat-assistant/chat`） |

- Track A は ESCI の候補集合（公式の examples にある全 `product_id`）を並べ替える。
- Track B は固定カタログ（投入した ESCI 商品）から検索する。ESCI に注釈が無い商品は
  I と見なさず `unjudged_rate` に計上する。
- プロンプトには **正解ラベル・query_id・評価用語を入れない**（テストで固定）。
- ESCI に無い価格・在庫は固定の架空値（`price=1000`, `stock=100`, `stock_unlimited=true`）。
  fixture JSON の `synthetic` と manifest の `catalog.synthetic` で区別する。

## 6. 出力（`bench/.esci-data/runs/<run-id>/`、gitignore）

- `manifest.json`: 上流 commit / ファイルハッシュ / dataset 統計 / `seed` / `query_ids` /
  `candidate_sets` / `schemes` / `run`（面・モデル・試行・温度・上限）/ `product_map` /
  `catalog`（件数、合成値、fixture のハッシュ）
- `records.jsonl`: 1 行 = `query_id` × `trial` × `surface` × `model`。
  項目: `ground_truth`, `ranked_product_ids`, `ranked_product_codes`, `metrics`,
  `complete_ranking`, `unjudged_rate`, `fabricated_id_rate`, `duplicate_id_rate`,
  `tool_calls`, `tool_call_names`, `tokens`, `cost_usd`, `duration_ms`, `failure_reason`,
  `parse_strategy`
- `summary.csv` / `summary.md` / `summary.json`: `track, surface, model, condition` ごとの
  平均（`all.*` は失敗を 0 として全クエリ分母、`completed.*` は完了分のみ）
- `raw/<query_id>.<trial>.json`: プロンプトと応答（ローカルのみ）
- `esci_fixture.json`: Track B で投入した fixture JSON

## 7. ランナーの設定

| 設定 | 既定 | 内容 |
| --- | --- | --- |
| `--surface` | （必須） | 上の表 |
| `--split` | `test` | `train` / `test` |
| `--model` | `openai/gpt-4o` | litellm 形式（chat 面は DB 設定依存） |
| `--condition` | `title-only` | `title-only` / `title+full` |
| `--trials` | `1` | 試行回数 |
| `--seed` | `300` | 抽出と候補順、乱数ベースライン |
| `--queries` | 全件 | `select_queries` の件数（`--query-ids` で明示可） |
| `--query-ids` | — | 明示する `query_id` 列（`--queries` より優先。未知 ID はエラー） |
| `--temperature` | `0.0` | 推論温度（gpt-6 系には送らない） |
| `--max-tokens` | `1200` | 1 応答の上限（チャット面には効かない。製品 `Config::max_tokens` を使う） |
| `--max-tool-calls` | `8` | MCP ツールループの上限 |
| `--reasoning-effort` | `none` | `openai/gpt-6*` のときだけ送る（`extra_body`） |
| `--concurrency` | `1` | 並列ワーカー数 |
| `--budget-usd` | なし | 累計費用上限。超過分は `budget_exceeded` の失敗レコードとして分母に残す |
| `--mcp-rate-per-minute` | `540` | MCP `call_tool` をクライアント側でペーシングする間隔 |
| `--top-k` | `10` | `search_products` の limit |
| `--run-dir` | 自動 | 出力先（既定 `bench/.esci-data/runs/<stamp>-<surface>-<model>`） |
| `--data-dir` | `bench/.esci-data` | 生データ・キャッシュのルート |
| `--no-seed-fixtures` | — | Track B でコンテナへシードしない（既存カタログを使う。chat のモデル上書きは配置する） |
| `--no-names` | — | 応答の商品名一致による補完を無効化 |
| `--append` | — | 既存 `records.jsonl` に追記（同じキーは上書き） |
| `--offline` | — | LLM/MCP クライアントを作らない |

## 8. API キー

LLM 実行には環境変数（`OPENAI_API_KEY` / `ANTHROPIC_API_KEY` / `GEMINI_API_KEY`）が必要。
`bench/.env` は gitignore 済みで、分離 worktree には入っていない。`./bench/scripts/env.sh`
で作成するか、シェルで export してから実行する。**キーが無い面は実行せず「未計測」と記録する**
（結果を推測しない）。

チャット面（`chat+llm`）は製品が DB の Config に暗号化保存した API キーを使うため、
キーはシード時に `bench/.env` から読む（`seed_esci.php.tmpl`）。**シェルで export した
だけでは seed に入らない**ので、`bench/.env` に書くこと。`--no-seed-fixtures` のチャット
実行でも、製品のモデル検証に必要な `app/PluginData/AiChatAssistant42/ai_models.json`
（`bench/esci/fixtures/ai_models.esci.json` の上書き）はランナーが配置する。

## 8.1 S2 実測で分かったモデル別の挙動

- **`seed`** は `openai/*` にだけ送る（anthropic / gemini は `seed` を拒否して
  `UnsupportedParamsError` になる）。
- **`anthropic/claude-sonnet-5`** は `temperature` も拒否する（`temperature is deprecated for
  this model`）。その場合だけパラメータを外して 1 回再試行する。
- **`anthropic/claude-sonnet-5`** は `ESCI-JP-` を付けずに product_id（ASIN）だけを
  返すことがある。既知の候補 ID に限った bare ID 抽出（`parse_strategy=ids`）を入れた。
- **`gemini/gemini-3.6-flash`** は出力トークンが多く（推論分を含むためか 3,000〜4,300
  tok/クエリ）、`max_tokens=1200` では切れる。S2 は 8000 で計測した。
- **Track B の応答**は EC-CUBE の商品コードを直接知らないため、商品 URL
  （`/products/detail/<id>`）や `ESCI-JP-<EC 商品 id>` で返ることがある。ランナーは
  `ec_id_map`（EC 商品 ID → ESCI product_id）で戻す。
- 詳細と数値は [../../Documents/ESCI_BENCH_RESULTS.md](../../Documents/ESCI_BENCH_RESULTS.md)。

## 9. 既知の制約

- `chat+llm` 面の推論は PHP 側だが、トークンと費用は実行後に
  `plg_ai_chat_assistant_log` を `chat_log_for_session` で集計して `records.jsonl` の
  `tokens` / `cost_usd` に回収する（ログのモデルが設定と違えば `model_mismatch` で失敗）。
- チャット応答が商品コードを出さない場合は、候補商品名の部分一致で順位を取り出す
  （`parse_strategy=names`）。応答が空なら `empty_output`、コードも名前も取れなければ
  `empty_ranking`（0 点）。
- BM25 の日本語トークン化は文字 unigram+bigram（NFKC・小文字化）。形態素解析や
  Lucene など外部実装の値とは一致しない。
- 上流の `sources.csv` は取得・ハッシュ記録のみで、採点には使わない。
- `esci_repo_ndcg` と `esci_challenge_ndcg` は C と S の重みが入替わっている。
  どちらを報告するかは常に明示する。

### 大規模実行（S4: test 3,123 クエリ × 3 試行）の実際の設定

- モデル: `openai/gpt-6-luna` のみ。`--max-tokens 1600 --reasoning-effort none`。
  `--max-tokens` は Track A / MCP の LLM 呼び出しに効き、チャット面（`chat+llm`）には
  効かない（製品の `Config::max_tokens` 既定 4096 で送られ、`seed` も送らない）。
- EC-CUBE は **`ESCI_APP_ENV=prod make bench-esci-up`** で起動（dev は 1 リクエスト約 0.8 秒、
  prod は 0.02〜0.1 秒。Track B は約 52,000 リクエスト）。
- カタログ: `python -m esci.fixtures --split test --queries 3123 --seed 300 --no-snapshot`
  で 79,957 商品を投入（`--no-snapshot` は pg_dump を省く。シードは 200 件ごとに
  flush/clear し、dev の SQL デバッグホルダを reset する）。
- 並列: Track A 16、Track B MCP 12（`--mcp-rate-per-minute 540`、会員 12 名で OAuth 分散）、
  Track B chat 16。Track A / Track B MCP / Track B chat は別々の `--run-dir` に
  **同時実行**し、最後に records を統合して `report`（`--append` は同じ run-dir を
  同時に書けないため）。
- 費用上限: `--budget-usd`（超過したら以降のタスクは LLM を呼ばず
  `failure_reason="budget_exceeded"` の失敗レコードとして記録し、全クエリ分母を保つ。
  `manifest.json` にも `budget_exceeded` を記録）。未登録モデルと併用するとエラー。
- 結果は [../../Documents/ESCI_BENCH_RESULTS.md](../../Documents/ESCI_BENCH_RESULTS.md) §3（S3）・§4（S4）。

### 実測メモ（2026-12-31）

| 事象 | 対応 |
| --- | --- |
| SQLite は並列 Track B で `database is locked`（WAL でも BUSY_SNAPSHOT） | ESCI は PostgreSQL 17 |
| MCP `tools/list` がレート制限で空になり「ツールなし LLM」を測ってしまう | 空なら 10 秒待って再取得。空のままなら `no_mcp_tools` で失敗 |
| MCP 600/分/IP・120/分/会員 | 会員 12 名 + 540/分ペーシング |
| `ESCI-JP-` の繰り返し出力で 2,460 文字コード → run 全体が例外で停止 | コード接尾辞を 63 文字に制限、記録失敗は `record_error` |
| Track B で名前・ID 抽出がカタログ全件走査（CPU 98%） | 名前は小文字化済みペアを事前計算、bare ID は候補のみ |
| gpt-6 は `max_tokens` 拒否・tools 併用時 `reasoning_effort=none` 必須・`temperature: 0.0` 拒否 | ランナーと製品（`OpenAiAgent`）で対応。温度は送らない |
| dev の Symfony が 1 リクエスト 0.8 秒 | S4 は `ESCI_APP_ENV=prod` |
