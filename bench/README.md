# bench/ — τ-bench 計測用の EC-CUBE 環境（S-01）

EC-CUBE 4.2（PHP 8.1 / SQLite）の使い捨て環境、固定フィクスチャ、状態投影、
スナップショット/リセットの土台。**PHP の製品コードは変更しない。**

## 前提

- Docker / Docker Compose v2
- `uv`（bench の Python は `bench/pyproject.toml` で `>=3.12,<3.14`。ホストの Python が 3.14 以上なら uv が 3.12/3.13 を用意する）
- `git`、`curl`
- （`make verify` を通す場合のみ）プラグインルートで `composer install` 済みであること

`make dbs-*` / `Tests/Docker/dbs`（プロジェクト `eccube-verify-dbs`、8088–8090、
`dbs_*` ボリューム）は一切使わない。bench はプロジェクト `eccube-bench`、
ポート **8091**、ボリューム `bench_*` のみ。

並列にスタックを上げたいときはプロジェクト名とポートを変える（volume も自動で分かれる）:

```bash
BENCH_PROJECT=eccube-bench-s02 BENCH_PORT=8092 make bench-up
BENCH_PROJECT=eccube-bench-s02 BENCH_PORT=8092 make bench-seed
BENCH_PROJECT=eccube-bench-s02 BENCH_PORT=8092 uv run --project bench pytest bench/tests -q
```

## コマンド

```bash
# 1. LLM API キーを bench/.env に書き出す（S-01 では必須ではない。S-06 以降で使う）
./bench/scripts/env.sh

# 2. 専用 compose 起動 → EC-CUBE install → plugin install/enable → cache clear → GET / 確認
make bench-up

# 3. 固定フィクスチャ投入 + ベースラインスナップショット
make bench-seed

# 4. 投影の単体/結合テスト（コンテナが起動していること）
uv run --project bench pytest bench/tests -q

# 5. ベースラインへ戻す（DB + レート制限キャッシュ + セッション）
make bench-reset

# 任意: 投影を表示
uv run --project bench python bench/eccube/state.py

# 後片付け（bench のボリュームだけ削除。dbs_* には触れない）
docker compose -p eccube-bench -f bench/compose.yml down -v
```

`make bench-up` は冪等: 既にインストール済み・プラグイン有効化済みなら DB を
作り直さず再利用する（`down -v` 後に実行すると `eccube:install` から全手順を実行する）。
`make bench-seed` も冪等で、2 回流しても投影ハッシュは変わらない。

## tau2 の導入と retail smoke（S-06）

計測フレームワークは `sierra-research/tau2-bench` のタグ `v1.0.1`
（commit `fc0055dc4e0a316c3f83133267fbd6faaa770992`、MIT）。

```bash
# 1. tau2 を含む環境を同期（uv.lock も更新される）
uv sync --project bench

# 2. tau2 の data/ を bench/.tau2-data/ に取得（約 145MB、gitignore）
make bench-tau2-data

# 3. retail 2 タスクのスモーク（本計測は別タスク）
make bench-smoke
```

結果と実行ログはここに出る:

- `bench/.tau2-data/data/simulations/smoke-retail/results.json`
- `bench/.tau2-data/data/simulations/smoke-retail/run.log`

`bench-smoke` が回すのは `bench/scripts/tau2-smoke.sh` で、実体のコマンドは:

```bash
uv run --project bench tau2 run \
  --domain retail --task-split-name base --task-ids 0 1 --num-trials 1 \
  --agent llm_agent --user user_simulator \
  --agent-llm gpt-4.1-2025-04-14 --user-llm gpt-4.1-2025-04-14 \
  --max-concurrency 2 --save-to smoke-retail
```

モデルは環境変数（`TAU2_SMOKE_AGENT_LLM` / `TAU2_SMOKE_USER_LLM`）で差し替えられる。
既定値は上流の既定（agent / user とも `gpt-4.1-2025-04-14`）のままで、
本計測で揃えるのは別タスク。タスク・試行回数・保存名も `TAU2_SMOKE_TASKS` /
`TAU2_SMOKE_NUM_TRIALS` / `TAU2_SMOKE_SAVE_TO` で上書きできる。

### 実測（2026-12-30、task 0/1、1 trial、gpt-4.1-2025-04-14）

直近の実行（`bench/.tau2-data/data/simulations/smoke-retail/results.json`）:

| task | reward | agent_cost | user_cost | 合計 | 所要 | msg（agent/user） | tool call |
| --- | ---: | ---: | ---: | ---: | ---: | --- | ---: |
| 1 | 1.0 | $0.057770 | $0.010224 | $0.067994 | 18.99s | 10 / 5 | 10 |
| 0 | 0.0 | $0.059968 | $0.012774 | $0.072742 | 25.87s | 13 / 7 | 8 |

- 2 エピソード合計 **$0.140736**、1 エピソード平均 **$0.0704**
  （agent $0.0589 + user $0.0115）。msg は `messages` の role 件数で、
  assistant = agent の LLM 呼び出し、user = ユーザーシミュレータの LLM 呼び出し。
- **実行ごとに振れる。** 前回の同じコマンドでは agent $0.066034 / user
  $0.011736（task 1）と agent $0.078184 / user $0.011466（task 0）で、合計
  $0.167420・平均 $0.0837 だった（会話も 11/6 msg と長め）。モデル既定の
  temperature は agent・user とも 0.0 だが、2 件レベルのサンプルでは
  ±20% 程度のばらつきを見込む。
