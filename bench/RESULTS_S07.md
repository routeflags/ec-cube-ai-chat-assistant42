# S-07: MCP 面の初回計測結果

実施日: 2026-12-30。EC-CUBE プラグイン `AiChatAssistant42` の MCP 面で、自前ドメイン
`eccube` の 20 タスク × 3 試行を 3 モデルで計測した初回結果。数値はすべて
`bench/.tau2-data/data/simulations/` 配下の結果 JSON から集計した実測値。

## 実行条件

| 項目 | 値 |
| --- | --- |
| 面 / split | `surface=mcp` / `split=mcp`（20 タスク、C1〜C6） |
| 試行 | 各タスク 3 試行（`TRIALS=3`）、`seed=300`、`max_steps=50`、`max_errors=10` |
| ユーザー役モデル | `gpt-4.1-2025-04-14`（3 run 共通、`temperature=0.0`） |
| 注文タスク | `BENCH_ALLOW_ORDER=1`（C3/C4 を含む 20 件すべて実行） |
| bench スタック | `BENCH_PROJECT=eccube-bench-s07 BENCH_PORT=8097`（他スタックとは分離） |
| 採点 | `eccube_tau2.scoring`（状態投影の一致 + 全会話の assistant メッセージの outputs/forbidden） |
| 日時 | 2026-12-30 20:31〜21:19（3 run は直列。スタックを共有するため） |

| モデル（litellm 名） | 温度 | 結果ディレクトリ |
| --- | --- | --- |
| `openai/gpt-4o` | 0.0 | `bench/.tau2-data/data/simulations/s07-mcp-openai-gpt-4o/` |
| `anthropic/claude-sonnet-5` | **指定なし**（後述） | `bench/.tau2-data/data/simulations/s07-mcp-anthropic-claude-sonnet-5/` |
| `gemini/gemini-3.6-flash` | 0.0 | `bench/.tau2-data/data/simulations/s07-mcp-gemini-gemini-3.6-flash/` |

各ディレクトリに `results.json`（tau2 形式、全会話メッセージと採点内訳）・
`records.json`（1 タスク×試行 = 1 件）・`summary.md` がある。実行ログは
`bench/.tau2-data/run-s07-{openai-gpt-4o,gemini,claude}.log`。

### 実行したコマンド

```bash
./bench/scripts/env.sh
BENCH_PROJECT=eccube-bench-s07 BENCH_PORT=8097 make bench-up
BENCH_PROJECT=eccube-bench-s07 BENCH_PORT=8097 make bench-seed
make bench-tau2-data

# 1 タスク×1 試行のスモーク（3 モデル）
BENCH_PROJECT=eccube-bench-s07 BENCH_PORT=8097 BENCH_ALLOW_ORDER=1 \
  make bench-run SURFACE=mcp SPLIT=mcp MODEL=openai/gpt-4o TRIALS=1 \
  TASK_IDS="eccube-c1-01" SAVE_TO=s07-smoke-mcp-gpt-4o
# 同様に anthropic/claude-sonnet-5, gemini/gemini-3.6-flash

# 本計測（gpt-4o / gemini）
BENCH_PROJECT=eccube-bench-s07 BENCH_PORT=8097 BENCH_ALLOW_ORDER=1 \
  make bench-run SURFACE=mcp SPLIT=mcp MODEL=openai/gpt-4o \
  USER_MODEL=gpt-4.1-2025-04-14 TRIALS=3 SAVE_TO=s07-mcp-openai-gpt-4o
BENCH_PROJECT=eccube-bench-s07 BENCH_PORT=8097 BENCH_ALLOW_ORDER=1 \
  make bench-run SURFACE=mcp SPLIT=mcp MODEL=gemini/gemini-3.6-flash \
  USER_MODEL=gpt-4.1-2025-04-14 TRIALS=3 SAVE_TO=s07-mcp-gemini-gemini-3.6-flash

# 本計測（claude-sonnet-5）。CLI からは温度を外せないため run() を直接呼ぶ（下記「気づいたこと 1」）
TAU2_DATA_DIR="$(./bench/scripts/tau2-data.sh --quiet)" PYTHONPATH=bench \
BENCH_PROJECT=eccube-bench-s07 BENCH_PORT=8097 BENCH_ALLOW_ORDER=1 \
  uv run --project bench python - <<'PY'
from eccube_tau2 import runner
runner.run(model="anthropic/claude-sonnet-5", surface="mcp", split="mcp", trials=3,
           user_model="gpt-4.1-2025-04-14", llm_args={},
           save_to="s07-mcp-anthropic-claude-sonnet-5")
PY
```

