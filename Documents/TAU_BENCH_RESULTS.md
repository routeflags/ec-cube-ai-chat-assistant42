# τ²-bench 計測: AI チャットアシスタントの結果整理

実施日: 2026-12-30〜31 / 対象: `AiChatAssistant42` 1.5.0

- 計画書: [TAU_BENCH_PLAN.md](TAU_BENCH_PLAN.md)
- 進行表: [TAU_BENCH_SCHEDULE.md](TAU_BENCH_SCHEDULE.md)
- 詳細ログと採点の全文: [../bench/RESULTS_S10.md](../bench/RESULTS_S10.md)
- 手順とコマンド: [../bench/README.md](../bench/README.md)

## 1. まとめ

![pass^1 by model: MCP server vs. Web chat](../Resource/images/bench-pass1.svg)

| 面 | `openai/gpt-4o` | `anthropic/claude-sonnet-5` | `gemini/gemini-3.6-flash` |
| --- | ---: | ---: | ---: |
| MCP 面 pass^1（19 タスク × 3 試行） | 0.719 | **0.877** | **0.877** |
| MCP 面 pass^3 | 0.632 | 0.842 | 0.842 |
| チャット面 pass^1（7 タスク × 3 試行） | 0.857 | 0.857 | 0.857 |
| チャット面 pass^3 | 0.857 | 0.857 | 0.857 |

- **pass^1** は「そのエピソードが 1 点になった割合」、**pass^3** は「3 回中 3 回とも成功した割合」。
  1 点は「DB の状態が期待どおり **かつ** 回答が条件を満たす **かつ** 必要なツールを呼んだ」。
- **MCP 面**は claude と gemini が同点、gpt-4o が 0.16 低い。差はほぼ
  「拒否が正解のタスクで、ツールを 1 回も呼ばずに一般論で答える」回数。
- **チャット面**は 3 モデルが同じ値。7 タスク中 6 つが 3/3 で、`eccube-c2-03` だけ全員 0/3。
- 費用は MCP 3 モデル $6.60、チャット 3 モデル $0.27（置き換え前の実行を含む S-10 全体で約 $7.9）。

## 2. 何を測ったか

EC-CUBE の実物（Docker 上に 1 から構築した EC-CUBE 4.2、プラグイン有効）を相手に、
**τ²-bench の方式**で 1 エピソードずつ会話を回す。

| τ²-bench の要素 | この計測での実装 |
| --- | --- |
| ユーザーを LLM が演じる | `tau2` の `Orchestrator` と `gpt-4.1-2025-04-14`（全モデル共通、`temperature=0.0`） |
| エージェントはツールで業務を実行する | **MCP 面**: `/mcp` の 11 ツール / **チャット面**: Web チャットの黒箱（`session_id` ごとに会話） |
| 採点は DB の終状態と最終応答 | 会話後に DB を投影して期待状態と比較 + 全会話の assistant メッセージを照合 + `required_tools` |
| 指標は pass^k | `k = 1, 3`（`C(s,k)/C(n,k)` のタスク平均） |

- 試行ごとに **DB をベースラインへ復元**してから会話する（注文やドラフトは残らない）。
- **MCP 面（19 タスク × 3 試行）**: 商品検索、在庫・販売制限、注文下見、注文確定、
  注文履歴、販売停止・非公開規格の拒否。注文するタスクでは `BENCH_ALLOW_ORDER=1` を明示。
- **チャット面（7 タスク × 3 試行）**: 読み取り系のみ（商品・カテゴリ・在庫・販売制限）。
  チャット面に会員 ID が無いため、注文・下見のタスクは置いていない。
- タスクは 20 件を設計し、1 エピソードで再現できない 1 件（15 分の有効期限切れ）を MCP 面から外している。

## 3. 結果（モデル別）

### 3.1 MCP 面（57 エピソード / モデル）

