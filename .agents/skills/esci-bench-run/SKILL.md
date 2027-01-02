---
name: esci-bench-run
description: Amazon ESCI ベンチマーク（EC-CUBE の商品検索・ランキング品質）を回す・再計測する・費用を見積もる手順と落とし穴。ESCI の計測、S3-lite 回帰ゲート、検索・チャット改善の A/B、結果資料の更新をするときに使う。このリポジトリでは bench/esci/ と Documents/ESCI_BENCH_*.md・BENCH_NEXT_PLAN.md が実例。
---

# ESCI ベンチマークの計測（Track A / Track B）

実例: `bench/esci/`、`Documents/ESCI_BENCH_PLAN.md`、`Documents/ESCI_BENCH_RESULTS.md`、
`Documents/ESCI_TRACK_B_ANALYSIS.md`、`Documents/ESCI_TRACK_B_OFFLINE_EVAL.md`、`Documents/BENCH_NEXT_PLAN.md`。
以下は 2026-12-31 の実測から抽出した手順と落とし穴。

## 0. 最初に決める 3 つ

1. **何を測るか**:
   - **Track A（公式 Task 1・候補ランキング）** = 与えられた候補 20〜40 件の並べ替え。外部の研究・ベースラインと
     比較できる。測っているのは**モデルの判断力**。
   - **Track B（EC-CUBE エンドツーエンド検索）** = 79,957 件のカタログから探す。`ec-cube-standard`（LLM なし）/ 
     `mcp+llm` / `chat+llm` の 3 面。測っているのは**製品の検索体験**。
   - 2 つは別タスク。**数字を混ぜない・直接比べない**（結果資料も別の節にし、パネル間比較不可と注記する）。
2. **モデル**: 1 本に固定する（例 `openai/gpt-6-luna`、入力 $0.10 / 出力 $0.50 per 1M）。複数モデルを並べるなら費用が
   比例して増える（S3 = 3 モデルで $27〜$50 の見積りだった）。
3. **カタログ**: Track B は **S4 と同じフルカタログ（79,957 件）** で測る。小さいカタログ（S3 は 2,949 件）では
   未判定率が 1% 台になり、順位付けの問題が見えない。`--no-seed-fixtures` で既存カタログを使い、`summary.md` の
   `カタログ: EC-CUBE 投入商品数 79957` を確認する。

## 1. データとライセンス

- 上流 `amazon-science/esci-data` を commit で pin（現行 `7916cdf`…）し、Apache-2.0 の帰属を `bench/esci/NOTICE` に書く。
  上流コードはコピーしない（GPL の製品コードに入れない）。Parquet・フィクスチャ・生ログ・API キーは Git に入れない。
- データの置き場は `ESCI_DATA_DIR`（既定 `bench/.esci-data`、gitignore）: `raw/`（約 1.2GB）、`cache/`、`fixtures/`、
  `snapshots/`、`runs/<run-id>/`。取得は `make bench-esci-data`。
- **別 worktree のデータを共有する**とき: `raw` / `cache` / `snapshots` は symlink でよいが、**`fixtures` は実体コピー**
  （127MB）。symlink のままだと `tests/test_esci_fixtures.py` の `container_path` が `Path.resolve()` で
  リポジトリ外を見て 1 件落ちる。`runs/` はローカルに持つ。
- `ESCI_BENCH_ECCUBE_DIR` で EC-CUBE 実体の置き場を変えられる（既定 `bench/.ec-cube-esci`、約 60MB）。

## 2. 環境（Docker と DB）

- 専用 compose: プロジェクト `eccube-bench-esci`、ポート 8093、PostgreSQL 17、ボリューム `esci_var` / `esci_vendor` /
  `esci_plugin_vendor` / `esci_pgdata`。τ-bench 用 `bench/compose.yml`（8091、SQLite）とは完全分離。
- 起動: `ESCI_APP_ENV=prod make bench-esci-up`（冪等。インストール・プラグイン有効化・キャッシュ暖機を済ませる）。
  停止: `make bench-esci-down`（ボリューム・データは残る）。
- **SQLite では並列計測できない**: 1 リクエスト = 1 トランザクションのため `database is locked` で 4 並列中 3 件が 500。
  だから ESCI は PostgreSQL。