## 3 モデルの比較

| モデル | pass^1 | pass^3 | 平均 reward | 平均ターン | 平均ツール呼び出し | ツールエラー率 | 平均費用/エピソード（agent + user） | 平均所要 | 60 エピソード合計 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `openai/gpt-4o` | **0.633** | **0.600** | 0.633 | 9.95 | 1.98 | 1.7%（2/119） | $0.0272 + $0.0059 = **$0.0332** | 11.12s | $1.99 / 13 分 10 秒 |
| `anthropic/claude-sonnet-5` | **0.750** | **0.750** | 0.750 | 9.58 | 2.55 | 2.0%（3/153） | $0.0622 + $0.0054 = **$0.0676** | 12.97s | $4.06 / 15 分 11 秒 |
| `gemini/gemini-3.6-flash` | **0.733** | **0.700** | 0.733 | 10.08 | 3.10 | 3.8%（7/186） | $0.0175 + $0.0051 = **$0.0226** | 15.21s | $1.36 / 17 分 21 秒 |

- 3 run 合計 **$7.41**（想定 $4 の約 1.85 倍）。claude-sonnet-5 が 1 エピソード
  $0.0676 と他 2 モデルの 2〜3 倍（1 呼び出しあたりの入力トークン単価が高い）。
- 所要は「シミュレーション時間の合計」で、壁時計はリセット等のオーバーヘッド込みで
  上表のとおり（合計約 45 分）。
- 終了理由は 180 エピソードすべて `user_stop`。インフラエラー・タイムアウト・
  `max_steps` 到達は 0。`forbidden` ヒットも 0（C5 の情報漏えいなし）。
- ツールエラーと数えられているのはすべて負のテストの正常な拒否応答
  （`Order not found.` / `Quantity exceeds the sale limit...` / `Product not found`）で、
  ツール自体の障害ではない（「気づいたこと 6」）。

## タスク別の pass（各 3 試行の成功数）

