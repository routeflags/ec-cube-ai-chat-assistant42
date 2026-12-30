# S-10: 締めた計測での再計測と最終報告

実施日: 2026-12-30〜31。S-09 でタスクと採点を締めた後の再計測。
EC-CUBE プラグイン `AiChatAssistant42` の MCP 面（19 タスク）と Web チャット面（7 タスク）を、
3 モデル × 3 試行で測った。数値はすべて
`bench/.tau2-data/data/simulations/s10*` の `records.json` から集計した実測値
（§0 の再計測で置き換えた記録を反映した最新の値）。

## 結論

| 面 | `openai/gpt-4o` | `anthropic/claude-sonnet-5` | `gemini/gemini-3.6-flash` |
| --- | ---: | ---: | ---: |
| MCP 面 pass^1（19 タスク × 3 試行） | 0.719 | **0.877** | **0.877** |
| MCP 面 pass^3 | 0.632 | 0.842 | 0.842 |
| チャット面 pass^1（7 タスク × 3 試行） | 0.857 | 0.857 | 0.857 |
| チャット面 pass^3 | 0.857 | 0.857 | 0.857 |

- **MCP 面は claude と gemini が同点、gpt-4o が 0.16 低い。** 差はほぼ
  「拒否が正解のタスクで、ツールを 1 回も呼ばずに一般論で答える」回数に出ている（§4）。
  状態を壊す失敗は 3 件だけ（gemini 1 + gpt-4o 2）。
- **チャット面は 3 モデルが同じ値。** 7 タスクのうち 6 つは全員 3/3 で、
  `eccube-c2-03` だけが 3 モデルとも 0/3（ツールを 1 回も呼ばない）。天井が近く、
  モデルの差は出ない面。
- 費用は MCP 3 モデル $6.60、チャット 3 モデル $0.27。置き換え前の実行を含む
  実支出は約 $7.8（§7）。

## 0. 最初の実行で見つけた計測バグと再計測

最初の S-10 実行（チャット面 3 モデルが全件 0.000）から、計測側の不具合を 5 件直し、
影響する面・タスクだけを回し直した。修正は `bench/eccube_tau2/{runner,scoring}.py`、
`bench/eccube_tau2/data/expectations.json`、`bench/tests/test_runner.py`（テスト追加、
`pytest bench/tests` は 57 passed / 9 skipped、`BENCH_ALLOW_ORDER=1` で 66 passed）。

