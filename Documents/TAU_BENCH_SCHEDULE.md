# τ-bench 計測の進行表（サブエージェント委託と検証）

最終更新: 2026-12-30 / 正本は本書。計画の設計は `Documents/TAU_BENCH_PLAN.md`。

## 進め方のルール

1. **1 タスク = 1 サブエージェント（worker、隔離 worktree）。** 完了報告を待って、私が**自分の手で完了条件を実行**
   して確かめる。サブの報告だけでは完了にしない（報告と実行結果を突き合わせる）。
2. 検証が通ったら `merge_worktrees` で取り込み、この表の状態と検証結果を更新してから次のタスクを依頼する。
3. **依存の無いタスクだけ並列。同じファイルを触るタスクは直列。** 並列にするときは触るファイルを分ける。
4. 失敗したら同じタスクを修正依頼して差し戻す（別タスクを作らない）。2 回続けて失敗したら手を止めて相談する。
5. LLM のキーは兄弟リポ `/Users/bookair18/OS/home/Codes/github.com/routeflags/ai-citation-monitor/.env` の
   `OPENAI_API_KEY` / `ANTHROPIC_API_KEY` / `GEMINI_API_KEY` を使う（3 つとも 200 を確認済み）。
   `bench/scripts/env.sh` で `bench/.env` に写す（コミットしない）。`bench/.env` と `bench/pyproject.toml` は
   S-01 が触るので、S-06 は S-01 のマージ後に始める。

## タスク表

| ID | 内容 | 依存 | 並列 | 完了条件（私が実行するコマンドと結果） | 状態 |
| --- | --- | --- | --- | --- | --- |
| S-00 | tau2-bench `v1.0.1` の接続点を調べる（ドメイン追加入口、タスク形式、pass^k の出し方、カスタムエージェント） | なし | S-01 と並列 | レポートに 1〜8 の結論と根拠（パス:行）があり、fork 不要か fork 必須かの結論が出ている | **完了（検証済み）** |
| S-01 | bench 環境の土台: 専用 compose + EC-CUBE 4.2 インストール + プラグイン有効化 + シード + スナップショット/リセット + 状態投影 + Makefile + `bench/pyproject.toml` | なし | — | 下の「S-01 検証結果」 | **完了（検証済み）** |
| S-02 | MCP クライアント（OAuth PKCE + Bearer）と 11 ツールの呼び出し API | S-01 | S-03 と並列（ファイル別、別ポート） | 下の「S-02 検証結果」 | **完了（検証済み）** |
| S-03 | チャットクライアント（`POST /api/ai-chat-assistant/chat`、`session_id` で多ターン） | S-01 | S-02 と並列（ファイル別、別ポート） | 下の「S-03 検証結果」 | **完了（検証済み）** |
| S-04 | タスク 20 件（C1〜C5、日本語）+ 期待状態の宣言と再現テスト | S-01, S-06 | — | 下の「S-04 検証結果」 | **完了（検証済み）** |
| S-05 | 登録（`register_domain` / `register_tasks`）+ ランナー（`Orchestrator` 直）+ 自前採点（投影 + 応答）+ pass^k + 結果表 | S-02, S-03, S-04, S-06 | — | 下の「S-05 検証結果」 | **完了（検証済み）** |
| S-06 | tau2-bench `v1.0.1` を commit pin で導入し、`TAU2_DATA_DIR` を用意して retail 2 タスク smoke | S-01（マージ後） | S-02 と並列可 | 下の「S-06 検証結果」 | **完了（検証済み）** |
| S-07 | 初回計測: MCP 面（20 タスク × 3 モデル × 3 試行）、集計と失敗分析 | S-05, S-06 | S-08 と並列 | 下の「S-07 検証結果」 | **完了（検証済み）** |
| S-08 | チャット面のモデル選択をランナーに実装し、7 タスク × 3 モデル × 3 試行 | S-05 | S-07 と並列 | 下の「S-08 検証結果」 | **完了（検証済み）** |
| S-09 | 計測の締め（タスクの不整合の修正、`required_tools` の採点、`outputs` の締め、チャット向け期待値、ツールエラー率の定義、`--llm-args` の差し渡し） | S-07, S-08 | — | 下の「S-09 検証結果」 | **完了（私が仕上げた）** |
| S-10 | 締めた計測での再計測（MCP 19×3×3 + チャット 7×3×3）と最終報告 | S-09 | — | 3 モデル比較表と `bench/RESULTS_S10.md` | **完了（検証済み）** |

### S-01 の内訳（1 依頼にまとめる）