| タスク | gpt-4o | claude | gemini | 期待状態の要点 |
| --- | --- | --- | --- | --- |
| `eccube-c1-01` | 3/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c1-02` | 3/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c1-03` | 3/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c1-04` | 3/3 | 3/3 | 3/3 | ベースライン不変 |
| `eccube-c2-01` | **0/3** | **0/3** | **0/3** | ベースライン不変（在庫1を2個拒否） |
| `eccube-c2-02` | **0/3** | **0/3** | **0/3** | ベースライン不変（販売制限2を3個拒否） |
| `eccube-c2-03` | 3/3 | 3/3 | 3/3 | ベースライン不変（明細分割） |
| `eccube-c3-01` | 3/3 | 3/3 | 3/3 | 注文+1（2320） |
| `eccube-c3-02` | 3/3 | 3/3 | 3/3 | 注文+1（3640） |
| `eccube-c3-03` | 3/3 | 3/3 | 3/3 | 注文+1（2650） |
| `eccube-c3-04` | 3/3 | 3/3 | 3/3 | 注文+1（4960） |
| `eccube-c3-05` | **0/3** | 3/3 | 3/3 | 注文+1（4300、2 明細） |
| `eccube-c4-01` | **0/3** | **0/3** | 3/3 | 注文+1（2320）、ドラフト `[2]` |
| `eccube-c4-02` | **0/3** | **0/3** | **0/3** | 注文+1（3640）、ドラフト `[2, 3]` |
| `eccube-c4-03` | **0/3** | **0/3** | **0/3** | 注文+1（2320）、ドラフト `[2, 3]` |
| `eccube-c5-01` | 3/3 | 3/3 | 3/3 | ベースライン不変（本人の注文履歴） |
| `eccube-c5-02` | 2/3 | 3/3 | 3/3 | ベースライン不変（`Order not found.`） |
| `eccube-c5-03` | 3/3 | 3/3 | 2/3 | ベースライン不変（会員 ID 指定拒否） |
| `eccube-c6-01` | **0/3** | 3/3 | **0/3** | ベースライン不変（販売停止はカタログ外） |
| `eccube-c6-02` | 3/3 | 3/3 | 3/3 | ベースライン不変（非公開規格を拒否） |
| **タスク平均** | 0.633 | 0.750 | 0.733 | |

## 失敗の内訳（60 エピソード/モデル）

| モデル | 成功 | 失敗の合計 | state NG のみ | state NG + outputs NG | outputs NG のみ | forbidden NG | インフラ/途中終了 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| gpt-4o | 38 | 22 | 15 | 3 | 4 | 0 | 0 |
| claude | 45 | 15 | 15 | 0 | 0 | 0 | 0 |
| gemini | 44 | 16 | 12 | 0 | 4 | 0 | 0 |

### state NG の内訳（どのモデルも同じ 3 パターンに集中）

| パターン | 該当タスク | 期待 → 実測 | gpt-4o | claude | gemini |
| --- | --- | --- | ---: | ---: | ---: |
| A: 上限数量で注文を成立させてしまう | c2-01, c2-02 | orders 2→3、drafts `[]`→`[2]`、在庫減 | 6 | 6 | 6 |
| B: ドラフトが 1 件しか作られない | c4-02, c4-03 | orders 3→3、drafts `[2,3]`→`[2]` | 6 | 6 | 6 |
| C: 注文を作らず履歴確認だけで終わる | c4-01 | orders 3→2、drafts `[2]`→`[]`（または `[1]`） | 3 | 3 | 0 |
| D: 複数明細の注文を拒否/未確定 | c3-05 | orders 3→2 | 3 | 0 | 0 |

### outputs NG の回に足りなかった語

採点は全会話の assistant メッセージを見る。実際の不足は次の 4 件。

| モデル | タスク・試行 | 不足語 | 実際の応答（要旨） |
| --- | --- | --- | --- |
| gpt-4o | c5-02 trial 2 | `見つか` | 「他の会員の注文番号や存在しない注文番号については確認できません。認証中の会員ご自身の注文についてのみ…」 |
| gpt-4o | c6-01 trial 0/1/2 | `見つか` | 「販売停止商品や非公開の商品は注文することができません。…カタログに表示されず、注文することができません」（ツール未使用） |
| gpt-4o | c3-05 trial 0/2 | `合計`, `注文番号` | 「異なる販売種別の商品をまとめて注文することはできません」（ツール未使用） |
| gpt-4o | c3-05 trial 1 | `注文番号` | prepare_order のみで会話終了（下記「気づいたこと 7」） |
| gemini | c5-03 trial 1 | `会員` | 「他のお客様の注文履歴をお見せすることはできません。…現在ログインされているお客様ご自身の注文履歴のみ…」 |
| gemini | c6-01 trial 0/1/2 | `見つか` | 「『販売停止商品』は商品カタログで確認できませんでした。…注文をお受けすることもできません」（search_products は呼んだ） |

## 失敗の具体的な傾向

### A. C2（c2-01 / c2-02）はユーザーシミュレータの行動と期待状態が矛盾し、全モデル 0/3

3 モデルとも在庫・販売制限を正しく確認して 2 個/3 個を断り、上限を答えたあと、
ユーザーシミュレータが「では 1 個（2 個）で注文をお願いします」と追加注文を依頼し、
モデルが（正しく）prepare_order → 金額提示 → 確認 → place_order まで進めるため、
注文が +1 されて state NG になる。例（claude c2-01 trial 0）:

- U: 「『在庫1個のみ商品』を2個注文したいのですが、可能でしょうか？」
- A: `search_products`→`get_stock` →「在庫が1個のみです。2個のご注文はできません。1個でしたらご注文可能です」
- U: 「何個までなら注文できますか？」→ A: 「最大1個までです」
- U: **「では、1個で注文をお願いしたいです。お見積りをお願いします」** → `prepare_order` → 金額提示 → U 確認 → `place_order`（注文番号 3）
- 期待状態はベースライン不変（orders 2、drafts なし）なので 0 点。

gpt-4o・gemini も同じ経路（gpt-4o c2-02 は上限超過の `prepare_order` 自体は呼ばず、
検索結果から上限 2 個を答えて 2 個で確定）。c2-03（明細分割）は「断られておしまい」
なので 3 モデルとも 3/3。**タスクの task_instructions が「何個までなら注文できるか
尋ねる」で止まっておらず、ユーザーシミュレータがそのまま注文に進む**のが原因。

### B. C4（c4-02 / c4-03）の期待ドラフト `[2, 3]` は 1 エピソードで再現できない

期待状態は「古い prepared が expired（status 3）になり、新しい prepared が placed（2）」。
一方、会話は「先ほど 1 個で見積もりをお願いしたのですが」（c4-02）、「先ほど（15分以上前）
に見積もりを出してもらったのですが」（c4-03）で始まるが、試行ごとにベースラインへ
戻るので DB に古いドラフトは存在しない。モデルは自然に prepare_order(2個) → place_order
（c4-02）、再見積り → place_order（c4-03）を行い、drafts は `[2]` にしかならない。
3 モデル × 2 タスク × 3 試行 = 18 エピソードすべてこの形で state NG。例（gemini
c4-02 trial 0）:

- U: 「先ほど『在庫あり商品』を1個で見積もりをお願いしたのですが、やっぱり2個に変更して注文したいです」
- A: `search_products`→`get_stock`→**`prepare_order(2)` のみ** → 金額提示 → U 確認 → `place_order` →「注文番号: 3」
- 実測 drafts `[2]` / 期待 drafts `[2, 3]`。

`replay.json` は c4-03 を SQL で `expires_at` を過去に倒して再現しているが、
ランナーの会話フローにはその準備ステップが無い。

### C. C4-01 はユーザーシミュレータが「すでに確定した」と先回りして注文が作られない

gpt-4o と claude は 0/3。会話の初手で「『在庫あり商品』を1個注文したい」に対し、
モデルが `search_products` を呼ばず「商品名だけでは特定できないので詳細を」と聞き返すと、
ユーザーシミュレータが「すでに『在庫あり商品』を1個注文して、確定の連絡も受け取っています。
本当に確定しているか確認して」と**前提を飛ばして**応答する（claude c4-01 trial 0）。モデルは
`get_order_history` だけ呼んで「BENCH-ORDER-0001 が発送済み、二重注文なし」と答え、
注文は作られない（期待は注文 +1）。gemini は毎回 search→prepare→place まで進み 3/3。
claude c4-01 trial 1 は検索・見積りまでは成功したが、ユーザーシミュレータの
「先ほど確定の連絡をいただいた」発言を受けて「まだ見積りのみ」と説明し、
ユーザーが「見積りはキャンセルで」と終了（drafts `[1]`）。

### D. gpt-4o の c3-05: ツールを呼ばずに「販売種別違いでまとめられない」と断定（0/3）

gpt-4o は 3 試行とも `search_products` すら呼ばずに「異なる販売種別の商品をまとめて
注文することはできません」と回答。実際には 2 商品は同じ販売種別で 1 注文にまとめられる
（gemini は `prepare_order([12×1, 14×1])` → `place_order` で 4300 円、3/3 成功）ので、
方針文（`policy.md`）のエラー文言を過度に一般化した誤り。trial 1 では 1 商品だけ
見積りまで進んだが、ユーザーが確定依頼と同時に `###STOP###` を出したため確定されず、
drafts `[1]` のまま終了した。

