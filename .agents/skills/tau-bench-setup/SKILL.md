---
name: tau-bench-setup
description: τ-bench（τ²/τ³-bench）を既存プロジェクトに導入し、エージェントや出荷物を計測する手順と落とし穴。ベンチの配管を作る・実測する・点数を読むときに使う。このリポジトリでは bench/ と Documents/TAU_BENCH_*.md が実例。
---

# τ-bench の導入と計測

実例はこのリポジトリの `bench/`、`Documents/TAU_BENCH_PLAN.md`、`Documents/TAU_BENCH_SCHEDULE.md`、
`bench/RESULTS_S07.md` / `RESULTS_S10.md`。以下はそこから抽出した手順と、実際に踏んだ落とし穴。

## 0. 最初に決める 3 つ

1. **何を測るか**: モデル単体（公開タスクをそのまま）か、出荷物（自前のプロンプト・ツール・ループ、
   つまり `evaluate_simulation` を使わない黒箱計測）か。後者なら採点は自前（§3）。
2. **土台**: `sierra-research/tau2-bench` を commit で pin する。旧 `tau-bench` は README が非推奨。
3. **面**: API / MCP / Web チャット等、複数あるなら別々に測る（別プロジェクト名・別ポートで並列化）。

## 1. 導入（pin とデータ）

- `pyproject.toml`: `tau2 @ git+https://github.com/sierra-research/tau2-bench.git@<commit>`（当 repo は v1.0.1
  = `fc0055dc4e0a316c3f83133267fbd6faaa770992`）、`requires-python = ">=3.12,<3.14"`（uv が 3.12/3.13 を入れる）。
- v1.0.1 の事実: CLI に `--dry-run` / `--language` / `tau2 judges` は**無い**（v2.0.0 側の機能）。
- **wheel に `data/` が入らない**。`TAU2_DATA_DIR` を自前で用意し、`data/tau2/domains` と
  `data/tau2/user_simulator` を sparse checkout する（上流の `results/` と `voice/` は重いので除く）。
- `.env` は import 時にカレントディレクトリから python-dotenv で読まれる。CLI 起動前に環境変数を export する。

## 2. 自前ドメイン（fork しない）

- `tau2.registry.registry` に `register_domain` / `register_tasks` / `register_agent_factory` を呼ぶ。
  ドメインが用意するもの: Pydantic `DB` サブクラス、`ToolKitBase` + `@is_tool(ToolType.READ|WRITE)` の
  メソッド、`get_environment(solo_mode=False, ...)`、`get_tasks(task_split_name)`、`get_tasks_split()`（**`base` 必須**）。
- ツールは普通の Python メソッドでよい。型注釈と docstring から function schema が作られる。
- タスクは `tasks.json`（tau2 の `Task`）に、**期待状態は別ファイル**（`expectations.json`）に置く。
  期待状態には `expect`（投影と同形） / `outputs` / `outputs_any` / `forbidden` / `required_tools` / 面の上書き。
- 黒箱エージェントは `HalfDuplexAgent` を継承し `get_init_state` / `generate_next_message` の 2 つを書く。

## 3. 採点は自前で（重要）

- **tau2 の `evaluate_simulation` は使わない**。`set_state()` が `initialization_actions` と
  trajectory の WRITE ツールを**再実行**するので、ツールが HTTP で実 DB を叩く作りのままだと
  評価のたびに注文が二重に作られる（`src/tau2/evaluator/evaluator_env.py:85-131`）。
- 代わりに `Orchestrator.run()` で会話を回し（ユーザーシミュレータ・メッセージ・コスト記録は
  tau2 のものをそのまま使う）、**会話が終わってから実 DB を投影して比べる**。
  リセットの順序: 復元 →（面の設定）→ 会話 → 採点。
- 投影は意味のある列だけ（`id` / 日時 / ログは除く）。自動採番の値（注文番号など）は比較から外す。
  構造比較（正規化 JSON）で行う。送料・手数料の明細行のように **NULL を含む行**を投影が
  落とさないようテストで固定する（`int(None)` で落ちた）。
- **`outputs` は全会話の assistant メッセージを走査**する。最終メッセージだけ見ると、正しい回答の後に
  締めの挨拶が来る日本語会話で 0 点になる（実測）。tau2 の `CommunicateEvaluator` と同じ
  「大文字小文字無視・`,` 除去の部分一致」に揃える。
- 短い語（`在庫` / `注文` など）は 0 ツール回答でも当たる。**`outputs_any`（OR グループ）**で言い回しの揺れを
  吸収し、**`required_tools`（1 つ以上呼ばれたこと）**を必須にする。
- **面の上書きとツール使用の受け渡しを採点まで腕ぐ。** チャット面の trajectory には `tool_calls` が無いので、
  エージェントが記録した `tools_used` を `score(..., tools_used=...)` に渡し、`load_expectation(id, surface=...)`
  で面ごとの期待値を読む。片方だけ入っていると、記録には `tools_used` が並ぶのに全件 `missing_required_tools`
  になって 0 点が並ぶ（実測: チャット面 63/63 が 0 点）。