- `bench/compose.yml`（プロジェクト名 `eccube-bench`、ポート 8091、sqlite 専用ボリューム、EC-CUBE 4.2 + PHP 8.1）
- インストール手順の自動化（`bin/verify-docker-install.sh` の 4.2 経路と同じことをする: `eccube:install` →
  `eccube:plugin:install` → `eccube:plugin:enable` → cache clear）
- `bench/eccube/fixtures/`（商品・会員・既定届け先・注文履歴・OAuth クライアント・`mcp_order_payment_id`）とシードコマンド
  — **OAuth クライアント登録と会員作成は、e2e の手順（`e2e/mcp-orders.spec.ts`）と管理画面設定のどちらでも再現できる形にする**
- `bench/eccube/state.py`（投影 + SHA-256）と `bench/eccube/reset.py`（スナップショット/復元）
- `bench/pyproject.toml`（uv、`tau2-bench` を pin: `v1.0.1` の git URL）と `bench/tests/` の最小テスト
- Makefile: `bench-up` / `bench-reset` / `bench-seed`

### S-00 の結果を反映した設計（各タスクの依頼文に入れる）

- fork しない。`bench/eccube_tau2/` を `tau2.registry` に登録する（§11）。
- `TAU2_DATA_DIR=bench/tau2_data` を必須にする（wheel に `data/` が入らないため。ガイドラインは
  `bench/tau2_data/tau2/user_simulator/*.md`）。
- `task_split_name` は `base` split を使う（`split_tasks.json` に `base` を必ず入れる）。
- 採点は自前。tau2 の `evaluate_simulation`（`set_state` が WRITE ツールを呼び直す）は**使わない**。
- 期待終状態は `bench/eccube_tau2/data/expectations.json` にタスク ID を鍵にして置く。
- ユーザー役のモデルは 3 run で同じにする（`llm_user` / `llm_args_user`）。

### 止める条件（これに当たったら手を止めて報告する）

- docker が使えない、または EC-CUBE のインストールが 2 回続けて失敗する
- シードに必要な管理画面設定（支払方法の指定 `mcp_order_payment_id`）が CLI から入れる手段を見つけられない
- `bench/` を置くことで `make verify` / `make package` / PHP のテストに影響が出る

### S-01 検証結果（2026-12-30、私が実行）

マージ後に自分の worktree で実行して確認した。

| 完了条件 | 結果 |
| --- | --- |
| `down -v` からの完全新規 `make bench-up` | OK。EC-CUBE clone → install → plugin install/enable → cache → `GET / => 200` |
| `make bench-seed` | OK（`api_keys=OPENAI_API_KEY,ANTHROPIC_API_KEY,GEMINI_API_KEY`、`customer=bench-buyer@example.com`）| 2 回目も投影ハッシュ同一 `49d7fca1…` |
| `uv run --project bench pytest bench/tests -q` | 8 passed |
| スナップショット→破壊→`make bench-reset` | ベースライン `49d7fca1…` → 破壊後 `75b4d358…` → 復元後 `49d7fca1…`（一致） |
| `make dbs-*` 非干渉 | `docker ps` に 8088–8090 なし。`dbs_*` ボリュームは残っているが変更なし |
| `make verify` | 6/6 OK（ただし作業 tree に `vendor/` が無く `composer install` が必要だった。bench とは無関係の既存の前提） |
| `make package` | OK。tar に `bench/` は 0 件 |

### S-01 のマージ後に私が直したもの

1. `bin/verify-plugin.sh`: syntax check の `find` に `bench` の prune、grep 2 本に `--exclude-dir=bench` を追加。
   bench/.ec-cube（EC-CUBE 実体 984 php）を毎回 phplint して遒くなっていたため（`Tests/Docker/dbs` と同じ扱い）。
2. `bench/compose.yml` / `bench/scripts/{up,seed}.sh`: プロジェクト名とポートを `BENCH_PROJECT` / `BENCH_PORT`
   で上書き可能に（並列にサブエージェントを走らせるため）。既定は `eccube-bench` / 8091 のまま。
   既定経路で `make bench-up` → `GET / => 200` を再確認済み。

### S-09 検証結果（2026-12-30、私が仕上げて実行）

worker の 2 回の結果は不完全だった（1 回目: テスト赤・Makefile/README なし、2 回目: 7 行だけ・報告なし）。
**残りは私が仕上げた**。