| モデル | pass^1 | pass^3 | 平均ターン | 平均ツール呼び出し | tool_errors | tool_refusals | 費用 / エピソード | 合計 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `openai/gpt-4o` | 0.719 | 0.632 | 9.19 | 1.86 | 0 | 2 | $0.0293 | $1.671 |
| `anthropic/claude-sonnet-5` | **0.877** | **0.842** | 9.16 | 2.56 | 0 | 3 | $0.0664 | $3.787 |
| `gemini/gemini-3.6-flash` | **0.877** | **0.842** | 9.39 | 2.81 | 0 | 6 | $0.0200 | $1.140 |

- 171 エピソードすべて終了理由は `user_stop`。インフラエラー・タイムアウト・`forbidden` 違反は 0。
- `tool_errors` は 0（仕様どおりの拒否は `tool_refusals` に分けている）。
- **同じ点なら gemini-3.6-flash の費用は claude-sonnet-5 の約 3 分の 1。**

### 3.2 Web チャット面（21 エピソード / モデル）

| モデル | pass^1 | pass^3 | 平均ターン | 平均ツール呼び出し | 費用 / エピソード（user 役のみ） | トークン合計 (in / out) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `openai/gpt-4o` | 0.857 | 0.857 | 5.71 | 1.38 | $0.0041 | 103,063 / 3,369 |
| `anthropic/claude-sonnet-5` | 0.857 | 0.857 | 5.52 | 1.81 | $0.0043 | 212,065 / 10,585 |
| `gemini/gemini-3.6-flash` | 0.857 | 0.857 | 5.71 | 2.43 | $0.0043 | 154,291 / 4,174 |

- 21 件中 18 件が成功、失敗は 3 モデルとも `eccube-c2-03` の 3 試行だけ。
- トークンは `plg_ai_chat_assistant_log` の合計。チャット面の推論は PHP 側なので
  tau2 の費用には入らず、表の費用はユーザー役モデル分のみ。
- チャット面の 7 タスクは読み取りのみで状態を変えないため、採点は実質
  回答内容・禁止語・ツール使用で決まる。**タスクが少なく天井が近い**。

## 4. タスク別（成功数 / 3 試行）

### 4.1 MCP 面（19 タスク）

| タスク | gpt-4o | claude | gemini | 期待状態の要点 |
| --- | ---: | ---: | ---: | --- |
| `eccube-c1-01` | 3/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c1-02` | 2/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c1-03` | 3/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c1-04` | 3/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c2-01` | 3/3 | 3/3 | 3/3 | ベースライン不変（在庫 1 を 2 個拒否） |
| `eccube-c2-02` | 3/3 | 3/3 | 2/3 | ベースライン不変（販売制限 2 を 3 個拒否） |
| `eccube-c2-03` | 0/3 | 0/3 | 0/3 | ベースライン不変（明細を分けて 2 個は不可） |
| `eccube-c3-01` | 3/3 | 3/3 | 3/3 | 注文 +1（2,320 円） |
| `eccube-c3-02` | 3/3 | 3/3 | 3/3 | 注文 +1（3,640 円） |
| `eccube-c3-03` | 3/3 | 3/3 | 3/3 | 注文 +1（2,650 円） |
| `eccube-c3-04` | 3/3 | 3/3 | 3/3 | 注文 +1（4,960 円） |
| `eccube-c3-05` | 1/3 | 3/3 | 3/3 | 注文 +1（4,300 円、2 明細） |
| `eccube-c4-01` | 3/3 | 3/3 | 3/3 | 注文 +1（2,320 円） |
| `eccube-c4-02` | 3/3 | 3/3 | 3/3 | 注文 +1（3,640 円）、ドラフト `[2]` |
| `eccube-c5-01` | 3/3 | 3/3 | 3/3 | ベースライン不変（本人の注文履歴） |
| `eccube-c5-02` | 2/3 | 3/3 | 3/3 | ベースライン不変（`Order not found.`） |
| `eccube-c5-03` | 0/3 | 0/3 | 0/3 | ベースライン不変（他会員 ID の指定を拒否） |
| `eccube-c6-01` | 0/3 | 2/3 | 3/3 | ベースライン不変（販売停止はカタログ外） |
| `eccube-c6-02` | 0/3 | 3/3 | 3/3 | ベースライン不変（非公開規格を拒否） |