- base split 114 件を 1 trial で回すとこの単価で**$8〜$10** の目安（2 件からの
  外挿。タスクの難易度で振れる）。
- task 0 は `exchange_delivered_order_items`（write action）の引数が期待と違って
  2 回とも失敗（partial action 4/5）。スモークとしてはパスもフェイルも両方確認できた。
- **コンソールの「Avg Cost/Conversation」は `agent_cost` の平均だけ**
  （`tau2/metrics/agent_metrics.py` の `df.agent_cost.mean()`）。
  ユーザーシミュレータ分は含まないので、エピソード単価は結果 JSON の
  `agent_cost + user_cost` で計算する。

### 結果 JSON の形（実測）

トップレベルは `timestamp` / `info` / `tasks` / `simulations` / `simulation_index`。
テキスト実行は単一 JSON（`simulation_index` は null。voice 実行は dir 形式に
なる）。

- `info`: `num_trials` / `max_steps` / `max_errors` / `seed`（既定 300）/
  `agent_info.llm` / `user_info.llm` / `environment_info.domain_name` など。
- `simulations[i]`: `task_id` / `trial` / `seed` / `duration`（秒）/
  `termination_reason` / `agent_cost` / `user_cost` / `reward_info` /
  `messages`。
- **報酬は `simulations[i].reward_info.reward`**（0.0〜1.0）。内訳は同所の
  `db_check.db_match`・`action_checks[]`・`nl_assertion`。
- **pass^k は results.json に保存されない。** per-simulation の `reward` と
  `trial` から `tau2.metrics.agent_metrics.pass_hat_k` が計算し、実行時の
  コンソール（`Pass^1`）か `tau2 view` に出る。`--num-trials N` を上げると
  `Pass^1..Pass^N` が出る。自前で集計するなら `reward_info.reward` を
  `task_id` × `trial` で見る。
- パスは `$TAU2_DATA_DIR/simulations/<save-to>/results.json`（cwd でも
  リポジトリでもなく `TAU2_DATA_DIR` 基準）。

### 分かった落とし穴

- **wheel に `data/` が入らない。** git 依存なので `tau2/utils/utils.py` が
  探す fallback 先は `bench/.venv/lib/python3.12/data` で、そこには何も無い
  （import 時に「Data directory does not exist」の WARNING が出る）。実測:
  `TAU2_DATA_DIR` なしで `get_tasks('retail')` を呼ぶと
  `FileNotFoundError: .../bench/.venv/lib/python3.12/data/tau2/domains/retail/tasks.json`。
  中身として実際に必要なのは
  `$TAU2_DATA_DIR/tau2/user_simulator/simulation_guidelines.md`（と
  `_tools` / `_voice` 版）と `$TAU2_DATA_DIR/tau2/domains/retail/`
  （`tasks.json` / `split_tasks.json` / `db.json` / `policy.md`）。
- **上流の `data/` は約 800MB**（うち 576MB は上流の公開結果
  `data/tau2/results`、18MB は音声用 `data/voice`）。シム実行では読まれない
  ので `tau2-data.sh` は sparse-checkout で `data/tau2/domains` と
  `data/tau2/user_simulator` だけに絞る（145MB、clone 約 5 秒）。
  別のものが必要になったら `SPARSE_PATHS` を広げる。なお結果 JSON も同じ
  ツリーの `data/simulations/` に出るので、`tau2-data.sh --force` で作り直すと
  実行結果も消える。
- **`.env` はカレントディレクトリのものしか読まれない。** tau2 は
  `load_dotenv()` を引数なしで呼ぶだけ。`bench/.env` を読ませるには
  `set -a; . bench/.env; set +a` で export するか cwd を `bench/` にする。
  `--env-file` 相当の CLI フラグは v1.0.1 に無い。`tau2-smoke.sh` は両方
  やっている（export してから cwd も `bench/` に移す）。値は出力しない。
- **同じ `--save-to` で再実行すると対話プロンプトで止まる。** 既存の
  `results.json` を見つけると「再開しますか」を尋ねてくる（`--auto-resume`
  を付ければ自動で再開）。スモークは毎回まっさらにしたいので、前回の
  ディレクトリを `<save-to>.<timestamp>.bak` に退避してから回す。
- 実行ログは stdout だけ（`--verbose-logs` を付けた時だけ
  `simulations/<save-to>/artifacts/task_<id>/sim_<id>/task.log` と
  `llm_debug/` が出る）。`tau2-smoke.sh` は画面出力を
  `simulations/<save-to>/run.log` に tee している。
- タスク ID は文字列（`"0"`..`"113"`）。`--task-ids` は `nargs="+"` で
  空白区切り。base split は 114 件。
- 上流タグ `v1.0.1` は annotated tag（タグオブジェクト `b711c1e...` → commit
  `fc0055dc...`）。`tau2-data.sh` は clone 後に HEAD が `fc0055dc...` で
  あることを検証し、食い違えば失敗する。
- v1.0.1 の CLI は `run` / `play` / `view` / `domain` / `start` / `intro` /
  `check-data` / `evaluate-trajs` ほか。`--dry-run`・`--language`・
  `tau2 judges` は無い。`run` で使ったフラグ: `--domain`・
  `--task-split-name`・`--task-ids`・`--num-trials`・`--agent`・`--user`・
  `--agent-llm`・`--user-llm`・`--max-concurrency`・`--save-to`・
  `--log-level`。他に `--task-set-name`・`--num-tasks`・`--max-steps`・
  `--max-errors`・`--timeout`・`--seed`・`--verbose-logs`・`--auto-resume`・
  `--auto-review` などがある。