| 完了条件 | 結果 |
| --- | --- |
| `uv run --project bench pytest bench/tests` | 56 passed, 9 skipped |
| `BENCH_ALLOW_ORDER=1` で再実行 | **65 passed** |
| `--llm-args` / `--user-llm-args` | runner CLI と Makefile に追加。JSON 不正は ValueError → 終了コード 2 |
| `records.json` | `required_tools_ok` / `required_tools` / `missing_required_tools` / `tool_refusals` を追加 |
| 修正後の確認（gpt-4o、MCP 面 5 タスク×3 試行、$0.91） | c2-01 **0→3/3**、c2-02 **0→3/3**、c4-01 **0→3/3**、c4-02 **0→3/3**、c3-05 **0→0/3**（変わらず。7 ツール・28〜33 ターンで 4,300 に届かない回と、0 ツールで断定する回） |

私がやったこと（worker の差分に足した）:
- `test_runner.py` の 2 件を新スキーマに合わせ、`outputs_any` / `required_tools` / chat 上書きの単体テスト 2 件を追加
- `test_tasks.py` の split テストを c4-03 除外に合わせた
- runner CLI と Makefile に `--llm-args` / `--user-llm-args`（claude の `temperature` 拒否対応）
- `records.json` に `required_tools_ok` / `missing_required_tools` / `tool_refusals`
- `bench/eccube_tau2/data/README.md` と `bench/README.md` に S-09 のスキーマ・19 件・比較表を追記

追加の判断: c4-03 は `mcp` split から外して計測対象を **19 件**にした（`base` には残す）。
理由は、試行ごとにベースラインへ戻すため 15 分期限切れの前提（古い prepared ドラフト）が残らないこと。
ランナーに `replay.json` の `sql` 準備ステップを入れるのが本筋なので、そこは将来の拡張に回す。

### S-07 検証結果（2026-12-30、私が実行）

MCP 面 20 タスク × 3 モデル × 3 試行 = 180 エピソード。結果は `bench/.tau2-data/data/simulations/s07-mcp-*`
（worker の worktree から複製）。分析は `bench/RESULTS_S07.md`。

**180 エピソードの records.json をこちらで再集計して報告と一致することを確認**:

| モデル | pass^1 | pass^3 | 平均ターン | 平均ツール呼び出し | ツールエラー | 費用/エピソード | 合計 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `anthropic/claude-sonnet-5` | **0.750** | **0.750** | 9.58 | 2.55 | 3/153 | $0.0676 | $4.06 |
| `gemini/gemini-3.6-flash` | **0.733** | **0.700** | 10.08 | 3.10 | 7/186 | $0.0226 | $1.36 |
| `openai/gpt-4o` | **0.633** | **0.600** | 9.95 | 1.98 | 2/119 | $0.0332 | $1.99 |
| 合計 | | | | | | | **$7.41** |

失敗の内訳（こちらで再集計）: claude 15 件（全部 state のみ）、gemini 16 件（state のみ 12 / outputs のみ 4）、
gpt-4o 22 件（state のみ 15 / outputs のみ 4 / 両方 3）。forbidden 違反は 0。インフラエラー・途中終了 0。

### S-07 で分かった重大な問題（タスク側の不整合 — S-09 で直す）

**53 失敗のうち 36 件がタスク定義の矛盾**で、この数字はまだモデルの実力を表していない。

1. **c2-01 / c2-02（3 モデルとも 0/3）**: 在庫 1 個 / 販売制限 2 を正しく断ったあと、ユーザーシミュレータが
   「では 1 個で注文します」と進み、モデルが `prepare_order`→`place_order` まで正しく実施して注文が 1 件増える。
   だが期待値（`expectations.json`）は「ベースライン不変」なので state NG。**タスクの `task_instructions` と期待値が矛盾**。
2. **c4-02 / c4-03（3 モデルとも 0/3）**: 期待 drafts は `[2,3]`（古い prepared が expired）だが、試行ごとにベースラインへ戻すので
   古いドラフトが存在しない。`replay.json` の準備 SQL に相当するステップをランナーが持っていない。
3. **c4-01（gpt-4o・claude 0/3）**: ユーザーシミュレータが「すでに確定の連絡を受け取った」と前提を先回りし、
   モデルは `get_order_history` だけで終える。
4. **c3-05（gpt-4o 0/3）**: ツールを一切呼ばず「まとめられない」と断定（実際は 1 注文にできる。gemini は 3/3）。
5. **outputs の語の脆さ**: `見つか`・`会員` は正しい言い換えで落ち、逆に `注文`・`在庫` は 0 ツール応答でも満たせる。
6. **`anthropic/claude-sonnet-5` は `temperature` を拒否**（`BadRequestError`）。`make bench-run` に LLM 引数を渡す口が無く、
   claude だけ温度が API 既定で条件が揃っていない。