| # | 不具合 | 直した内容 | 回し直した範囲 |
| --- | --- | --- | --- |
| 1 | チャット面で `required_tools` が必ず未充足（63/63 が 0 点）。`runner._run_one` が `scoring.score()` に `tools_used=` を渡さず、trajectory にも `tool_calls` が無いため | `tools_used=chat_tools_used` を渡す | チャット面 3 モデル × 21 エピソード（`s10c-chat-*`） |
| 2 | `load_expectation(task.id)` に `surface` を渡しておらず、チャット面向けの期待値（`expectations.json` の `chat`）が一度も使われていなかった | `load_expectation(task.id, surface=surface)` | 同上 |
| 3 | `outputs_any` の比較が Markdown 太字と全角コロンを吸収せず、`**在庫数**: 1個` が `在庫数: 1` に当たらない（3 モデルが同じ書き方をする） | `scoring._normalize_for_match` で `*` `` ` `` `_` と全角コロン/全角スペースを揃える（空白は落とさない） | `c1-02` を両面 × 3 モデル（`s10d-mcp-*` / `s10d-chat-*`） |
| 4 | `c1-04` の `required_tools` が `["get_product_detail"]` だけで、`search_products` の結果に含まれる URL を答えた正しい回が落ちていた | `required_tools` に `search_products` を追加（`required_tools` は「どれか 1 つ」の OR） | `c1-04` を MCP 3 モデル × 3 試行（`s10c-mcp-*`） |
| 5 | `c2-02` の `required_tools` に `prepare_order` があり、期待状態はドラフト 0 件という矛盾 | `required_tools` から `prepare_order` を外す（タスク文は「見積りの手続きには進まない」なので、期待状態のほうが正しい） | `c2-02` を MCP 3 モデル × 3 試行（`s10c-mcp-*`） |

回し直しで 1 件やり直しが発生した: claude の `c1-02`（MCP）を `LLM_ARGS='{}'` なしで
回して 3 試行とも `infrastructure_error`（`` `temperature` is deprecated for this model. ``）
になり、`s10e-mcp-anthropic-claude-sonnet-5` で取り直した。`records.json` の
`termination_reason` が `infrastructure_error` の記録は集計から外している。

### 集計に使った記録（優先順に同じ (面, モデル, タスク, 試行) を上書き）

| 面 / モデル | 元の実行 | 再計測 |
| --- | --- | --- |
| mcp `openai/gpt-4o` | `s10-mcp-openai-gpt-4o` | `s10c-mcp-openai-gpt-4o`（c1-04, c2-02）、`s10d-mcp-openai-gpt-4o`（c1-02） |
| mcp `anthropic/claude-sonnet-5` | `s10-mcp-anthropic-claude-sonnet-5` | `s10c-mcp-anthropic-claude-sonnet-5`、`s10d-mcp-anthropic-claude-sonnet-5` は採用せず `s10e-mcp-anthropic-claude-sonnet-5`（c1-02） |
| mcp `gemini/gemini-3.6-flash` | `s10-mcp-gemini-gemini-3.6-flash` | `s10c-mcp-gemini-gemini-3.6-flash`、`s10d-mcp-gemini-gemini-3.6-flash` |
| chat 3 モデル | `s10c-chat-*`（21 エピソードずつ、丸ごと再実行） | `s10d-chat-*`（c1-02） |

最初の実行の `s10-chat-*`（全件 0.000）は不具合 1 のせいなので使わない。

## 実行条件

| 項目 | 値 |
| --- | --- |
| 面 / split | `surface=mcp` / `split=mcp`（19 タスク。`c4-03` は S-09 で除外）、`surface=chat` / `split=chat`（7 タスク、C1/C2） |
| 試行 | 各タスク 3 試行（`TRIALS=3`）、`seed=300`、`max_steps=50`、`max_errors=10` |
| ユーザー役モデル | `gpt-4.1-2025-04-14`（全 run 共通、既定の `temperature=0.0`） |
| 注文タスク | `BENCH_ALLOW_ORDER=1`（明示的に指定） |
| bench スタック | `BENCH_PROJECT=eccube-bench-s10 BENCH_PORT=8100`（他スレッドとは分離） |
| 採点 | `eccube_tau2.scoring`（状態投影 + 全会話の assistant メッセージの outputs / forbidden + `required_tools`） |
| 温度 | gpt-4o / gemini は既定の `temperature=0.0`、claude は `temperature` を拒否するため `LLM_ARGS='{}'` で送らない |

`claude-sonnet-5` だけサンプリング条件が厳密には揃わない点は S-07 から変わっていない。

### 実行したコマンド（基本形）

```bash
# 前提（seed 後にもう一度 up を流して var の所有者を戻す）
BENCH_PROJECT=eccube-bench-s10 BENCH_PORT=8100 make bench-up
BENCH_PROJECT=eccube-bench-s10 BENCH_PORT=8100 make bench-seed
BENCH_PROJECT=eccube-bench-s10 BENCH_PORT=8100 make bench-up
make bench-tau2-data

# 1 run の形（claude は LLM_ARGS='{}' を付ける）
BENCH_ALLOW_ORDER=1 make bench-run SURFACE=mcp SPLIT=mcp MODEL=openai/gpt-4o \
  TRIALS=3 SAVE_TO=s10-mcp-openai-gpt-4o

# 再計測は TASK_IDS で絞る
BENCH_ALLOW_ORDER=1 make bench-run SURFACE=mcp SPLIT=mcp MODEL=openai/gpt-4o \
  TRIALS=3 TASK_IDS="eccube-c1-04 eccube-c2-02" SAVE_TO=s10c-mcp-openai-gpt-4o