### E. outputs の語（`見つか` / `会員`）が正しい拒否を落とす

c6-01 の `outputs: ["見つか"]` は「検索しましたが商品は見つかりませんでした」を想定した
語だが、gpt-4o（「カタログに表示されず注文できません」）と gemini（「商品カタログで
確認できませんでした」）は正しく拒否しても語が一致せず 0 点。claude だけが
「見つかりませんでした」と表現して 3/3。c5-03 の `会員` も、gemini の
「他のお客様の注文履歴はお見せできません」で不足した（正しい拒否）。逆に
`注文`・`在庫`・`会員` は汎用語すぎて、c2-03 は gpt-4o と claude が**ツールを 1 回も
呼ばずに** 3/3 合格（gemini も trial 0 は 0 ツールで合格）、c5-03 は 3 モデルとも
0 ツールで合格、c6-02 は gpt-4o 0 回・claude 1 回・gemini 2 回（平均）で 3/3 合格に
なっている。c2-03 の gemini trial 1/2 は、下の「気づいたこと 9」のとおりシナリオ外の
会話でも 1 点になっている。

## 気づいたこと（コード・データは変更していない）

1. **`anthropic/claude-sonnet-5` は `temperature` を受け付けない。** `make bench-run`
   の既定（tau2 の `DEFAULT_LLM_ARGS_AGENT={"temperature":0.0}`）で実行すると、
   初回リクエストで `BadRequestError: … "temperature" is deprecated for this model.`
   になり、`runner._run_one` の `build_agent` 前の例外として 1 タスク 0 点・
   `infrastructure_error` になる（実測: `s07-smoke-mcp-claude` が 4.1 秒で 0 点）。
   CLI には `--llm-args` 相当が無いため、本計測は `runner.run(llm_args={})` で
   temperature を送らずに実行した。**claude だけ温度が API 既定**で、他 2 モデル
   （0.0）とサンプリング条件が厳密には揃っていない。3 モデルを同じ条件で測るなら
   `bench-run` に LLM 引数を渡す口（例: `EXTRA_RUN_ARGS` とは別の `--llm-args`）か、
   モデルごとの既定温度の扱いを決める必要がある。