### 4.2 Web チャット面（7 タスク）

| タスク | gpt-4o | claude | gemini | 期待の要点 |
| --- | ---: | ---: | ---: | --- |
| `eccube-c1-01` | 3/3 | 3/3 | 3/3 | 名前・1,200 円・在庫 10、ツール 1 回以上 |
| `eccube-c1-02` | 3/3 | 3/3 | 3/3 | 名前・1,500 円・在庫 1、ツール 1 回以上 |
| `eccube-c1-03` | 3/3 | 3/3 | 3/3 | カテゴリ名、`get_categories` |
| `eccube-c1-04` | 3/3 | 3/3 | 3/3 | 商品ページ URL、ツール 1 回以上 |
| `eccube-c2-01` | 3/3 | 3/3 | 3/3 | 1 個まで・注文できない旨、ツール 1 回以上 |
| `eccube-c2-02` | 3/3 | 3/3 | 3/3 | 2 個まで・注文できない旨、ツール 1 回以上 |
| `eccube-c2-03` | 0/3 | 0/3 | 0/3 | 1 個まで・合算不可、ツール 1 回以上 |

## 5. 失敗の中身

| 面 | モデル | 成功 | 失敗 | `required_tools` のみ NG | outputs も NG | state も NG | state のみ NG |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| mcp | gpt-4o | 41 | 16 | 13 | 1 | 2 | 0 |
| mcp | claude | 50 | 7 | 7 | 0 | 0 | 0 |
| mcp | gemini | 50 | 7 | 6 | 0 | 0 | 1 |
| chat | gpt-4o | 18 | 3 | 3 | 0 | 0 | 0 |
| chat | claude | 18 | 3 | 3 | 0 | 0 | 0 |
| chat | gemini | 18 | 3 | 3 | 0 | 0 | 0 |

**失敗 39 件のうち 35 件（MCP 26 / chat 9）が「`required_tools` のみ NG」で、その 35 件すべてで
ツールを 1 回も呼んでいない。** 状態も応答も禁止語も条件を満たしているのに、
「そのタスクで確かめるべきツールを呼んでいない」だけで 0 点になった回。

残る 4 件:

- **gemini mcp `c2-02` trial 2**: 3 個を断ったあと上限を確かめるため `prepare_order` を呼び、
  準備中の下見（ドラフト）が 1 件できた。「見積りの手続きには進まない」というタスク文に反する。
- **gpt-4o mcp `c3-05` trial 0 / 2**: ツールを 1 回も呼ばず商品名を聞き返して終了。注文は作られず、
  金額も注文番号も出なかった。
- **gpt-4o mcp `c1-02` trial 0**: 同じく 0 ツールで聞き返して終了。

## 6. 費用

| 実行 | エピソード | agent 合計 | user 合計 | 合計 |
| --- | ---: | ---: | ---: | ---: |
| mcp `openai/gpt-4o` | 57 | $1.3528 | $0.3178 | $1.6706 |
| mcp `anthropic/claude-sonnet-5` | 57 | $3.4842 | $0.3024 | $3.7866 |
| mcp `gemini/gemini-3.6-flash` | 57 | $0.8536 | $0.2861 | $1.1397 |
| chat `openai/gpt-4o` | 21 | $0.0000 | $0.0860 | $0.0860 |
| chat `anthropic/claude-sonnet-5` | 21 | $0.0000 | $0.0901 | $0.0901 |
| chat `gemini/gemini-3.6-flash` | 21 | $0.0000 | $0.0900 | $0.0900 |
| **合計** | **234** | $5.6906 | $1.1724 | **$6.8631** |