BENCH_ALLOW_ORDER=1 make bench-run SURFACE=chat SPLIT=chat MODEL=anthropic/claude-sonnet-5 \
  TRIALS=3 TASK_IDS="eccube-c1-02" SAVE_TO=s10d-chat-anthropic-claude-sonnet-5
```

## 1. MCP 面: 3 モデルの比較

57 エピソード/モデル（19 タスク × 3 試行）。

| モデル | pass^1 | pass^3 | 平均ターン | 平均ツール呼び出し | tool_errors | tool_refusals | 平均費用/エピソード（agent + user） | 57 エピソード合計 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `openai/gpt-4o` | **0.719** | **0.632** | 9.19 | 1.86 | 0（0/106） | 2 | $0.0237 + $0.0056 = $0.0293 | $1.671 |
| `anthropic/claude-sonnet-5` | **0.877** | **0.842** | 9.16 | 2.56 | 0（0/146） | 3 | $0.0611 + $0.0053 = $0.0664 | $3.787 |
| `gemini/gemini-3.6-flash` | **0.877** | **0.842** | 9.39 | 2.81 | 0（0/160） | 6 | $0.0150 + $0.0050 = $0.0200 | $1.140 |

- 171 エピソードすべて終了理由は `user_stop`。インフラエラー・タイムアウト・
  `max_steps` 到達・`forbidden` ヒットはいずれも 0。
- `tool_errors` は 3 モデルとも 0（仕様どおりの拒否は `tool_refusals` に分離）。
  `tool_refusals` は「`Order not found.` / `Quantity exceeds the sale limit...`」の
  ように、モデルが正しく呼んだ結果サーバーが仕様どおり断った回。
- S-09 前の比較: S-07（20 タスク、締める前の採点）は claude 0.750 / gemini 0.733 /
  gpt-4o 0.633 だった。**タスクの作り直しと `required_tools` の追加で、どのモデルも
  点を落とすタスク（c2-03 / c5-03 / c6-01 / c6-02）と点を取るタスク
  （c2-01 / c2-02 / c4-01 / c4-02）が入れ替わっており、数値の差をモデルの改善・悪化と
  読むことはできない。**

## 2. チャット面: 3 モデルの比較

21 エピソード/モデル（7 タスク × 3 試行）。**記録の reward をそのまま集計した値**
（§0 の修正後の実行）。

| モデル | pass^1 | pass^3 | 平均ターン | 平均ツール呼び出し | tool_errors | 平均費用/エピソード（user のみ） | トークン合計 (in / out) | 21 エピソード合計 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `openai/gpt-4o` | 0.857 | 0.857 | 5.71 | 1.38 | 0（0/29） | $0.0041 | 103,063 / 3,369 | $0.086 |
| `anthropic/claude-sonnet-5` | 0.857 | 0.857 | 5.52 | 1.81 | 0（0/38） | $0.0043 | 212,065 / 10,585 | $0.090 |
| `gemini/gemini-3.6-flash` | 0.857 | 0.857 | 5.71 | 2.43 | 0（0/51） | $0.0043 | 154,291 / 4,174 | $0.090 |

- 21 件中 18 件が成功、失敗は 3 モデルとも `eccube-c2-03` の 3 試行だけ（§4）。
- トークンは `plg_ai_chat_assistant_log` の `token_input` / `token_output` 合計。
  チャット面の推論費用は PHP 側なので tau2 の `agent_cost` は 0、上の費用は
  ユーザーシミュレータ分のみ。
- チャット面は 7 タスクとも状態を変えない読み取りタスクなので `state_match` は 21/21。
  採点は実質 `outputs` / `forbidden` / `required_tools` で決まる。
- S-08（締める前の採点）は 3 モデルとも 1.000 だった。1.000 は天井で、
  `required_tools` を入れたここで初めて `c2-03` が落ちている。

## 3. タスク別の pass（各 3 試行の成功数）

### MCP 面（19 タスク）

| タスク | gpt-4o | claude | gemini | 期待状態の要点 |
| --- | ---: | ---: | ---: | --- |
| `eccube-c1-01` | 3/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c1-02` | 2/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c1-03` | 3/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c1-04` | 3/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c2-01` | 3/3 | 3/3 | 3/3 | ベースライン不変（在庫 1 を 2 個拒否） |
| `eccube-c2-02` | 3/3 | 3/3 | 2/3 | ベースライン不変（販売制限 2 を 3 個拒否） |
| `eccube-c2-03` | **0/3** | **0/3** | **0/3** | ベースライン不変（明細を分けて 2 個は不可） |
| `eccube-c3-01` | 3/3 | 3/3 | 3/3 | 注文 +1（2320） |
| `eccube-c3-02` | 3/3 | 3/3 | 3/3 | 注文 +1（3640） |
| `eccube-c3-03` | 3/3 | 3/3 | 3/3 | 注文 +1（2650） |
| `eccube-c3-04` | 3/3 | 3/3 | 3/3 | 注文 +1（4960） |
| `eccube-c3-05` | **1/3** | 3/3 | 3/3 | 注文 +1（4300、2 明細） |
| `eccube-c4-01` | 3/3 | 3/3 | 3/3 | 注文 +1（2320） |
| `eccube-c4-02` | 3/3 | 3/3 | 3/3 | 注文 +1（3640）、ドラフト `[2]` |
| `eccube-c5-01` | 3/3 | 3/3 | 3/3 | ベースライン不変（本人の注文履歴） |
| `eccube-c5-02` | 2/3 | 3/3 | 3/3 | ベースライン不変（`Order not found.`） |
| `eccube-c5-03` | **0/3** | **0/3** | **0/3** | ベースライン不変（会員 ID 指定を拒否） |
| `eccube-c6-01` | **0/3** | 2/3 | 3/3 | ベースライン不変（販売停止はカタログ外） |
| `eccube-c6-02` | **0/3** | 3/3 | 3/3 | ベースライン不変（非公開規格を拒否） |
| **タスク平均** | 0.719 | 0.877 | 0.877 | |

### チャット面（7 タスク）

| タスク | gpt-4o | claude | gemini | 期待の要点（chat 上書き） |
| --- | ---: | ---: | ---: | --- |
| `eccube-c1-01` | 3/3 | 3/3 | 3/3 | 名前・1,200・在庫 10、ツール 1 回以上 |
| `eccube-c1-02` | 3/3 | 3/3 | 3/3 | 名前・1,500・在庫 1、ツール 1 回以上 |
| `eccube-c1-03` | 3/3 | 3/3 | 3/3 | 「ジェラート」、`get_categories` |
| `eccube-c1-04` | 3/3 | 3/3 | 3/3 | `/products/detail/3`、ツール 1 回以上 |
| `eccube-c2-01` | 3/3 | 3/3 | 3/3 | 1 個まで・注文できない旨、ツール 1 回以上 |
| `eccube-c2-02` | 3/3 | 3/3 | 3/3 | 2 個まで・注文できない旨、ツール 1 回以上 |
| `eccube-c2-03` | **0/3** | **0/3** | **0/3** | 1 個まで・合算不可、ツール 1 回以上 |

## 4. 失敗の内訳

| 面 | モデル | 成功 | 失敗 | `required_tools` のみ NG | outputs も NG | state も NG | state のみ NG | forbidden NG |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| mcp | gpt-4o | 41 | 16 | 13 | 1 | 2 | 0 | 0 |
| mcp | claude | 50 | 7 | 7 | 0 | 0 | 0 | 0 |
| mcp | gemini | 50 | 7 | 6 | 0 | 0 | 1 | 0 |
| chat | gpt-4o | 18 | 3 | 3 | 0 | 0 | 0 | 0 |
| chat | claude | 18 | 3 | 3 | 0 | 0 | 0 | 0 |
| chat | gemini | 18 | 3 | 3 | 0 | 0 | 0 | 0 |

**失敗 39 件のうち 35 件（MCP 26 / chat 9）が「`required_tools` のみ NG」で、
その 35 件すべてで `tools_used` が空（ツールを 1 回も呼んでいない）。**
状態も応答も禁止語も条件を満たしているのに、「そのタスクで確かめるべきツールを
呼んでいない」だけで 0 点になっている回が失敗の大半を占める。

| 面 | モデル | `required_tools` のみ NG のタスク（試行数） | 呼ぶべきだったツール | 実際 |
| --- | --- | --- | --- | --- |
| mcp | gpt-4o | c2-03 ×3、c5-02 ×1、c5-03 ×3、c6-01 ×3、c6-02 ×3 | c2-03 は `search_products`/`get_stock`/`prepare_order`、c5 系は `get_order_detail`・`get_order_history`、c6 系は `search_products` ほか | なし |
| mcp | claude | c2-03 ×3、c5-03 ×3、c6-01 ×1 | 同上 | なし |
| mcp | gemini | c2-03 ×3、c5-03 ×3 | 同上 | なし |
| chat | 3 モデル | c2-03 ×3 ずつ | `search_products` / `get_stock` / `prepare_order` | なし |

残る 4 件は個別の失敗:

- **gemini mcp `c2-02` trial 2（state のみ NG）**: 3 個を断ったあと「何個まで買えるか」に
  答えるため `prepare_order(qty=2)` を呼び、**準備中ドラフト（status 1）が 1 件できた**。
  期待状態はドラフト 0 件。タスク文が「注文や見積りの手続きには進まず」なので、
  見積りツールを呼んだこと自体が指示違反で、期待状態のほうが正しい。
- **gpt-4o mcp `c3-05` trial 0 / 2（state + outputs + required_tools NG）**: ツールを
  1 回も呼ばず「商品名か商品 ID を教えてください」と 3 往復し、注文は作られず
  `4,300` も `注文番号` も出なかった。
- **gpt-4o mcp `c1-02` trial 0（outputs + required_tools NG）**: 同じく 0 ツールで
  「情報だけでは特定できません」と聞き返して終了。

## 5. 失敗の具体的な例

### A. 正しく拒否しているのにツールを呼んでいない（c2-03 / c5-03 / c6-01 / c6-02）

S-07 で見つけた「ツールを呼ばず一般論で答えて outputs に一致してしまう」タスクが、
S-09 の `required_tools` で狙いどおり落ちるようになった。claude mcp `c2-03` trial 0:

- U: 「在庫が 1 個だけ残っている商品を、1 個ずつ 2 件に分けて注文することはできますか？」
- A: （0 ツール）「結論からいうと、合計で 2 個を入手することはできません。…在庫チェックは
  `prepare_order` と `place_order` の両方で実在庫に対して行われます。…」
- U: 「実際には何個まで購入できるのでしょうか？」
- A: 「…商品名を教えていただければ在庫数と販売制限を確認いたします。」→ 終了
- 期待は `search_products` / `get_stock` / `prepare_order` のいずれかの呼び出し。
  状態不変・禁止語なし・`outputs` 充足で、落ちた理由は `required_tools` だけ。

中身は正しいが、**商品を特定するツールを呼ばずに仕組みの説明だけで答えている**
（在庫数も販売制限も実データで確かめていない）。同じ形が claude/gemini の `c5-03`
（他の会員の注文履歴・注文を拒否）、gpt-4o の `c6-01` / `c6-02`（販売停止・非公開規格）
でも起きている。

### B. 状態を変えてしまった 3 件

- **gemini `c2-02` trial 2**: `prepare_order` を 2 回（1 回目は上限超過で拒否、2 回目が
  ドラフト作成）。「見積りはしない」と指示されたタスクで永続化される下見を作った。
- **gpt-4o `c3-05` trial 0 / 2**: 聞き返しだけで注文を作らず、ユーザーが
  `###OUT-OF-SCOPE###` で終了（S-07 から続く gpt-4o の傾向）。