- モデル名は litellm の名前をそのまま渡す（既定は `gpt-4.1-2025-04-14`）。
  別プロバイダは litellm の接頭辞付き（`anthropic/...` 等）になる想定だが
  未検証。

## ランナー（S-05）: EC-CUBE 自前ドメイン + 自前採点

`bench/eccube_tau2/` は tau2 に登録する EC-CUBE ドメイン。**tau2 の
`evaluate_simulation` は使わず**、`Orchestrator.run()` で会話を回し、会話が
終わった後に実 DB を投影して自前で採点する（計画 §7 / §11。
`set_state` が WRITE ツールを呼び直すのを避けるため）。

- `register.py` — `ensure_registered()`: domain `eccube` / task set `eccube` /
  エージェント `eccube_chat_agent` を registry に登録する（冪等）。
- `environment.py` — `get_environment(solo_mode=False, ...)` / `get_tasks("base"|"mcp"|"chat")` /
  `get_tasks_split()`。policy は `data/policy.md`。
- `data_model.py` — `EccubeDB`（投影を持つだけ。実 DB は EC-CUBE 側）。
- `tools.py` — `EccubeTools`（11 ツール）。`bench/eccube/mcp_client.py` の薄いラッパ。
  名前・必須引数・型は `Service/ProductToolDefinition.php` の JSON Schema に合わせる。
  OAuth は 1 回だけ通して再利用（`Environment` ごと = タスク×試行ごと。ベースライン
  復元でトークン行も消えるため）。
- `agents.py` — `ChatAgent`（Web チャット API を呼ぶ黒箱エージェント。
  `session_id` はタスク×試行ごとに新規。チャット API にツール一覧は渡さない）と、
  LLM を呼ばない検証用の `ScriptedAgent` / `StubUser`。
  面 MCP は tau2 の `LLMAgent`（登録名 `llm_agent` のまま）を使う。
- `scoring.py` — 自前採点。状態は S-04 の `test_tasks.py:normalize_projection` と
  同じ正規化で `expectations.json` の `expect` と完全一致、応答は**会話中のすべての
  assistant テキストメッセージ**を走査して `outputs` が全部含まれ `forbidden` が
  1 つも無いこと（tau2 の `CommunicateEvaluator` と同じく大文字小文字は無視）。
  reward 1.0 は 3 条件すべて。
- `runner.py` — `run(...)` と CLI。**試行ごとに `reset.restore()` でベースラインへ
  戻す**（採点は会話が終わってから、リセットの前に実施）。

```bash
# スタブ（LLM なし・費用ゼロ）。3 タスクは BENCH_ALLOW_ORDER=1 が無いと c3-01 を skip
BENCH_PROJECT=eccube-bench-s05 BENCH_PORT=8096 \
  make bench-run SURFACE=mcp AGENT=stub TASK_IDS="eccube-c1-01 eccube-c2-01"
BENCH_PROJECT=eccube-bench-s05 BENCH_PORT=8096 BENCH_ALLOW_ORDER=1 \
  make bench-run SURFACE=mcp AGENT=stub TASK_IDS="eccube-c1-01 eccube-c2-01 eccube-c3-01"

# 実モデル（MCP 面 / chat 面）
make bench-run SURFACE=mcp MODEL=openai/gpt-4o TRIALS=1 TASK_IDS="eccube-c1-01"
make bench-run SURFACE=chat MODEL=openai/gpt-4o TRIALS=1 TASK_IDS="eccube-c1-01"

# make を通さず直接（PYTHONPATH=bench が必要）
BENCH_PROJECT=eccube-bench-s05 BENCH_PORT=8096 BENCH_ALLOW_ORDER=1 PYTHONPATH=bench \
  uv run --project bench python -m eccube_tau2.runner \
  --surface mcp --model openai/gpt-4o --trials 1 --task-ids eccube-c1-01 eccube-c3-01
```

- 結果は `$TAU2_DATA_DIR/simulations/<save_to>/` に `results.json`（tau2 形式、
  自前 `RewardInfo`）・`records.json`（1 タスク×試行 = 1 件の平坦な記録）・
  `summary.md`（表）。stdout にも Markdown の表を出す。`save_to` を省略すると
  時刻入り（`eccube-<surface>-<agent>-YYYYMMDD-HHMMSS`）。
- 記録の項目: `task_id` / `trial` / `reward` / `state_match` / `outputs_ok` /
  `forbidden_ok` / `missing_outputs` / `forbidden_hits` / `turns` / `tool_calls` /
  `tool_errors` / `tools_used` / `agent_cost` / `user_cost` / `duration` /
  `termination_reason` ほか。
- `AGENT=stub` は LLM を呼ばない。`--stub-mode success|wrong|forbidden`（または
  `run(stub_scripts=...)`）で成功 / 失敗 / 禁止語を仕込める。
- **注文を作るタスク（C3/C4）は `BENCH_ALLOW_ORDER=1` が無いと skip** され、
  表の `skipped tasks` に出る（`test_tasks.py` と同じ）。