- **`shm_size: 1gb` が必要**: Docker 既定の `/dev/shm` 64MB だと、80k 商品の並列検索（T6b 後は複数 LIKE ＋
  候補 1,000 件）で PostgreSQL の並列ワーカーが `SQLSTATE[53100]: Disk full: could not resize shared memory segment`
  で失敗する（S3-lite で標準 16 件・chat 500 2 件、旧 S4 でも 34 件）。compose の `postgres` に設定済み。
- **`APP_ENV` は compose の環境変数が優先**される（`.env` を書き換えても効かない）。`up.sh` が `ESCI_APP_ENV` /
  `ESCI_APP_DEBUG` を export する。
- **プラグインは worktree を bind mount** している。製品コードを変えたら `make bench-esci-up`（`cache:clear`）で
  再読込する。`docker inspect eccube-bench-esci-eccube-1` でマウント元を確認できる。
- API キーは `bench/.env`（gitignore）に置く。seed はそこから読んで暗号化保存する。**コミットしない**。

## 3. モデル API の制約（2026-12-31 の実測）

- `gpt-6-luna`: `max_tokens` は 400 → **`max_completion_tokens`** 必須（`ai_models.json` の `max_tokens_param`）。
  tools 併用時は **`reasoning_effort: "none"` が必須**（`reasoning_effort_with_tools`）。`temperature: 0.0` は拒否
  （送らない。manifest に `temperature_requested: 0.0` / `temperature_applied: null` を記録）。`seed` は通る。
- **GPT-6 Astra 系（`gpt-6-astra` / `6.2` / `6.3`）と GPT-6.1 / 6.2 Sol は Chat Completions で tools と併用できない**
  （400、Responses API が必要）→ 同梱一覧に載せない。`gpt-6-terra`・`gpt-5` / `5-mini` / `5-nano` は 404。
  **モデル一覧を信用せず、1 リクエスト必ず投げて確かめる**。
- Anthropic / Gemini は `seed` を拒否、Claude 系は `temperature` も拒否（`litellm.drop_params = True`、code 側で再試行）。
- **chat 面は runner の `--max-tokens` が効かない**: 製品の `Config::max_tokens`（既定 4096）で送り、`seed` も
  `temperature` も送らない。manifest は面ごとに送った値だけを記録する（送っていない値は `null` + note）。

## 4. 回し方（段階とゲート）

1. **S1**: データ取得・検証・採点器・fixture。LLM なし（$0）。
2. **S2**: train 5 件スモーク。互換性・トークン数・実単価を確かめる（約 $0.3）。
3. **S3**: test 100 クエリ（`seed=300`）× 3 試行。
4. **S4**: test 全 3,123 クエリ × 3 試行（$25.57）。費用承認を取る。

**改善のたびに回すのは S3-lite 回帰ゲート**（S4 は 1 回 $25、重い）:

```sh
ESCI_APP_ENV=prod make bench-esci-up            # スタック起動（冪等）
make bench-esci-smoke                           # test 100 クエリ seed=300 × 1 試行 × Track B 3 面、約 $0.16・数分
ESCI_SMOKE_RUN_DIR=bench/.esci-data/runs/s3-lite-after make bench-esci-smoke   # 別ディレクトリで A/B
```

S4 再計測（1 試行、例）:

```sh
RUN=bench/.esci-data/runs/s4-luna-v2-t1; export PYTHONPATH=bench
uv run --project bench python -m esci.runner run --surface ec-cube-standard --split test --trials 1 --concurrency 8 --no-seed-fixtures --run-dir "$RUN"
uv run --project bench python -m esci.runner run --surface mcp+llm --split test --model openai/gpt-6-luna --condition title-only --trials 1 --concurrency 8 --max-tokens 1600 --reasoning-effort none --max-tool-calls 8 --mcp-rate-per-minute 540 --budget-usd 4 --no-seed-fixtures --append --run-dir "$RUN"
uv run --project bench python -m esci.runner run --surface chat+llm --split test --model openai/gpt-6-luna --condition title-only --trials 1 --concurrency 8 --max-tokens 1600 --reasoning-effort none --budget-usd 4 --no-seed-fixtures --append --run-dir "$RUN"
uv run --project bench python -m esci.runner report --run-dir "$RUN"
```