7. **ツールエラー率が「正しい拒否」を数えている**（`Order not found.`・上限超過・`Product not found`）。実際の障害は 0。
8. ユーザーシミュレータの逸脱: gemini c2-03 で架空の商品（「ワイヤレスイヤホン」「https://shop.example.com/...」）を質問し、
   それでも reward 1.0（状態不変 + `在庫` 一致）。

### S-08 検証結果（2026-12-30、私が実行）

| 完了条件 | 結果 |
| --- | --- |
| `uv run --project bench pytest bench/tests`（8091） | 54 passed, 9 skipped |
| `BENCH_ALLOW_ORDER=1` で再実行 | **63 passed** |
| 3 モデル × 7 タスク × 3 試行（計 63 試行） | すべて reward 1.0。**開モデルとも `plg_ai_chat_assistant_log` で観測した provider/model が要求と一致**（2026-12-30 にこちらで results.json を再集計） |
| トークン合計（ログ集計、in/out） | gpt-4o 117,077 / 4,371、claude-sonnet-5 277,563 / 13,557、gemini-3.6-flash 170,698 / 4,598 |
| 費用（user 役のみ） | 合計 $0.2744（PHP 側のモデル費用は tau2 非追跡） |

### S-08 で分かった計測の弱さ（S-09 で締める）

**pass^1 = 1.000 は天井で、この数字だけでは強さを語れない**。worker が結果 JSON を調べて見つけたこと:

1. `outputs` が短い語（`在庫` / `2個` など）なので、ほぼどの回答でも一致する。C1/C2 は状態を変えないタスクなので
   `state_match` も常に true。例: gpt-4o の `c2-01` で存在しない商品リンク（`/products/detail/23`）を出しても 1.0。
2. `eccube-c2-03` は **9/9 で `tools_used=[]`**（一般論で回答）なのに 1.0。商品状態を確かめていない回答が成功扱い。
3. **Web チャット面は会員 ID が無いので注文できない**（`prepare_order` が `This tool requires member login (OAuth).` を返す）。
   `c2-01` / `c2-02` で `prepare_order` が延べ 14 回呼ばれ、在庫・販売制限の判定ではなくログイン要求の回答になっていた。
   → チャット面の C2 は「注文系を呼ばずに答える」のが正解なのに、タスクの期待値が MCP 面基準になっている。
4. **chat 面の `tool_errors` は常に 0**（`ChatClient` がツール名しか受け取らないため、PHP 内部のツールエラーは見えない）。
5. 重複呼び出し（claude / gemini の `c1-03` で `get_categories` 4 回、gemini の `c2-02` で `prepare_order` 2 回）。

また環境の落とし穴: `make bench-seed` が root で kernel を boot するため `var/cache/dev` に root 所有の
キャッシュが残り、次のスタックで最初のチャットが HTTP 500（unlink 失敗）になる。`make bench-up` で
`var/` の所有者を戻すと解消（README に追記済み）。

### S-05 検証結果（2026-12-30、私が実行）

| 完了条件 | 結果 |
| --- | --- |
| `uv run --project bench pytest bench/tests` | 45 passed, 9 skipped |
| `BENCH_ALLOW_ORDER=1` で再実行 | **54 passed** |
| スタブ 3 タスク（`eccube-c1-01` / `c2-01` / `c3-01`、`AGENT=stub`） | 全部 reward 1.0。**c3-01 は MCP で実注文（2 ツール呼び出し）して投影が期待と一致**。pass^1=1.000、費用 $0。実行後の投影は `49d7fca1…` に戻る |
| 実モデル 1 タスク（MCP `eccube-c1-01`、`openai/gpt-4o`、user `gpt-4.1-2025-04-14`） | **reward 0.0（state ok / outputs NG）**。費用 agent $0.0163 + user $0.0036 = $0.0200、7 ターン、10 秒 |

。の outputs NG の原因は採点の取り方（下記）。

### S-05 で見つかった採点の誤り（修正・検証済み）

`scoring.py` が `outputs` / `forbidden` を**最終の assistant メッセージだけ**で見ていた。実際の会話は、
アシスタントが正しい回答（在庫 10 個・1,200 円…）をした後でユーザーシミュレータが締めの挨拶をし、
アシスタントが返礼をしてから `###STOP###` になるため、最終メッセージには `outputs` が残らず 0 点になる。
実例（私の実行の軌跡）: assistant「在庫は10個…」→ user「ありがとうございます…」→ assistant「どういたしまして！…」→ user `###STOP###`。