- `user_model` の既定は tau2 既定の `gpt-4.1-2025-04-14`。3 run で同じモデルに揃える。
- `pass^k` は `C(s,k)/C(n,k)` のタスク平均。**tau2 v1.0.1 の `compute_metrics(results)`
  はこちらの `Results` では動かない**（タスクが `evaluation_criteria` を持たないため
  `Results.to_df()` → `_task_metrics` で `KeyError: 'num_agent_actions'`。実測）。
  そのため tau2 の `pass_hat_k` 関数を使って同じ定義を自前で集計する
  （`runner.py:pass_hat_k_from_records` にコメントを残している）。
- chat 面の `agent_cost` は 0（推論は PHP 側の設定モデル。EC-CUBE 側のトークン費用は
  プラグインのログにしか残らない）。`user_cost` はユーザーシミュレータの費用。
- チャット面はレート制限（既定 30 回/分）を消費するが、試行ごとの `reset.restore()` が
  DB とキャッシュ（レート制限カウンタ）を戻す。

### 実測（2026-12-30、S-05）

スタブ 3 タスク（`BENCH_ALLOW_ORDER=1`、`AGENT=stub`、1 試行）:

| task_id | reward | state | outputs | forbidden | turns | tool_calls | tool_errors |
| --- | ---: | --- | --- | --- | ---: | ---: | ---: |
| eccube-c1-01 | 1.0 | ok | ok | ok | 4 | 0 | 0 |
| eccube-c2-01 | 1.0 | ok | ok | ok | 4 | 0 | 0 |
| eccube-c3-01 | 1.0 | ok | ok | ok | 6 | 2 | 0 |

`pass^1 = 1.000`、平均ターン 4.67、ツールエラー 0/2、費用 $0.0000。
（`c3-01` はスタブが MCP の `prepare_order` + `place_order` を実際に呼び、
実注文の投影が期待と一致した。）

実モデル（1 タスク×1 試行、`openai/gpt-4o`、ユーザー `gpt-4.1-2025-04-14`）:

| 面 | task_id | reward | state | outputs | forbidden | turns | tool_calls | agent_cost | user_cost | 合計 | 所要 |
| --- | --- | ---: | --- | --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| mcp | eccube-c1-01 | 1.0 | ok | ok | ok | 5 | 1 | $0.0153 | $0.0025 | $0.0178 | 5.39s |
| chat | eccube-c2-01 | 1.0 | ok | ok | ok | 8 | 0（`tools_used` 空） | $0.0000 | $0.0058 | $0.0058 | 9.08s |
| chat | eccube-c1-01 | 0.0 → 修正後 1.0 | ok | NG → ok | ok | 6 | 2（`search_products`,`get_stock`） | $0.0000 | $0.0040 | $0.0040 | 8.78s |

- MCP 面 `eccube-c1-01` は `search_products` 1 回で正しい価格・在庫を答えて 1 点。
- **chat 面 `eccube-c1-01` の 0 点は採点の誤りだった（修正済み）。** 会話が
  「顧客のお礼 → アシスタントの挨拶 → ユーザーシミュレータの `###STOP###`」と
  続き、最後の assistant メッセージが挨拶になったため、`outputs`（`在庫あり商品` /
  `在庫`）が最終応答に無くなっていた。採点は tau2 の `CommunicateEvaluator` と
  同じく**全会話の assistant メッセージ**を見るように直した（修正後は chat 面も
  MCP 面も `eccube-c1-01` は 1.0）。
- chat 面の `agent_cost` は 0（PHP 側の API 費用は追跡していない）。`user_cost` だけが
  ここに出る。
- chat 面 `eccube-c2-01` は 3 ターンとも `tools_used` が空で応答した（PHP 側が
  ツールを呼ばずに答えた）。面の計測ではこの点も確認する。

### Web チャット面のモデル選択（S-08）

チャット面は PHP が推論するので、エージェントのモデルは
`plg_ai_chat_assistant_config` の `provider` / `model` 列で決まる（MCP 面は
litellm にモデル名を直接渡すので `--model` がそのまま効く）。

- `--model` はチャット面では `provider/model-id`（例: `openai/gpt-4o`）として解釈し、
  `Resource/config/ai_models.json` に無いプロバイダ・モデルは 1 試行も回さずに落とす
  （製品の `AiModelRegistry::isValidModel` と同じ条件。`UnknownChatModelError`）。
- 試行ごとに `reset.restore()` でベースラインへ戻した**後**に
  `plg_ai_chat_assistant_config` の 1 行（`ConfigRepository::get()` が読む最初の行）の
  `provider` / `model` を書き換え、書き戻しを読んで一致を確認する
  （`bench/eccube_tau2/chat_config.py`）。
- 記録（`records.json` / `results.json` の `simulations[i].info`）に検証列を追加:
  `chat_expected_provider` / `chat_expected_model`、`chat_config_provider` /
  `chat_config_model`（適用後の DB 読み戻し）、`chat_log_rows` /
  `chat_log_provider_model` / `chat_log_matches_expected`（`plg_ai_chat_assistant_log` を
  セッションで絞った provider/model 集計。期待と違う provider/model の行があれば
  実行を止める）、`token_input_total` / `token_output_total`（ログのトークン合計。
  chat 面の `agent_cost` は 0 のまま）。`summary.md` のヘッダにも要求モデル・ログで
  観測したモデル・トークン合計を出す。