Make 変数（`bench-esci-run` / `bench-esci-smoke`）は `Makefile` を参照。並列・予算・トークン上限・レート制限・
`--append` はすべて Make 変数から渡る（過去に渡っていなかった不具合は修正済み）。

## 5. ハーネスの前提（公平性）

- **MCP のツール結果の切り詰めは既定で無制限**（`--max-tool-result-chars 0`）。旧 S4 は 4,000 文字で切り詰めて
  いて非空の 47.3% が壊れていた。**S4 を再現するときは `--max-tool-result-chars 4000` を明示する**（旧 S4 と
  厳密同じにはならない: 最終回答ターンが入るため）。
- `max_tool_calls`（8）に達したら、**ツールを渡さずに LLM を 1 回だけ呼んで最終回答させる**（旧 S4 は打ち切りで
  `empty_output` 272 件）。それでも空なら `empty_output`。
- MCP は `MCP_ALLOWED_TOOLS`（catalog 系 7 件）以外を実行しない（`place_order` 等をモデルが返しても呼ばない）。
- **chat のツール引数（keyword / limit / offset）は製品 API 応答・製品ログ・raw ログのどこにも残らない**（復元不可）。
  MCP の raw ログには残る。
- `--budget-usd` は面ごと・タスク開始時判定。並列時は最大 `--concurrency` 件ぶん超過し得る。超過分は
  `budget_exceeded` の失敗レコードになり分母は保たれる。未登録モデル + 予算指定は例外。
- 失敗（タイムアウト・HTTP 500・空回答）は**削除・再試行しない**。0 点で全クエリ分母に含める。
- 再実行で結果を上書きするときは**別の run-dir** を使い、どちらを正とするかを資料に書く。

## 6. 結果の読み方

- 採点は 2 方式を併記: `esci_repo_ndcg`（E=1, C=0.1, S=0.01, I=0。ESCI リポジトリ準拠）と
  `esci_challenge_ndcg`（E=1, S=0.1, C=0.01, I=0。KDD Cup 2022 方式）。上流はファイルによって重みが違うので
  分けて実装し、`pytrec-eval-terrier` と 1e-9 以内の一致をテストで固定している。
- `summary.md` の表は `all.*` = 失敗を 0 点として全クエリ分母。`summary.json` に `completed.*`（成功のみ）もある。
- 未判定率・架空 ID 率・完全順位出力率も見る。カタログが大きいほど未判定率は上がる（S3 2,949 件 1.8% →
  S4 79,957 件 23.7%）。Track B の採点候補はカタログ全件（`ec_id_map` の product_id）。
- 失敗理由: `empty_ranking`（回答はあるが該当なし）、`empty_output`、`chat_error`、`mcp_error`、`budget_exceeded`、
  `disallowed_tool`。`empty_ranking` は「検索が 0 件」と「0 件でないが正解が入らない」に分けて見る（raw ログ）。
- **条件を揃えて比べる**: trials・カタログ・ハーネス（T7 の前後）・モデル・トークン上限・並列。旧 S4（3 試行・T7 前）
  と改善後（1 試行・T7 後）は同じ条件ではない。結果資料は節を分け、条件差を書く（旧値は書き換えない）。

## 7. 改善の進め方（実例）

1. **原因分解**（$0）: raw ログと records から、失敗理由・検索語・0 件率・順位を集計する。
2. **オフライン評価**（$0）: `bench/esci/scripts/offline_search_eval.py` で全 3,123 クエリの検索のみを比較する。
   標準検索の再現 0.0969 対 S4 実測 0.0963 で検算できる（シード順まで再現すると 0.0967、リスト一致 99.3%）。
3. **製品実装**: 検索は案 B（`LOWER()` + 語分割 AND→OR + 候補 1,000 件 + 候補内 BM25）。全角商品名は
   「新検索で 0 件のときに原文で従来検索へフォールバック」で救い、複数規格は「在庫あり優先・低価格優先」で代表を
   決める。チャットはシステムプロンプトに再検索の指示、ツール説明は**命令形を書かない**既存ルールに従う
   （`openai-plugin/tool-catalog.json` と `Resource/assets/js/chat-widget.js` ＋ min を同期、`npm run build:assets`）。