- **文字列一致の正規化で Markdown の強調と全角コロンを吸収する。** 3 モデルが揃って `**在庫数**: 1個` と書くので、
  `在庫数: 1` が当たらない。空白は落とさない（`在庫数: 1` が `在庫数: 10` にも当たる）。
- `required_tools` は**「リストのどれか 1 つ以上」**。参照手順が使ったツールをそのまま必須にすると、別の正しい
  経路（`search_products` の URL を答える等）で落ちるし、「見積りはしない」タスクで `prepare_order` を必須に
  すると期待状態（ドラフト 0 件）と矛盾する。
- `pass^k` は `C(s,k)/C(n,k)` のタスク平均。tau2 の `compute_metrics` は `evaluation_criteria` が無い
  タスクで `KeyError: 'num_agent_actions'` になるので、`pass_hat_k` を使って自前で計算する。

## 4. 使い捨て環境

- 専用の compose プロジェクト・ポート・ボリューム（`BENCH_PROJECT` / `BENCH_PORT` で並列化）。
  既存の検証用スタックには相乗りしない。
- 試行ごとにベースラインへ復元（SQLite の `.backup` / `.restore`）。**レート制限のキャッシュとセッションも消す**
  （ファイルキャッシュに載る）。OAuth のトークン行も消えるので**認証はタスク×試行ごとに取り直す**。
- シードはべき等。実注文など副作用のあるタスクは明示フラグ（例 `BENCH_ALLOW_ORDER=1`）でのみ実行する。
- 常駐サーバを通す面で**モデルを切り替える**なら、復元の**後**にアプリの設定を書き換え、書き戻しを読む。
  さらにアプリのログで「実際にその provider/model で動いたか」を確かめる。
- アプリ側のログにしかトークン数が無いことがある。費用は追えないがトークン合計は記録できる。

## 5. タスクの書き方（実例から学んだこと）

- ユーザーの台本にツール名・手順を書かない。目的と状況だけを書く。
- `task_instructions` と期待状態を矛盾させない（「注文はしない」と書きつつ期待が注文+1、など）。
- **1 エピソードで再現できない前提を作らない**（15 分の期限切れは試行ごとの復元では残らない）。
  必要なら実行前の準備ステップをランナーに持たせるか、split から外す。
- `required_tools` は参照手順（`replay.json`）から導く。拒否が正解のタスクも、根拠を確かめるツールを入れる。
- `forbidden` に内部識別子（`customer_id`）と他人の注文番号を置く。
- ユーザーシミュレータは逸脱する（架空の商品名を質問する）。`persona` / `known_info` で
  「店の商品名を自分で作らない」と明示する。
- `replay.json` に参照手順を持たせ、**期待状態が実際に再現できることをテストで固定**する。

## 6. 計測の作法

- ユーザー役のモデルは全モデルで**同じ 1 本に固定**する（比較の条件を揃える）。
- エージェントのモデルは各プロバイダの既定（`is_default`）から選ぶ。
- `temperature` を拒否するモデルがある（`anthropic/claude-sonnet-5`）。CLI に LLM 引数を渡す口を用意し、
  そのモデルだけ `{}` を渡す。**条件が完全には揃わないことを結果に明記**する。渡し忘れると全試行が
  `infrastructure_error`（reward 0）で静かに混ざるので、集計前に `termination_reason` を見る。
- 再計測は **(面, モデル, タスク, 試行) をキーに新しい記録で上書き**して集計する（ディレクトリを分けたまま
  足し算すると重複する）。どのディレクトリを正とするかをレポートに書く。
- `tool_errors` と `tool_refusals` を分ける。仕様どおりの拒否（在庫不足・上限超過・`Order not found.` 等）を
  障害として数えると、エラー率が意味を失う。
- 費用は `agent_cost + user_cost`（tau2 の画面の Cost は agent だけのことがある）。
- **全件 1.000 は天井**。読み違える前に、タスクの矛盾と緩い採点を先に潰す。
- 順序: スタブ（LLM なし）で配管を検証 → 1 モデル × 修正した数タスク × 3 試行で再確認 → 全件。
- 目安: 公開 retail の 1 エピソード ≈ $0.06。自前 19 タスク × 3 試行 × 3 モデル ≈ $7、40〜60 分。

## 7. 委託と検証

- 1 タスク = 1 サブエージェント。結果が返ったら**自分で完了条件のコマンドを回して**確かめる。
- 採点やタスクの変更には**回帰テストを同じ変更に含める**（テストが無い変更は不完全として差し戻す）。
- `bench/` は**必ずコミットする**。untracked のままにすると `git clean` などで消える（実際に消された）。
  秘密情報（`.env` / `.venv` / EC-CUBE 本体 / ダウンロードした tau2 のデータ）は gitignore する。