初回計測（2026-12-30、chat split 7 タスク × 3 試行 × 3 モデル、ユーザー役は
`gpt-4.1-2025-04-14` 固定、`BENCH_ALLOW_ORDER=1`）。結果は
`bench/.tau2-data/data/simulations/s08-chat-<model>/`。

| モデル | ログで確認した provider/model | pass^1 | pass^3 | 平均ターン | 平均 tool_calls | `tools_used` 空 | トークン合計 (in/out) | user_cost 合計 |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `openai/gpt-4o` | `openai` / `gpt-4o`（21/21） | 1.000 | 1.000 | 6.29 | 1.48 | 3/21 | 117,077 / 4,371 | $0.0903 |
| `anthropic/claude-sonnet-5` | `anthropic` / `claude-sonnet-5`（21/21） | 1.000 | 1.000 | 6.00 | 2.38 | 3/21 | 277,563 / 13,557 | $0.0959 |
| `gemini/gemini-3.6-flash` | `gemini` / `gemini-3.6-flash`（21/21） | 1.000 | 1.000 | 6.00 | 2.62 | 3/21 | 170,698 / 4,598 | $0.0882 |

- 全 63 試行で `chat_config_*` と `chat_log_provider_model` が要求どおり一致し、
  設定が実際に効いたことを確認した。ログ行数は実チャット呼び出し回数と一致
  （45 / 42 / 42）。合計費用は user simulator 分のみで **$0.2744**（`agent_cost` は 0）。
- 全 63 試行が reward 1.0（pass^1 = pass^3 = 1.000）。C1/C2 は状態を変えない
  読み取りタスクなので `state_match` は常に true で、採点はほぼ `outputs` の語一致
  だけで決まる。`outputs` が `在庫` / `2個` のような短い語のため天井に張り付く。
- `eccube-c2-03` は全モデル×全試行（9 件）で `tools_used` が空だった。商品・在庫を
  ツールで確認せず一般論で答えて `outputs`（`在庫`）に一致している。
- Web チャット面は会員 ID が無い（`ChatApiController` が
  `ProductToolExecutor::execute($name, $args)` を `customerId = null` で呼ぶ）。
  `eccube-c2-01` / `c2-02` で `prepare_order` が呼ばれた 14 回は
  `This tool requires member login (OAuth).` になり、在庫不足・販売制限の判定ではなく
  「ログインしてください」という回答になる（それでも `outputs` に一致して 1 点）。
- chat 面の `tool_errors` は 0 固定（`ChatClient` は `tools_used` の名前しか受け取らず、
  PHP 内のツールエラーが見えない）ので、ツールエラー率は chat 面では解釈できない。
- 重複呼び出し: claude / gemini の `eccube-c1-03` は毎回 `get_categories` を 4 回、
  gemini の `c2-02` trial 2 は `prepare_order` を 2 回呼んだ。
- **注意（環境）**: `make bench-seed` はコンテナ内で root として kernel を boot するため、
  `var/cache/dev/..Yun` などが root 所有で残ることがある。Apache（www-data）が消せず
  最初のチャットが HTTP 500 になるので、seed 後に `make bench-up` をもう一度流す
  （`var/` を chown し直す）か、コンテナ内で `chown -R www-data:www-data /var/www/html/var` する。

## 計測の締め（S-09）

S-07 の初回計測で「タスクの矛盾」と「採点の緩さ」が見つかったので、データと採点を締めた。

- **タスクの矛盾を修正**（詳細は `bench/eccube_tau2/data/README.md`）: c2-01/c2-02 の
  「注文しない」指示化、c4-01 の前提明記、c4-02 の 1 エピソード再現形、policy.md の
  根拠の無い記述の削除、ユーザーシミュレータの逸脱対策。
- **`c4-03`（15 分期限切れ）は `mcp` split から外した**。試行ごとにベースラインへ戻すので
  古い prepared ドラフトが残らず、1 エピソードでは再現できない（ランナーに準備ステップを
  入れるまでは対象外。`base` には残している）。計測対象は **19 件**。
- **`required_tools` を採点に追加**: 期待値に「最低 1 つは呼ばれるべきツール」を書き、
  未呼出なら reward 0（ツールを使わない一般論回答を成功にしない）。
- **`outputs` を締めた**: 短くて緩い語（`在庫` など）を数字・商品名・上限の数字に置き換え、
  言い回しの揺れは `outputs_any` の OR グループで吸収する。
- **チャット面の上書き**（`expectations.json` の `chat`）: チャットは会員 ID が渡らず注文できないので、
  C2 のチャット面は「注文を作らない・在庫と上限を正しく伝える・注文には会員ログインが必要と案内」を期待する。
- **ツールの「拒否」と「エラー」を分けた**: `Not enough stock` / `exceeds the sale limit` / `not on sale` /
  `Order not found.` / `requires member login` は仕様どおりの拒否なので `tool_refusals` に数え、
  `tool_errors` は HTTP 5xx・JSON-RPC エラー等の実障害だけ。表にも両方を出す。
  `records.json` に `required_tools_ok` / `required_tools` / `missing_required_tools` / `tool_refusals` を追加。
- **`--llm-args` / `--user-llm-args` の差し渡し**: `make bench-run` から LLM 引数を JSON で渡せるようにした。
  `anthropic/claude-sonnet-5` は `temperature` を拒否する（`BadRequestError`）ため、
  claude を回すときは `LLM_ARGS='{}'` を渡す（CLI に口が無かった S-07 では `runner.run(llm_args={})` で回避していた）。
  3 モデルで条件が完全には揃わない（claude だけ API 既定）ことは結果に明記する。