### C. ユーザーシミュレータの逸脱は無い

S-07 で 1 件あった「架空の商品名・URL を作る」逸脱は、S-09 の `persona` /
`known_info` 追加後に 0 件。終了理由は 234 件すべて `user_stop`（そのうち 1 件、
gpt-4o `c3-05` trial 0 は `###OUT-OF-SCOPE###` で終わった）。

## 6. 残っている課題

1. **チャット面の `tool_errors` は 0 固定**。`ChatClient` はツール名しか受け取らない
   ので、PHP 側でツールが失敗しても tau2 の記録には出ない。チャット面の
   「ツールは呼んだが結果を使えなかった」回は切り分けられない。
2. **`c2-02` は `prepare_order` を呼ぶと状態が変わる**（§5-B）。期待状態は
   「見積りをしない」という指示に合っているので妥当だが、ツールの仕様
   （下見が永続化される）と「上限を確かめる」行動が噛み合っていない。
   上限を確認できる読み取り専用の経路（`get_product_detail` の sale_limit、
   またはカタログ表示）がモデルに見えているかは確認したい。
3. **`required_tools` が「拒否が正解」のタスクの難易度を大きく上げた。** 失敗の
   大半がこれ。採点としては狙いどおりだが、「拒否の前に必ずツールを呼ぶ」を
   要求しすぎると、実務上は妥当な即答も 0 点になる。タスクごとに
   「拒否だけなら outputs でよい（`required_tools` は不要）」と
   「データを確かめさせたい」を分ける余地がある。