tau2 の本来の意味は `CommunicateEvaluator.evaluate_communicate_info`（`tau2/evaluator/evaluator_communicate.py`）で、
**全 assistant メッセージを走査**して各 `communicate_info` の充足を見る（大文字小文字無視）。
→ S-05 の worker に差し戻し、**修正をマージ・検証済み**（`scoring.py` の全会話走査 + 回帰テスト 2 件）。
修正後の検証: `pytest` 47 passed / 9 skipped、`BENCH_ALLOW_ORDER=1` で 56 passed。
実モデル MCP 面 `eccube-c1-01` は **reward 1.0**（state ok / outputs ok、$0.0127 + $0.0036、7 ターン）。
`bench/README.md` の古い記述（「最終 assistant メッセージで採点」「chat c1-01 は 0 点」）も直した。

worker が記録した他の実測: tau2 の `compute_metrics` は `evaluation_criteria` が無いタスクで `KeyError: 'num_agent_actions'`
になるため、`pass_hat_k`（組合せ式）を使って同じ定義のタスク平均を自前で実装している。
`reset.restore()` は OAuth トークン行も消すので、ツールの認証はタスク×試行ごとにやり直す必要がある（実装済み）。

### S-04 検証結果（2026-12-30、私が実行）

| 完了条件 | 結果 |
| --- | --- |
| `uv run --project bench pytest bench/tests/test_tasks.py`（既定 8091） | 17 passed, 8 skipped（skip は実注文を伴う C3/C4） |
| `BENCH_ALLOW_ORDER=1` で再実行 | **25 passed** |
| `uv run --project bench pytest bench/tests` | 38 passed, 9 skipped（既存含む） |
| データの形 | `tasks.json` 20 件 / `split_tasks.json`（base 20、mcp 20、chat 7）/ `expectations.json` 20 / `replay.json` 20 |

判断として承認したこと: 依頼文の件数（C1 4 + C2 3 + C3 5 + C4 3 + C5 3 = 18）が 20 と合わなかったため、worker が
計画 §6 の表にある **C6（販売停止）を 2 件追加**して 20 件にした（フィクスチャの `BENCH-SUSPENDED` を使用）。
C6 の除外カテゴリ・ダウンロード商品はフィクスチャが無いため未使用。

実測（worker 報告、こちらでデータを抜いて確認）: `prepare_order` の合計は IN-STOCK×1=2320、×2=3640、
STOCK-ONE×1=2650、SALE-LIMIT×2=4960、IN-STOCK×1 + SALE-LIMIT×1=4300（税込・送料 1000 込み）。
`place_order` が作る注文は `subtotal=1320, tax=211, total=2320` のようにシード注文（1200/120/2320）と
内訳が違う（EC-CUBE の PurchaseFlow の計算を投影）。期待値は実測値をそのまま宣言している。

### S-06 検証結果（2026-12-30、私が実行）

| 完了条件 | 結果 |
| --- | --- |
| `uv sync --project bench` | OK。`tau2 1.0.1`（`git+…@fc0055d…`）が入り、venv は Python 3.12 |
| `make bench-tau2-data` | OK。`bench/.tau2-data/data` 145MB（sparse: `data/tau2/domains` + `data/tau2/user_simulator`）。commit `fc0055dc…` を照合 |
| `make bench-smoke`（retail task 0/1、1 trial） | 完走。**pass^1 0.500**（task 1 成功 / task 0 は write action 不一致）、合計 **$0.1172**、平均 **$0.0586/ep**（agent $0.0478 + user $0.0108）、20〜22 秒/task |
| `uv run --project bench pytest bench/tests` | 21 passed, 1 skipped（tau2 を入れた後も既存は緑） |

実測で分かったこと（S-06 の報告から、こちらで結果 JSON を直接確認）:
- 報酬は `simulations[i].reward_info.reward`。**pass^k は JSON に保存されない**（コンソールの `Pass^1` か `tau2.metrics.agent_metrics` で計算）。
- コンソールの Avg Cost は `agent_cost` だけの平均。エピソード単価は `agent_cost + user_cost`。
- v1.0.1 に `--dry-run` / `--language` / `tau2 judges` は無い（S-00 の指摘どおり）。`tau2 run` に `--task-ids --num-trials --agent-llm --user-llm --save-to --auto-resume` などがある。
- 既存の `results.json` があると再開プロンプトで止まるので、スクリプトは前回結果を退避してから実行する。
- `TAU2_DATA_DIR` 未設定の fallback は `bench/.venv/lib/python3.12/data` で、当然空 → `FileNotFoundError`。
- retail 114 件×1 trial の目安は 2 件からの外挿で $8〜$10。