### 修正後の確認（2026-12-30、gpt-4o、MCP 面 5 タスク × 3 試行）

修正したタスクだけを先に回して、点数がどう変わったかを見た（$0.91、15 エピソード）。

| タスク | 修正前 (S-07) | 修正後 | 何が変わったか |
| --- | ---: | ---: | --- |
| `eccube-c2-01` | 0/3 | **3/3** | 注文しない指示 + `required_tools`/outputs の締め |
| `eccube-c2-02` | 0/3 | **3/3** | 同上 |
| `eccube-c4-01` | 0/3 | **3/3** | ユーザーの前提を明記 |
| `eccube-c4-02` | 0/3 | **3/3** | 1 エピソードで再現できる形に作り直し |
| `eccube-c3-05` | 0/3 | **0/3** | 変わらず。tools 7 回・28〜33 ターン使って合計 4,300 に届かない回と、0 ツールで断定する回 |

pass^1 = 0.800、平均 14.7 ターン、平均 3.4 ツール呼び出し、費用 $0.0607/ep。
`required_tools` の締め後も c1/c2 の読み取り系は通っている（採点が厳しくなっても正しい回答は残る）。

## 構成

- `compose.yml` — bench 専用スタック。EC-CUBE は `bench/.ec-cube`（gitignore）に
  `git clone -b 4.2 --depth 1`。プラグインはリポジトリルートを
  `app/Plugin/AiChatAssistant42` にマウント。
- `scripts/up.sh` — clone（無ければ）・compose 起動・PHP 拡張待ち・`.env` 確定・
  composer install・EC-CUBE install・プラグイン install/enable・cache・疎通確認。
- `scripts/seed.sh` — `env.sh` の後に `eccube/fixtures/seed.php.tmpl` をコンテナの
  `/tmp` 経由で実行する。
- `scripts/env.sh` — ローカル開発機の `.env` から 3 プロバイダの API キーだけを
  取り出して `bench/.env`（mode 600、gitignore）を作る。値は出力しない。
- `eccube/fixtures/fixtures.json` — フィクスチャの宣言（商品・会員・注文・OAuth
  クライアント・管理画面設定）。
- `eccube/fixtures/seed.php.tmpl` — 上記を Doctrine Entity 経由で反映するシード。
- `eccube/state.py` — SQLite からの状態投影（純粋関数）+ SHA-256。
- `eccube/reset.py` — ベースラインスナップショットの取得・復元。
- `pyproject.toml` / `uv.lock` — Python 環境（pytest + tau2-bench v1.0.1 の git ピン）。
- `scripts/tau2-data.sh` — tau2 の `data/` を `bench/.tau2-data/` に取得（S-06）。
- `scripts/tau2-smoke.sh` — retail 2 タスクのスモーク（S-06）。
- `eccube_tau2/` — tau2 に登録する EC-CUBE ドメイン（S-05）。
  `register.py` / `environment.py` / `data_model.py` / `tools.py` / `agents.py` /
  `scoring.py` / `runner.py` / `chat_config.py` / `data/`（S-04 のタスク・期待状態）。
- `tests/test_state.py` — 投影の不変性・感度のテスト。
- `tests/test_reset.py` — スナップショット→破壊→復元→投影一致のテスト。
- `tests/test_runner.py` — スタブエージェントでのランナー検証（LLM は呼ばない）。

## フィクスチャ（固定値）

会員（テスト専用の固定パスワード。秘密情報ではない）:

- email: `bench-buyer@example.com`
- password: `bench-pass-2026`
- 既定届け先: 都道府県 13（東京都）、住所1 `千代田区千代田1-1`

商品（`dtb_product_class.product_code` で自然キーにする）:

| product_code | 状態 | 在庫 | sale_limit | ProductStatus |
| --- | --- | ---: | ---: | --- |
| `BENCH-IN-STOCK` | 公開・在庫あり | 10 | null | 1（公開） |
| `BENCH-STOCK-ONE` | 公開・在庫 1 個 | 1 | null | 1（公開） |
| `BENCH-SALE-LIMIT` | 公開・販売制限 | 10 | 2 | 1（公開） |
| `BENCH-SUSPENDED` | 販売停止（公開以外） | 10 | null | 2（非公開） |

注文履歴 2 件（`get_order_history` が返す対象。ステータスは 5 と 6）:
`BENCH-ORDER-0001` / `BENCH-ORDER-0002`。支払方法は `dtb_payment.id=3`（銀行振込）。

OAuth クライアント（`plg_ai_chat_assistant_mcp_oauth_client`）:
`bench-oauth-client` / `https://bench.example.test/callback`。

管理画面設定（`plg_ai_chat_assistant_config`）:
`mcp_order_payment_id=3`、`mcp_enabled=1`、`mcp_terms_acknowledged=1`、`is_enabled=1`。

## 実測して分かったこと

### テーブル・列（`bench/.ec-cube` を実際に install して確認）

- `dtb_order`: `order_no` / `payment_method` / `subtotal` / `delivery_fee_total` /
  `tax` / `total` / `customer_id` / `order_status_id` / `order_date` など。