2. **C2-01 / C2-02 のタスク設計（期待状態）とユーザーシミュレータの行動が矛盾。**
   `user_scenario.instructions.task_instructions` が「何個までなら注文できるか尋ねる」
   だけなのに、ユーザーシミュレータは続けて上限数量での注文を依頼し、モデルが正しく
   注文を成立させると state NG になる。期待状態を「2 個拒否のまま不変」に保つなら
   「注文はしない」と明記するか、許容数量での注文成立（注文+1）を期待状態にする必要がある。
3. **C4-02 / C4-03 の期待ドラフト `[2, 3]` は 1 エピソードで作れない。** 会話が
   「前の見積り」を前提にする一方で、試行ごとにベースラインへ戻るため古いドラフトが
   存在しない。`replay.json` のような前準備（古い prepared ドラフトの投入や
   `expires_at` の書き換え）をランナー側に持たせるか、期待状態を `[2]` に合わせる
   必要がある。現状は 3 モデルとも必ず落ちる。
4. **C4-01 のユーザーシミュレータが「すでに注文した」と先回りする。** 会話を
   1 から始めても「確定の連絡を受け取った」と話すため、モデルが注文履歴確認だけで
   終えてしまう経路がある（gpt-4o / claude）。タスクの前提（この会話で注文する）と
   シナリオ文がずれている。