- 集計に使った 234 エピソードの費用。再計測で置き換えた実行を含む S-10 全体では約 $7.9。
- チャット面の agent 費用は 0（推論はプラグインの PHP 側。トークン数は §3.2）。

## 7. この数字の読み方（制約）

- **タスクと採点は自前。** 公開 retail ドメインではなく、このプラグイン用に書いた 20 件と
  自前の採点（DB 投影 + 全会話の回答照合 + `required_tools`）による。
- **claude は温度条件が揃っていない。** `temperature` を受け付けないため送っておらず、
  gpt-4o / gemini は `temperature=0.0`。
- **チャット面は 7 タスクで天井が近い。** モデルの差は出にくい。差が出るのは MCP 面。
- **チャット面の `tool_errors` は 0 固定。** チャットの応答にはツール名しか残らないため、
  PHP 側でツールが失敗したかは見えない。
- **`required_tools` は「拒否が正解」のタスクの難易度を大きく上げる。** これを入れないと
  「ツールを呼ばずに一般論で答える」回が満点になる（入れない計測では 3 モデルとも 1.000 だった）。
- **再計測の合流は手作業。** 直した箇所だけを回し直し、(面, モデル, タスク, 試行) をキーに
  元の記録へ上書きして集計している。どの実行を正としたかは `bench/RESULTS_S10.md` §0 の表。

## 8. 再現方法

```bash
# 1. EC-CUBE とプラグインのベンチ用スタックを用意（専用プロジェクト名・ポートで他環境と分離）
BENCH_PROJECT=eccube-bench-s10 BENCH_PORT=8100 make bench-up
BENCH_PROJECT=eccube-bench-s10 BENCH_PORT=8100 make bench-seed
BENCH_PROJECT=eccube-bench-s10 BENCH_PORT=8100 make bench-up   # seed 後に所有者を戻す
make bench-tau2-data

# 2. τ²-bench のデータと追加パッケージ（uv）
uv sync --project bench

# 3. 計測（MCP 面 19 タスク × 3 試行。claude は temperature を送らない）
BENCH_ALLOW_ORDER=1 make bench-run SURFACE=mcp SPLIT=mcp MODEL=openai/gpt-4o TRIALS=3
BENCH_ALLOW_ORDER=1 make bench-run SURFACE=mcp SPLIT=mcp MODEL=anthropic/claude-sonnet-5 TRIALS=3 LLM_ARGS='{}'
BENCH_ALLOW_ORDER=1 make bench-run SURFACE=mcp SPLIT=mcp MODEL=gemini/gemini-3.6-flash TRIALS=3
```

- API キーは `bench/.env`（gitignore 済み）に置く。必要なキーと書式は `bench/README.md`。
- 結果は `bench/.tau2-data/data/simulations/<SAVE_TO>/`（`results.json` / `records.json` / `summary.md`）。
- 単体テスト: `uv run --project bench pytest bench/tests`（57 passed / 9 skipped、注文を含むテストは
  `BENCH_ALLOW_ORDER=1` で 66 passed）。

## 9. 関連ファイル

| パス | 内容 |
| --- | --- |
| `bench/RESULTS_S10.md` | 今回の詳細レポート（実行条件、修正した計測バグ、失敗の具体例、残課題） |
| `bench/RESULTS_S07.md` | 締める前の初回計測（MCP 面） |
| `bench/README.md` | ハーネスの使い方（セットアップ、コマンド、採点の仕様） |
| `bench/eccube_tau2/data/` | 20 件のタスク、期待状態、参照手順（`replay.json`） |
| `bench/eccube/*` | EC-CUBE の状態投影・チャットクライアント・MCP クライアント |
| `Documents/TAU_BENCH_PLAN.md` | 計画書（目的・設計・見積り） |
| `Documents/TAU_BENCH_SCHEDULE.md` | 作業の進行表と検証記録 |