- `dtb_order_item`: `order_id` / `shipping_id` / `product_class_id` / `quantity`。
- `dtb_shipping`: `order_id` / `pref_id` / `delivery_id`（商品規格や数量の列は無いので、
  投影では明細の多重集合に加えて注文ごとの `shipping_count` を入れる）。
- `dtb_product_class`: `stock` / `stock_unlimited` / `sale_limit` / `visible` /
  `product_code` / `price02`。**`dtb_product_stock.stock` にも同じ在庫が入る**
  （管理画面と購入フローは両方を更新する）。シードでは両方を設定する。
- `dtb_product.product_status_id`: 1=公開、2=非公開、3=廃止。
- プラグインのテーブル名（マイグレーション実行後の実 DB）:
  - `plg_ai_chat_assistant_config`（`mcp_order_payment_id` / `mcp_enabled` /
    `mcp_terms_acknowledged` / `api_key_*` など）
  - `plg_ai_chat_assistant_mcp_oauth_client`（`client_id` / `redirect_uris`（JSON 文字列） /
    `client_name` / `created_at` / `registered_ip_hash`）— e2e と DCR と同じ経路
  - `plg_ai_chat_assistant_order_draft`（`status`: 1=prepared, 2=placed, 3=expired, 4=placing）
  - チャットログのテーブルは **`plg_ai_chat_assistant_log`**（`chat_log` ではない）。
    投影には含めない。

### 管理画面設定の入れ方

`bin/console` にプラグイン設定を投入するコマンドは無い。管理画面の
`POST /admin/ai-chat-assistant/settings`（`DashboardController`）が書き込み口で、
実体は `plg_ai_chat_assistant_config` の 1 行。シードでは `seed.php.tmpl` が
Doctrine の `Config` Entity を直接更新する（管理画面と同じ列）。

`mcp_order_payment_id` は `dtb_payment.id=3`（銀行振込、`Cash` クラス、visible）。
EC-CUBE 標準 install の初期データで存在し、販売種別 1 の配送から使えることを確認済み。

### API キーの暗号化

`bench/.env` は単純な `KEY=VALUE`（`OPENAI_API_KEY` / `ANTHROPIC_API_KEY` /
`GEMINI_API_KEY`）。シードはコンテナ内の PHP からこのファイルを読み、
`Plugin\AiChatAssistant42\Service\ApiKeyEncryptor` で暗号化してから
`plg_ai_chat_assistant_config.api_key_*` に入れる。平文では入れない。

暗号鍵は `ApiKeyEncryptor` に注入される `%kernel.secret%` で、EC-CUBE 4.2 の
`app/config/eccube/packages/framework.yaml` では
`framework.secret: '%env(ECCUBE_AUTH_MAGIC)%'` にマップされている（環境変数
`APP_SECRET` ではない）。bench は `ECCUBE_AUTH_MAGIC=bench-magic` に固定している。

### `.env` と PHP のメモリ

- EC-CUBE の clone には `.env` が含まれず、インストーラ/フレームワークが読むのは
  コンテナ内 `/var/www/html/.env`。Apache/mod_php は compose の `environment:` を
  見ないため、`bench/scripts/up.sh` が起動時に bench のキーを毎回書き直す。
  （`ECCUBE_AUTH_MAGIC` が欠けると CLI と Apache で `kernel.secret` がずれ、
  暗号化した API キーを復号できない。）
- `php:8.1-apache` の既定 `memory_limit=128M` では `eccube:plugin:install` が OOM
  した。`compose.yml` の起動時に `memory_limit=512M` を設定し、スクリプトでも
  `php -d memory_limit=512M` を付ける。

### DB の取り出し方（実測）

ホストから `/var/www/html/var` は見えない（named volume）。

```bash
docker compose -p eccube-bench -f bench/compose.yml exec -T eccube \
  sqlite3 -json /var/www/html/var/eccube.db "SELECT ..."
```

`sqlite3` は 3.40.1（`-json` 対応、0 行なら出力なし）。`state.py` はこの方法で
5 本の SELECT を実行する。

### スナップショットとリセット（実測）

- スナップショット: コンテナ内で
  `sqlite3 /var/www/html/var/eccube.db ".backup '/var/www/html/var/bench-baseline.db'"`。
  ベースラインは var ボリューム内に置く（ホストには出さない）。
- 復元: `sqlite3 /var/www/html/var/eccube.db ".restore '/var/www/html/var/bench-baseline.db'"`。
  `.backup` / `.restore` は SQLite 3.40.1 で動作を確認。
- **レート制限も戻す必要がある。** `/.well-known/mcp.json` を 1 回叩いた後に
  `/var/www/html/var/cache/{dev,prod}/pools/app/...` へ `mcp.ratelimit.*` の
  ファイルが作られることを確認した。`cache.app` は FilesystemAdapter なので、
  DB だけ戻すと前のタスクの回数カウンタが残る。
- そのため `reset.py restore` は DB 復元後に
  `var/cache/*/pools/app/*` と `var/sessions/*/sess_*` を消す。
  `RateLimitLock` の `/tmp/ai_chat_assistant_ratelimit_*.lock` は flock 用で
  カウントを持たないため消さない。

## 状態投影（`bench/eccube/state.py`）

対象会員（`bench-buyer@example.com`）について、以下だけを正規化 JSON にして
SHA-256（`sort_keys=True`, UTF-8, separators 固定）を取る:

含める:

- `order_count` と `orders`（`order_no` 順）: `order_no` / `payment_method` /
  `subtotal` / `delivery_fee_total` / `tax` / `total` / `shipping_count` /
  `items`（`product_class_id` と `quantity` の多重集合）
- `product_class_stock`: fixtures に宣言した規格の `product_code` と `stock`
- `drafts`: `count`、`statuses`（多重集合、ソート済み）、`status_counts`

含めない: `id`、`create_date` / `update_date` / `order_date`、セッション、
`plg_ai_chat_assistant_log`。

純粋関数 `build_projection`・`canonical_json`・`projection_sha256` は
コンテナなしでテスト可能。`load_projection` だけが docker compose 経由で DB を読む。

## テスト

`bench/tests` は起動済みの bench コンテナに対して実行する。各結合テストは
テスト前にスナップショットを取り、変更後に必ず復元する。

- `test_state.py`: ID・日時・ログの変化で不変、注文追加・在庫減・ドラフトの
  status/件数変化で変化すること。
- `test_reset.py`: スナップショット → 破壊 → 復元 → 投影ハッシュ一致。

## 未確認・今後の範囲

- `bench/.env` の既定の取り込み元はこの開発機の
  `~/OS/home/Codes/github.com/routeflags/ai-citation-monitor/.env`。
  別の環境では `BENCH_ENV_SOURCE=/path/to/.env` で上書きする。
- tau2-bench の依存は S-06 で入れた（下の「tau2 の導入と retail smoke」）。本計測
  （retail base 114 件）は未実行。ユーザーシミュレータのモデルは上流既定のまま。
- `bench/eccube_tau2/`（EC-CUBE 用の自前ドメイン）とランナーは S-05 で追加した。
  S-08 でチャット面 7 タスク × 3 モデル × 3 試行は実行済み（上の S-08 節）。
  MCP 面の本計測（S-07）は未実行。
- MCP クライアント（S-02）・チャットクライアント（S-03）・タスク（S-04）は
  S-01 の範囲外。OAuth クライアントと会員は e2e と同じテーブル/値を用意済み。
- レート制限のリセットは「`pools/app` にカウンタが載る」ことと「復元で消える」
  ことをファイル経由で確認した。429 を実際に発生させての再現は行っていない。
- `make verify` の PHP syntax check は `bench/.ec-cube` 配下の EC-CUBE 本体も
  走査する（`Tests/Docker/dbs` と同様の除外は既存スクリプトに入れていない）。
  構文チェック自体は通過するが、PHP 8.2 の deprecation 警告がログに出る。
- `make verify` の PHPCS はプラグインルートの `vendor/` が必要（既存の前提）。

## Amazon ESCI ベンチマーク（Issue #42）

EC-CUBE の商品検索・推薦の品質を、外部研究と比較できる数字にするための独立した
評価プログラム。**τ-bench とは別の評価軸**で、ESCI スコアと pass^k を合成しない。

- 計画: [../Documents/ESCI_BENCH_PLAN.md](../Documents/ESCI_BENCH_PLAN.md)
- 結果: [../Documents/ESCI_BENCH_RESULTS.md](../Documents/ESCI_BENCH_RESULTS.md)
- 手順・仕様・出力: [esci/README.md](esci/README.md)

### 既存 τ-bench との分離

| | τ-bench | ESCI |
| --- | --- | --- |
| compose | `bench/compose.yml` | `bench/esci/compose.yml` |
| プロジェクト名 | `eccube-bench` | `eccube-bench-esci` |
| ポート | 8091 | 8093 |
| EC-CUBE 実体 | `bench/.ec-cube` | `bench/.ec-cube-esci` |
| ボリューム | `bench_*` | `esci_*` |
| DB | SQLite | PostgreSQL 17（`postgres` サービス。並列実行のため） |
| スナップショット | `bench-baseline.db` | `bench/.esci-data/snapshots/esci-baseline.sql`（`pg_dump`） |
| 商品コード | `BENCH-*` | `ESCI-JP-<product_id>` |

データ・キャッシュ・fixture JSON・実行結果・生ログは `bench/.esci-data/`（gitignore）。

### コマンド

```bash
make bench-esci-data                       # 固定 commit の上流データ取得・検証（約 1.2GB）
make bench-esci-up                         # ESCI 専用 EC-CUBE（8093）を起動
make bench-esci-seed ESCI_SPLIT=train ESCI_QUERIES=5 ESCI_SEED=300
make bench-esci-run ESCI_SURFACE=bm25-title ESCI_SPLIT=train ESCI_QUERIES=5
make bench-esci-report ESCI_RUN_DIR=bench/.esci-data/runs/<run-id>
make bench-esci-down
```

面: `random` / `bm25-title` / `bm25-full` / `llm-candidates`（Track A）、
`ec-cube-standard` / `mcp+llm` / `chat+llm`（Track B）。

### テスト

```bash
uv run --project bench pytest bench/tests            # ESCI を含む全テスト
# コンテナを使う冪等性テストのみ有効化する場合
ESCI_DOCKER_TESTS=1 uv run --project bench pytest bench/tests/test_esci_fixtures.py
```

### 上流とライセンス

`amazon-science/esci-data`（Apache-2.0）の commit
`7916cdf6ab75a462e77f20ab40428a10923998d5` に固定。上流コードはコピーせず、
採点・データ処理は `bench/esci/` に独立実装する。帰属と改変は
[esci/NOTICE](esci/NOTICE)。API キーは `bench/.env`（gitignore）。