4. **A/B（S3-lite）** → 効果を判定（例: MCP の nDCG が +0.05 以上・相対 +15% 以上、失敗率が悪化しない）。
5. **S4 1 試行**で全体確認 → 結果資料（§4.4）・README 英日・SVG（`bench/esci/scripts/render_bench_esci_svg.py`）を更新。

## 8. 費用（2026-12-31 の実測、`openai/gpt-6-luna`）

| 項目 | 費用 | 内訳・備考 |
| --- | ---: | --- |
| S1（データ・採点・fixture） | $0 | LLM なし |
| S2（train 5 件、4 モデル） | 約 $0.29 | モデル互換性と単価の確認 |
| S3（test 100 クエリ × 3 試行） | $0.75 | 上限 $5 で実行 |
| S4（test 3,123 クエリ × 3 試行） | $25.57 | Track A $10.89 / mcp $7.08 / chat $7.59 |
| モデルスモーク（24 モデル × 最小リクエスト） | 約 $0.10 | OpenAI / Anthropic / Gemini の一覧確認 |
| S3-lite 1 回（100 クエリ × 1 試行 × 3 面） | $0.157〜$0.181 | MCP $0.07〜0.08 / chat $0.08〜0.11 / 標準 $0 |
| S4 再計測（3,123 クエリ × 1 試行、改善後） | $5.17 | MCP $2.03 / chat $3.14 / 標準 $0 |
| **合計（上記すべて）** | **約 $32.6** | S3-lite は A/B で 4 回（$0.69） |

- 単価: `gpt-6-luna` = 入力 $0.10 / 出力 $0.50 per 1M トークン。100 クエリの MCP は約 $0.08、chat は改善後
  （再検索が増える）に約 $0.08〜0.11。
- 費用は `records.jsonl` の `cost_usd` を合算する（`summary.md` に費用が出ない場合がある。`manifest.json` の
  `budget_usd` は上限）。
- 見積りの目安: 100 クエリ × 3 試行 × 1 モデル ≈ $0.5（Track B のみ）、3,123 クエリ × 1 試行 ≈ $5、
  3 モデル・Track A 込みの S3 ≈ $27〜50、S4（3 試行）≈ $25。

## 9. 落とし穴（実際に踏んだもの）

- SQLite は並列で `database is locked` → PostgreSQL を使う。
- `/dev/shm` 64MB → `shm_size: 1gb`（`SQLSTATE[53100]`）。
- compose の `APP_ENV` は環境変数を `.env` で上書きできない → compose の `environment` を `ESCI_APP_ENV` から取る。
- 別 worktree のデータ symlink → `container_path` テストが落ちる → `fixtures` はコピー。
- `gpt-6-luna` に `max_tokens` / `reasoning_effort` 未指定 / `temperature: 0.0` を送ると 400。
- chat 面は `--max-tokens` が効かず `Config::max_tokens`（4096）で動く。manifest に記録するのは実送信値。
- モデル一覧に載っていても Chat Completions + tools で 400 になるモデル、404 の廃止モデルがある。
- 製品コードを変えたらスタックの再読込（`make bench-esci-up`）。
- 新旧の結果を同じ表で混ぜると、trials や T7 の有無で比較が崩れる。節を分けて条件を書く。
- データ・キー（`.env` / `.esci-data` / `.ec-cube-esci`）はコミットしない。

## 10. チェックリスト

- [ ] モデル・trials・カタログ件数・model_settings（seed / max_tokens / reasoning）を `manifest.json` で確認
- [ ] 失敗内訳と未判定率を確認し、失敗は 0 点で分母に含める
- [ ] Track A / Track B、旧条件 / 新条件を混ぜていない（条件差を資料に明記）
- [ ] 費用（`records.jsonl` の `cost_usd` 合算）と予算上限を記録
- [ ] データ・API キーを Git に入れていない（`git status` で `bench/.esci-data` 等が出ない）
- [ ] 終わったら `make bench-esci-down`（ボリュームは残す）