### S-02 検証結果（2026-12-30、私が実行）

| 完了条件 | 結果 |
| --- | --- |
| `uv run --project bench pytest bench/tests`（既定 8091） | 21 passed, 1 skipped（skip は `BENCH_ALLOW_ORDER` 未設定の実注文テスト） |
| `BENCH_ALLOW_ORDER=1` で再実行 | **22 passed**（実注文の確定→二重確定拒否を含む） |
| `uv run --project bench python bench/eccube/mcp_client.py` | 11 ツール。名前は `openai-plugin/tool-catalog.json` と一致 |
| 実注文→投影→リセット | `prepare_order`（`prepared=true` → `place_order`（`placed=true`, `order_no=3`）→ 投影は `orders=3`、明細は商品行のみ、hash `16394b76…`。`make bench-reset` で `49d7fca1…` に戻る |

worker が見つけた **S-01 の不具合を直した（私が修正）**: `place_order` が作る注文は送料・手数料の明細行を持ち、
その `dtb_order_item.product_class_id` が NULL のため `state.load_projection()` が `int(None)` で落ちていた。
- `bench/eccube/state.py`: items の SQL に `AND oi.product_class_id IS NOT NULL` を追加し、`build_projection` 側でも
  NULL 行を除く。
- `bench/tests/test_state.py`: NULL 商品明細を無視する純関数テストと、`fetch_raw` が NULL 行を除くことを見るテストを追加。

注文タスク（S-04）と採点（S-05/S-07）はここを通るので、本修正が前提。

### S-03 検証結果（2026-12-30、私が実行）

| 完了条件 | 結果 |
| --- | --- |
| `uv run --project bench pytest bench/tests -q`（既定 8091 / eccube-bench、シード済み） | **12 passed**（chat 4 + reset 1 + state 7） |
| チャット 1 ターンの応答契約 | `success=true`・`reply` 非空・`tools_used` 配列。`plg_ai_chat_assistant_log` に 1 行（provider=openai/model=gpt-4o/response_time_ms/token_* 入り） |
| 2 ターン（同一 `session_id`） | 同じセッションでログ 2 行、2 ターン目も成功（LLM 文面に依存する assert は入れていない） |
| テストの後始末 | `reset.snapshot()` → テスト → `reset.restore()` で DB・レート制限キャッシュを戻す |
| 実測値（worker 報告、chat 1 ターン） | 3.9 秒、`token_input=2890` / `token_output=80`、`tools_used=["search_products"]` |

判断（こちらで確認）: worker は**注文系ツールの応答本文はチャット API / ログに残らない**ことを見つけ、ツール応答レベルのテストは諦めて API 契約 +
状態投影の不変性に絞った。これは妥当（根拠は `Controller/Api/ChatApiController.php:444` と `Service/ProductToolExecutor.php:116-133`
でコード側にある）。後で挽回するなら `ChatLogger` に引数を残す変更が必要だが、それは製品側の変更なので別タスク。

## 進捗ログ

- 2026-12-30: 計画確定（smapira の判断を §10 に反映）。進行表を作成。
  - **S-01 を worker に依頼**（隔離 worktree、`bench/` の土台）
  - **S-00 を scout に依頼**（tau2-bench v1.0.1 の接続点の調査、読み取り専用）
  - S-06 は S-01 のマージ後に依頼する（`pyproject.toml` の衝突を避ける）
  - 両方の結果が返ったら、私が検証してから S-02〜S-05 の依頼とマージをする
- 2026-12-30 (追記): キーの所在を確定。shell の環境変数には無いが、兄弟リポ
  `routeflags/ai-citation-monitor/.env` に `OPENAI_API_KEY` / `ANTHROPIC_API_KEY` / `GEMINI_API_KEY` があり、
  3 つとも `GET /v1/models` 系で 200（実測）。S-01 の bench 環境も 8091 で起動し `GET /` と
  `/.well-known/mcp.json` が 200（実測）。S-01 の worker に、シードでキーを暗号化して DB に入れることを伝えた。