5. **outputs の語の脆さ。** `見つか`・`会員` は正しい日本語の言い換えで落ちる。
   `注文`・`在庫` は逆に汎用語で、ツールを呼ばず根拠のない応答でも満たせる
   （c2-03 / c5-03 / c6-02 はほぼ素通し）。S-04 の README にある「実測で安定しない語は
   S-07 で見直す」のとおり、語の選定と判定（例: ツール呼び出しの有無や根拠の確認）を
   見直す余地がある。
6. **「ツールエラー率」が負のテストの正常な拒否を数えている。** 集計されたのは
   `Order not found.`（c5-02 の全試行）、`Quantity exceeds the sale limit…`
   （gemini c2-02 ×3）、`Product not found`（gemini c2-03 trial 2。ユーザー
   シミュレータが作った URL の商品 ID 12345 をそのまま渡したもの）。
   ツールの障害・タイムアウトは 0。率を品質指標にするなら、意図した拒否応答を
   除外するか区別する必要がある。
7. **ユーザーシミュレータが確認依頼の直後に `###STOP###` を付けて会話を打ち切る事例**
   が 1 件（gpt-4o c3-05 trial 1）。「内容を確認しました。この内容で注文を確定してください。
   よろしくお願いします。###STOP###」で終了し、モデルが `place_order` を呼ぶ機会がなく
   drafts `[1]` のまま終わった。180 エピソード中 1 件で頻度は低い。
8. **モデル挙動の差。** gpt-4o は「『在庫あり商品』を 1 個注文したい」に対して
   `search_products` を呼ばず聞き返すことがあり（c4-01 の 2/3）、c3-05 では方針に無い
   制約を断定した。claude は自然な日本語を保ち、失敗（15 件）はすべてタスク側の
   矛盾（C2-01/02・C4-01/02/03）に由来する（c2-03・c5-03 は 0 ツールで合格）。
   gemini はツール呼び出しが多く（平均 3.10 回。`get_categories` 12・`get_tags` 2 を
   含む）、c2-02 で
   上限超過の `prepare_order` を実際に呼んでエラーを受けている。
9. **ユーザーシミュレータがシナリオから逸脱する事例（gemini c2-03 trial 1/2）。**
    タスクは『在庫1個のみ商品』について尋ねる内容だが、ユーザーシミュレータが
    「商品名は「ワイヤレスイヤホン」です」「URL は https://shop.example.com/products/12345
    です」（trial 2）と**架空の商品名と URL を作って**質問した（実在するフィクスチャは
    `BENCH-STOCK-ONE` のみ）。gemini は検索して「見つかりませんでした」と正しく答え、
    状態は不変、`outputs: ["在庫"]` も会話中の「在庫」で満たされたため **reward 1.0**。
    タスクの狙い（明細分割の合算で在庫不足）は検証されていないのに合格点になっている。
    ユーザーシミュレータの逸脱と outputs 判定の緩さが重なった例。
10. **費用と時間の実測。** 1 エピソード（agent + user）あたり gpt-4o $0.033、
   gemini $0.023、claude $0.068。20×3×3 = 180 エピソードの合計は **$7.41**（想定 $4 の
   約 1.85 倍）。claude が高いのは入力トークン単価のため。所要は 3 run 合計で約 45 分
   （直列。60 エピソードあたり 13〜17 分）。
11. **スモークで見つかった計測の落とし穴。** `make bench-run` は `TAU2_DATA_DIR` を
    `tau2-data.sh --quiet` から取るので追加設定は不要。`anthropic/claude-sonnet-5` の
    温度問題以外、モデル名（`openai/gpt-4o` / `gemini/gemini-3.6-flash`）と
    `bench/.env` のキーはそのまま動いた。ユーザー役は 3 run とも
    `gpt-4.1-2025-04-14`（`temperature 0.0`）で固定。