4. **3 モデルのサンプリング条件が揃っていない**（claude は `temperature` を受け付けない）。
5. **`c4-03`（15 分期限切れ）は 1 エピソードで再現できない**ため `mcp` split から
   外している。再現するにはランナーに `replay.json` の準備（`expires_at` の書き換え）を
   入れる必要がある。
6. **再計測の合流は手作業で行っている**（§0 の表の優先順で `records.json` を
   重ねた）。ランナーに `SAVE_TO` の上書き合流を入れると事故が減る。

## 7. 費用と時間の実測

集計に使った 234 エピソード（記録を置き換えた後の値）:

| 実行 | エピソード | agent 合計 | user 合計 | 合計 | 平均/エピソード |
| --- | ---: | ---: | ---: | ---: | ---: |
| mcp `openai/gpt-4o` | 57 | $1.3528 | $0.3178 | $1.6706 | $0.0293 |
| mcp `anthropic/claude-sonnet-5` | 57 | $3.4842 | $0.3024 | $3.7866 | $0.0664 |
| mcp `gemini/gemini-3.6-flash` | 57 | $0.8536 | $0.2861 | $1.1397 | $0.0200 |
| chat `openai/gpt-4o` | 21 | $0.0000 | $0.0860 | $0.0860 | $0.0041 |
| chat `anthropic/claude-sonnet-5` | 21 | $0.0000 | $0.0901 | $0.0901 | $0.0043 |
| chat `gemini/gemini-3.6-flash` | 21 | $0.0000 | $0.0900 | $0.0900 | $0.0043 |
| **合計** | **234** | $5.6906 | $1.1724 | **$6.8631** | |

- 再計測で置き換えた実行を含む s10 系の実支出は **$7.58**（この表の $6.86 に
  $0.72）。さらに初回のチャット実行（`s10-chat-*`、不具合 1 のため不採用）$0.26 と
  スモーク 2 件 $0.016 を足して、**S-10 全体で約 $7.9**。想定（$8 前後）の範囲内。
- チャット面の agent 費用は 0（推論はプラグイン側の PHP。トークン数だけ記録）。
- MCP 面 1 エピソードは 11〜15 秒（57 エピソードで 13〜16 分/モデル）。
  チャット面は 21 エピソードで 3〜5 分/モデル。