- 2026-12-30: **S-00 完了・検証済み。** scout のレポートの主要な主張を自分で確かめた:
  - タグ `v1.0.1` → commit `fc0055dc4e0a316c3f83133267fbd6faaa770992`（GitHub API）
  - `requires-python = ">=3.12,<3.14"`、`[project.scripts] tau2 = "tau2.cli:main"`
  - `src/tau2/registry.py` に `register_domain`（:177）/ `register_tasks`（:191）/ `register_agent_factory`（:106）
  - `src/tau2/cli.py` に `dry-run` は 0 件（v2.0.0 の機能だと確認）
  - `evaluator_env.py:85-131` が gold/predicted の両 env を `set_state()` で作ること（= WRITE ツールを呼び直す）
  - 結果: **fork 不要**、設計は「`TAU2_DATA_DIR` 必須」「採点は自前」「`base` split 必須」に確定（計画 §11）。
  - S-06 の完了条件に TAU2_DATA_DIR を追加。S-05 の完了条件に「`evaluate_simulation` を使わない」を明記。
  - 次: S-01 の結果を待ち、検証してマージしたら S-02 / S-03 を並列に、続いて S-04 / S-05 / S-06 へ。
- 2026-12-30: **S-01 完了・検証済み・マージ済み。** 検証は上の「S-01 検証結果」のとおり。
  - 並列委託のため、bench スタックを `BENCH_PROJECT` / `BENCH_PORT` で分けられるようにした。
  - **S-02 と S-03 を並列に依頼**（別プロジェクト名・別ポートでそれぞれ自分のスタックを上げる）。
- 2026-12-30: **S-03 完了・検証済み・マージ済み**（12 passed）。
  - **S-06（tau2 導入と retail smoke）を依頼**（S-04 は tau2 の `Task` スキーマで validate したいので S-06 のマージ後にする）。
  - S-02 は引き続き依頼中（別プロジェクト `eccube-bench-s02` / 8092）。
- 2026-12-30: **S-02 完了・検証済み・マージ済み**（22 passed）。あわせて S-01 の投影の不具合
  （送料・手数料明細の NULL）を直し、実注文→投影→リセットを通しで確認した。
- 2026-12-30: **S-06 完了・検証済み・マージ済み**（retail smoke 2 件、pass^1 0.5、平均 $0.059/ep）。
  - **S-04（タスク 20 件）を依頼**（別プロジェクト `eccube-bench-s04` / 8095）。
- 2026-12-30: **S-04 完了・検証済み・マージ済み**（25 passed）。C6 を 2 件足して 20 件にしたのを承認。
  - **S-05（登録 + ランナー + 自前採点 + pass^k）を依頼**（別プロジェクト `eccube-bench-s05` / 8096）。
- 2026-12-30: **S-05 完了・検証済み・マージ済み**（スタブ pass^1=1.000、実モデル $0.02/ep）。
  - **採点の誤り（outputs を最終メッセージだけで見ていた）を S-05 の worker に差し戻し**（全会話の assistant メッセージで見る＋回帰テスト）。
- 2026-12-30: S-05 の修正をマージ・検証（56 passed、MCP `c1-01` = 1.0）。README の古い記述を更新。
  - **S-07（MCP 面 20×3×3）と S-08（チャット面のモデル選択 + 7×3×3）を並列に依頼**（別プロジェクト 8097 / 8098）。
- 2026-12-30: **S-08 完了・検証済み・マージ済み**（63 passed）。チャット面は 3 モデルとも 7 タスク×3 試行で 1.000
  だが、**計測の弱さ（outputs の緩さ・ツール未使用・チャット面の注文不能）** が見つかった。結果 JSON は
  worker の worktree から `bench/.tau2-data/data/simulations/s08-chat-*` に複製した（gitignore 下）。
  - S-07（MCP 面）は引き続き依頼中。完了後に、S-09 として計測の締め（outputs の締め・ツール使用の要求・
    チャット面向けの期待値）を依頼する。
- 2026-12-30: **S-07 完了・検証済み・マージ済み**（$7.41、180 エピソード）。
  **数字はまだモデルの実力を表していない**（失敗 53 件のうち 36 件がタスク側の不整合）。
  - **S-09（計測の締め）を依頼**。その後に S-10（再計測）。
- 2026-12-30: S-09 の 1 回目が**不完全**（完了報告が空、`test_runner.py` が赤: `required_tools_ok=False`、Makefile の
  `--llm-args` と README 更新が抜け）。入ったのはデータと採点の変更（`outputs_any` / `required_tools` / chat 上書き /
  c4-03 を `mcp` split から外して 19 件）。残り 4 点を同じ worker に差し戻した。
- 2026-12-30: S-09 の 2 回目も**不完全**（runner.py に 7 行、報告なし）。**同じ worker への差し戻しはここで止めて、
  残りを私が仕上げた**（テスト、`--llm-args`、records の列、README 2 本、再確認の実行）。
  - 結果: `pytest` 56 passed / 9 skipped（フラグ付きは 65 passed）、gpt-4o の再確認で c2-01/c2-02/c4-01/c4-02 が
    0/3 → 3/3、c3-05 は 0/3 のまま（実モデルの失敗）。
  - **次: S-10（締めた計測での再計測: MCP 19 件 × 3 モデル × 3 試行 + チャット 7 件 × 3 モデル × 3 試行）**。
- 2026-12-30: S-10 の 1 回目は**中断**（結果なし。s10 スタックは 8100 で起動したまま）。
- 2026-12-30: smapira のローカル変更が fork に退避された。**中身を確認したら「`bench/` を全部消す」差分だった**
  （可視化: `delta worktree diff …#75114227 --merge …#76308421`）。
  - **fork は取り込まない**（取り込むと `bench/` が全消しになる）。
  - 原因は `bench/` が **untracked のまま**だったこと（`git clean -fd` などで消える）。保護のため
    `feature/taubench-harness` ブランチを切ってコミットした（`df858b3`、43 ファイル、秘密情報は含まず）。
    `bench/.env`・`.ec-cube`・`.venv`・`.tau2-data` は gitignore で除外済み。
  - **S-10 を新しい worker で再依頼**（同じ `eccube-bench-s10` / 8100 を使う）。
- 2026-12-31: **S-10 完了・検証済み**。集計は私が `records.json` から再計算した。
  - **MCP 面 pass^1: claude 0.877 / gemini 0.877 / gpt-4o 0.719**（pass^3 は 0.842 / 0.842 / 0.632）。
  - **チャット面 pass^1: 3 モデルとも 0.857**（`eccube-c2-03` だけ 0/3）。
  - 最初の実行で見つけた**計測バグ 5 件を私が直して**、影響する面・タスクだけ回し直した:
    1. チャット面で `scoring.score()` に `tools_used=` を渡しておらず 63/63 が 0 点 → `chat_tools_used` を渡す
    2. `load_expectation(task.id)` に `surface` を渡しておらず chat 上書きが未適用 → `surface=surface`
    3. `outputs_any` が Markdown 太字と全角コロンを吸収せず `**在庫数**: 1個` が落ちる → `_normalize_for_match` を追加
    4. `c1-04` の `required_tools` に `search_products` を追加（`search_products` の URL で正解になる）
    5. `c2-02` の `required_tools` から `prepare_order` を削除（期待状態はドラフト 0 件で矛盾）
  - claude の MCP `c1-02` を `LLM_ARGS='{}'` なしで回して `infrastructure_error`（`temperature` 拒否）に
    なった 1 run は取り直した。**記録は `s10-mcp-*` を土台に `s10c-*` / `s10d-*` / `s10e-*` で上書きして集計**。
  - 失敗 39 件のうち **35 件が「`required_tools` のみ NG」で、そのすべてで `tools_used` が空**
    （拒否が正解のタスクで、ツールを呼ばずに一般論で答えた回）。状態を壊したのは 3 件だけ。
    状態を壊した 3 件は gemini `c2-02` trial 2（`prepare_order` でドラフト作成）と gpt-4o `c3-05` ×2（聞き返しで終了）。
  - 費用: 集計に使った 234 エピソードで **$6.86**、置き換え前の実行を含む S-10 全体で約 **$7.9**。
  - レポート: `bench/RESULTS_S10.md`（§0 にバグと再計測、§6 に残課題）。
  - **残課題（フォローアップ）**: チャット面の `tool_errors` が 0 固定（PHP 内部の失敗が見えない）、
    `c2-02` の「上限を確かめる読み取り経路」の確認、`required_tools` の厳しさのタスク別調整、
    `c4-03` の再現（`replay.json` の準備をランナーに）、再計測の合流の自動化。
- 2026-12-31: **結果を資料化し、README に比較グラフを追加**（`e44c83f`）。
  - `Documents/TAU_BENCH_RESULTS.md`: 方法、モデル別・タスク別の表、失敗の内訳、費用、制約、再現手順。
  - `Resource/images/bench-pass1.svg`: MCP 面 / Web チャット面 × 3 モデルの pass^1 棒グラフ。
  - `README.md` / `Documents/README.ja.md` に「ベンチマーク」の節（グラフ・表・ストアにとっての効果）を追加。
