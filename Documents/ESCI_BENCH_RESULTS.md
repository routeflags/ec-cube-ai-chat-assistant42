# Amazon ESCI ベンチマーク 結果（Issue #42）

実施日: 2026-12-31 / ブランチ: `feature/esci-bench`（基点 `feature/taubench-harness` `7be5642`）

- 計画・タスク分解・費用見積り: [ESCI_BENCH_PLAN.md](ESCI_BENCH_PLAN.md)
- 手順・仕様・出力: [../bench/esci/README.md](../bench/esci/README.md)
- 上流: `amazon-science/esci-data` 固定 commit `7916cdf6ab75a462e77f20ab40428a10923998d5`（Apache-2.0）

## 0. 現在の状態

| 段階 | 内容 | 状態 |
| --- | --- | --- |
| S1 | データ取得・検証・採点器・フィクスチャ・ベースライン・単体テスト | **完了** |
| S2 | 開発用スモーク（train 5 件 × 1 回） | **完了**（§2） |
| S3 | パイロット（test 100 件 × 3 試行、GPT-6 Luna） | **完了**（§3） |
| S4 | 拡張実験（test 全 3,123 件 × 3 試行、GPT-6 Luna） | **完了**（§4） |
| S4 再計測 | 改善後（T6b・T6c・T7 後）の拡張実験（test 全 3,123 件 × 1 試行） | **完了**（§4.4） |
| S5 | Task 2/3 | 未着手（別計画） |

**S4 の実費は $25.57（ランナー上限合計 $72、承認上限 $75）。すべて実測。未実行の測定点は「未計測」と明記。**

改善後の S4 再計測（1 試行、§4.4）の実費は $5.1721。

---

## 1. S1（LLM なし）の検証結果

### 1.1 上流データの取得と件数一致

固定 commit の Git LFS media URL から取得し SHA-256 で検証した。`product_locale=jp`,
`small_version=1` で上流 README の件数と**完全一致**した。

| ファイル | バイト数 | SHA-256 |
| --- | ---: | --- |
| `shopping_queries_dataset_examples.parquet` | 51,286,808 | `4a735b693b4a424a6fc67f5be6e4c811495c488bbf66d02a602d308b2744263a` |
| `shopping_queries_dataset_products.parquet` | 1,108,857,465 | `25124442d064d64b26f74082d6fa09438d679efc0c183cf28d19064a2b65a265` |
| `shopping_queries_dataset_sources.csv` | 1,682,802 | `a5fed8ecc016443de40bf3c63098f0e3f23bbe4daa4236f1c38b8c3184778c50` |

| スプリット | クエリ | 判断（judgements） | 一致 | 重複ペア | 商品行欠損 | タイトル欠損 |
| --- | ---: | ---: | --- | ---: | ---: | ---: |
| test | 3,123 | 88,789 | 上流 README と一致 | 0 | 0 | 0 |
| train | 7,284 | 209,094 | 上流 README と一致 | 0 | 0 | 0 |

- ラベル内訳（test）: E=41,597 / S=29,555 / C=4,033 / I=13,604。
- 結合は `(product_locale, product_id)`。examples 全体は 2,621,288 行（jp/small_version=1 に
  絞って 88,789 行）。
- S3 の固定抽定: `sorted(query_id)` を `random.Random(300)` でシャッフルして先頭 100 件
  （`dataset.select_queries`。同じ入力で常に同じ 100 件。テストで固定）。
- 候補の提示順は `query_id` と `seed` だけから決定的にシャッフルし、**ラベルに依存しない**。

### 1.2 採点器（2 方式）と trec_eval の一致

- `esci_repo_ndcg`: E=1, C=0.1, S=0.01, I=0（固定 commit の
  `prepare_trec_eval_files.py` の `E=4,S=2,C=3,I=1` に
  `trec_eval -m 'ndcg.1=0,2=0.01,3=0.1,4=1'` を適用した実効重み）
- `esci_challenge_ndcg`: E=1, S=0.1, C=0.01, I=0（KDD Cup 2022 方式）

`pytrec-eval-terrier`（trec_eval 9 系の C 実装）との一致を `test_esci_scoring.py` で固定した。

- reference 比較は gain を 10000 倍の整数にして渡す（pytrec_eval の rel は整数のみ）。
- 一致を確認したケース: 複数ランキング・nDCG 全体・nDCG@10・関連ゼロ（0.0）・
  欠損順位（結果に無い qrels 文書）・未判定文書の混入。差は `1e-9` 以内。
- trec_eval の振る舞いとして確認・固定したこと: 線形 gain、`Σ gain / log2(rank+1)`、
  IDCG は qrels の gain 降順、関連ゼロは 0、qrels に無い結果文書は順位の枠だけ消費。
- エッジケースの固定ルール（テストあり）: 重複 ID（最初の出現のみ）、架空 ID、
  未判定（I と見なさない）、同点（順位を保つ）、完全順位出力率、失敗（スコア 0 として
  全クエリ分母に含め、完了分の平均は `completed.*` に併記）。
- Precision@10 / Recall@10 の関連定義は既定で **Exact のみ**。

### 1.3 EC-CUBE 独立環境へのインポートと冪等性

- 専用 compose: `bench/esci/compose.yml`（プロジェクト `eccube-bench-esci`、ポート 8093、
  ボリューム `esci_*`、EC-CUBE 実体 `bench/.ec-cube-esci`、スナップショット
  `bench/.esci-data/snapshots/esci-baseline.sql`（pg_dump））。
- train 5 クエリ（`seed=300` で抽定: `121731, 122193, 123254, 129327, 61768`）の候補和集合
  **126 商品**を投入。`search_products`（MCP）と Web チャットから参照できることを実測確認。
- **冪等性**: 同条件で再シードして投影ハッシュが一致した
  （`count=126`, `sha256=d70b3295faad8cce6a6716f7a7f2e94a5bfb546bf7849f4740a01268bd46548c`）。
  別の合成 fixture（6 商品）をシードすると `pruned=6` で削除され、再シードで元に戻ることも確認。
  コンテナを使う冪等性テストは `ESCI_DOCKER_TESTS=1` で有効化（`test_esci_fixtures.py`
  全体 16 件。Docker 必須は `TestSeedIdempotency` の 1 件）。
- 価格・在庫は固定の架空値（`price=1000`, `stock=100`, `stock_unlimited=true`）。
  fixture JSON の `synthetic` と manifest の `catalog.synthetic` に区別を残す。
- 商品フィールドに正解ラベル・query_id・採点用語を入れないことをテストで固定。

### 1.4 テスト

PR #44 レビュー対応後の現状（S1 時点の記録は全体 168 passed / 10 skipped、ESCI 111
passed / 1 skipped だった）:

| コマンド | 結果 |
| --- | --- |
| `uv run --project bench pytest bench/tests -o addopts="" -q` | **199 passed, 12 skipped**（skip は生データ未取得 2・`ESCI_DOCKER_TESTS` 1・`BENCH_ALLOW_ORDER` 9） |
| `uv run --project bench pytest bench/tests/test_esci_*.py -o addopts="" -q` | **142 passed, 3 skipped**（skip は生データ未取得 2・Docker 1） |
| `ESCI_DOCKER_TESTS=1 uv run --project bench pytest bench/tests/test_esci_fixtures.py -o addopts="" -q` | `test_esci_fixtures.py` 全 16 件（コンテナ起動環境で実行。Docker 必須は 1 件） |

ESCI テストの内訳: scoring 29 / dataset 27 / runner 62 / baselines 11 / fixtures 16。
既存 τ-bench のテスト（bench/eccube_tau2, bench/eccube, bench/tests/test_*.py の既存分）は
そのまま緑。`bench/eccube_tau2/` の仕様・結果は変更していない。

### 1.5 S1 の実データでの参照値（参考、test 5 クエリ `seed=300`）

| 面 | ESCI repo nDCG | ESCI challenge nDCG | 完全順位率 |
| --- | ---: | ---: | ---: |
| `bm25-title` | 0.8731 | 0.8654 | 1.0 |

（`bench/.esci-data/runs/s1-real-bm25/`。S2/S3 の本番の数字ではなく、実データ経路の確認。）

---

## 2. S2 スモーク（train 5 件 × 各 1 回、`seed=300`）

実行日: 2026-12-31 / ラン: `bench/.esci-data/runs/s2-smoke/`
抽定クエリ（train, `seed=300`）: `121731, 122193, 123254, 129327, 61768`
（候補商品の和集合 126 件を EC-CUBE ESCI 環境に投入済み）

### 2.1 結果（全クエリ分母、失敗は 0 点）

| track | surface | モデル | 条件 | 件数 | 失敗 | repo nDCG | challenge nDCG | nDCG@10 | P@10 | R@10 | Exact@1 | 完全順位 | 未判定率 | 架空ID率 |
| --- | --- | --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| A | `random` | — | — | 5 | 0 | 0.7093 | 0.7371 | 0.4631 | 0.34 | 0.4059 | 0.20 | 1.00 | 0 | 0 |
| A | `bm25-title` | — | — | 5 | 0 | 0.7307 | 0.7707 | 0.5613 | 0.44 | 0.4688 | 0.60 | 1.00 | 0 | 0 |
| A | `bm25-full` | — | — | 5 | 0 | 0.8251 | 0.8487 | 0.6934 | 0.48 | 0.5450 | 0.80 | 1.00 | 0 | 0 |
| A | `llm-candidates` | `openai/gpt-4o` | title-only | 5 | 0 | 0.8329 | 0.8551 | 0.7811 | 0.58 | 0.6309 | 0.80 | 0.60 | 0 | 0.0154 |
| A | `llm-candidates` | `openai/gpt-4o` | title+full | 5 | 0 | 0.8153 | 0.8284 | 0.8391 | 0.58 | 0.6975 | 1.00 | 0.60 | 0 | 0.0111 |
| A | `llm-candidates` | `anthropic/claude-sonnet-5` | title-only | 5 | 1 | 0.4809 | 0.5032 | 0.4653 | 0.26 | 0.5267 | 0.60 | 0.60 | 0 | 0 |
| A | `llm-candidates` | `gemini/gemini-3.6-flash` | title-only | 5 | 0 | 0.8820 | 0.9013 | 0.8612 | 0.64 | 0.7214 | 0.80 | 1.00 | 0 | 0 |
| B | `ec-cube-standard` | — | — | 5 | 0 | 0.0478 | 0.0470 | 0.0718 | 0.04 | 0.0211 | 0.20 | 0.00 | 0 | 0 |
| B | `mcp+llm` | `openai/gpt-4o` | — | 5 | 4 | 0.0478 | 0.0470 | 0.0718 | 0.04 | 0.0211 | 0.20 | 0.00 | 0 | 0 |
| B | `chat+llm` | `openai/gpt-4o` | — | 5 | 4 | 0.0478 | 0.0470 | 0.0718 | 0.04 | 0.0211 | 0.20 | 0.00 | 0 | 0 |

- **サンプルは 5 クエリだけ**。この値でモデルや製品の優劣を結論にしない（S3 の
  100 クエリ × 3 試行で測る）。
- 両 nDCG の大小関係は重みの入れ替わり（C↔S）で説明できる。
  `*_challenge_ndcg` のほうが大きいのは S を上位に置く順位が多いため。
- `llm-candidates` の title+full は、q=123254 で説明文込みのプロンプトが長くなり
  出力が `max_tokens`（1200）内に収まらず 19/40 件しか返せなかった（nDCG 0.58）。
  条件の差はサンプル数が少なく断定しない。

### 2.2 失敗・再現性・モデルの適用

| 項目 | 実測 |
| --- | --- |
| 失敗（失敗 = 0 点として分母に含む） | 失敗は 9 件: claude の `empty_ranking` 1（q=129327）、mcp+llm の `empty_ranking` 4、chat+llm の `empty_ranking` 4 |
| Track B が低い理由 | 固定カタログは 5 クエリの候補和集合 126 商品。EC-CUBE 標準検索は日本語の**クエリ全体**を LIKE するため、ほとんどのクエリで 0 件（5 件中 1 件だけ 2 商品）。LLM 面は 0 件を「見つかりません」と返した（`empty_ranking`）。**ハーネスではなく製品の振る舞い** |
| 再現性 | `random` / `bm25-*` は同一設定で 2 回実行して同じ順位（テストでも固定）。`llm-candidates` は `seed=300` を OpenAI に渡し、`temperature=0.0`。他プロバイダはパラメータ差異あり（§2.4） |
| モデルの適用（チャット面） | `plg_ai_chat_assistant_log` で 5/5 が `provider=openai`, `model=gpt-4o`。ツールは 5/5 で `search_products` を使用。トークンは 14,574 in / 372 out（この面は PHP 側なので records の tokens/cost は 0） |
| モデルの適用（MCP 面） | 5/5 で `search_products` を実際に呼んだ（`tool_calls=1`） |
| 抽定と候補順 | `seed=300` で固定。manifest に `query_ids` と提示順の `candidate_sets` を保存 |

### 2.3 コストと所要時間（実測）

| track | surface | モデル | 件数 | 入力 tok | 出力 tok | 費用合計 | 平均所要 |
| --- | --- | --- | ---: | ---: | ---: | ---: | ---: |
| A | `llm-candidates` title-only | `openai/gpt-4o` | 5 | 7,096 | 1,449 | **$0.03223** | 3.21s |
| A | `llm-candidates` title+full | `openai/gpt-4o` | 5 | 21,648 | 1,495 | **$0.06907** | 3.23s |
| A | `llm-candidates` title-only | `anthropic/claude-sonnet-5` | 5 | 10,111 | 3,854 | **$0.08814** | 8.25s |
| A | `llm-candidates` title-only | `gemini/gemini-3.6-flash` | 5 | 6,569 | 17,199 | **$0.04497** | 15.04s |
| B | `mcp+llm` | `openai/gpt-4o` | 5 | 6,936 | 260 | **$0.01994** | 2.94s |
| B | `chat+llm` | `openai/gpt-4o` | 5 | （PHP 側）14,574 in / 372 out | — | **約 $0.0402**（ログのトークンから算出） | 2.66s |
| A/B | 基線・`ec-cube-standard` | — | — | 0 | 0 | $0 | <0.5s |

- records に記録された費用の合計は **$0.25435**、チャット面（PHP 側）の推定 $0.0402 を足すと
  **約 $0.29**。
- 単価は 2026-12 時点の想定単価（gpt-4o $2.50/$10、claude $3/$15、gemini $0.30/$2.50 per 1M）。
- gemini は出力トークンが多い（8000 上限を指定しても 3,000〜4,300 tok/クエリ）。
  推論分を含むためと思われる。

### 2.4 実装で見つけたパラメータ差異（S3 の比較条件に関係）

| 事象 | 対応 |
| --- | --- |
| anthropic/gemini は `seed` を受け付けない | `seed` は `openai/*` にだけ送る |
| `anthropic/claude-sonnet-5` は `temperature` も拒否（`temperature is deprecated for this model`） | メッセージに `temperature` を含む失敗のときだけパラメータを外して 1 回再試行（tau-bench の計測と同じ扱い） |
| `anthropic/claude-sonnet-5` は `ESCI-JP-` を付けずに ASIN だけを返すことがある | 既知の候補 ID に限った bare ID 抽出を追加（`parse_strategy=ids`） |
| チャット面の推論は PHP 側で token/cost が records に入らない | `plg_ai_chat_assistant_log` から集計（S3 ではランナーに取り込む） |
| `gemini-3.6-flash` は `max_tokens=1200` では出力が切れる | S2 は 8000 で計測。S3 ではモデル別の上限を設定にする |

---

## 3. S3 パイロット（test 100 クエリ × 3 試行、`seed=300`、GPT-6 Luna）

### 3.1 実行条件

| 項目 | 値 |
| --- | --- |
| クエリ | `split=test` の 3,123 から `select_queries(..., 100, seed=300)` で固定（manifest に `query_ids` を保存） |
| 試行 | 3（= 300 エピソード / 面 / 条件 / モデル） |
| モデル | `openai/gpt-6-luna`（AI モデル 1 本のみ。他モデルは使わない） |
| 温度 / seed / reasoning | 温度 0.0 を**要求**（gpt-6 は 0.0 を拒否するため送信せず既定 1。manifest に記録）、`seed=300`（openai/* のみ）、`reasoning_effort="none"` |
| 出力上限 | `max_completion_tokens=1600`（title-only/title+full/mcp+llm 共通。400 では候補 40 件のコード列が切れた） |
| 並列 | 8（面ごとに逐次、面内は並列） |
| 実行日 | 2026-12-31（UTC 07:34〜08:0x / ローカル 16:34〜17:1x） |
| データセット | `product_locale=jp`, `small_version=1`、test 3,123 クエリ / 88,789 判定 |
| 環境 | ESCI 専用 EC-CUBE 4.2 / **PostgreSQL 17**（§5.1 参照。SQLite では並列時に `database is locked`） |

### 3.2 結果（全クエリ分母、失敗は 0 点）

| track | 面 | 条件 | n | 失敗 | ESCI repo nDCG | ESCI challenge nDCG | nDCG@10 (repo) | P@10 | R@10 | Exact@1 | 完全順位 | 未判定率 | 架空 ID 率 |
| --- | --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| A | random | — | 300 | 0 | 0.7670 | 0.7890 | 0.5517 | 0.5130 | 0.4015 | 0.4700 | 1.0000 | 0.0000 | 0.0000 |
| A | bm25-title | — | 300 | 0 | 0.8547 | 0.8681 | 0.7078 | 0.6090 | 0.5107 | 0.6900 | 1.0000 | 0.0000 | 0.0000 |
| A | bm25-full | — | 300 | 0 | 0.8457 | 0.8591 | 0.6983 | 0.6060 | 0.5165 | 0.6900 | 1.0000 | 0.0000 | 0.0000 |
| A | `llm-candidates` | title-only | 300 | 0 | **0.9028** | **0.9131** | 0.8149 | 0.6853 | 0.5806 | 0.8800 | 0.7300 | 0.0000 | 0.0020 |
| A | `llm-candidates` | title+full | 300 | 0 | 0.8857 | 0.8969 | 0.7886 | 0.6693 | 0.5661 | 0.8333 | 0.5933 | 0.0000 | 0.0016 |
| B | `ec-cube-standard` | — | 300 | 0 | 0.1334 | 0.1302 | 0.1552 | 0.1110 | 0.1165 | 0.2400 | 0.0000 | 0.0030 | 0.0000 |
| B | `mcp+llm` | title-only | 300 | 26 | 0.4408 | 0.4302 | 0.5286 | 0.3903 | 0.3529 | 0.7533 | 0.0000 | 0.0166 | 0.0000 |
| B | `chat+llm` | title-only | 300 | 60 | 0.2854 | 0.2779 | 0.3577 | 0.2217 | 0.2020 | 0.6600 | 0.0000 | 0.0074 | 0.0000 |

- 失敗の内訳: `mcp+llm` 26（empty_ranking 25・empty_output 1）、`chat+llm` 60（すべて
  `empty_ranking` = モデルが「該当商品なし」と回答）。API 障害・タイムアウト・パース
  失敗は 0。
- 完全順位（`complete_ranking`）は Track B では常に false（返す ID が候補注釈済みで
  ないため仕様上そうなる。Track A の指標）。
- Track A は `title-only` が `title+full` を上回った（S2 の 5 件では逆だった）。
  100 クエリでは改善幅は小さく、入力トークンは title+full が約 4 倍（下記）。
- Track B は `mcp+llm` が `ec-cube-standard` を大きく上回る（ツールで検索し直せるため）。
  `chat+llm` はモデルが「見つからない」と返す率が高い（60/300）。
  EC-CUBE 標準検索はクエリ全体 LIKE のため大半が 0 件（Track B のカタログは
  100 クエリ分 = 2,949 商品）。

### 3.3 費用・所要時間（実測）

| 面 | 条件 | エピソード | 入力/出力トークン | 実測費用 | 平均所要 |
| --- | --- | ---: | ---: | ---: | ---: |
| A `llm-candidates` | title-only | 300 | 553,362 / 102,779 | $0.1067 | 2.5 s |
| A `llm-candidates` | title+full | 300 | 2,137,548 / 104,519 | $0.2660 | 3.2 s |
| B `mcp+llm` | — | 300 | 1,505,062 / 41,212 | $0.1711 | 5.1 s |
| B `chat+llm` | — | 300 | 1,771,012 / 57,808 | $0.2060 | 4.4 s |
| 基線・`ec-cube-standard` | — | 1,200 | 0 / 0 | $0 | 0〜1 s |
| **合計** | | 2,400 | | **$0.7499**（上限 $5 の 15%） | |

- 単価（1 エピソード）: title-only $0.00036 / title+full $0.00089 / mcp+llm $0.00057 /
  chat+llm $0.00069。
- 実行時間: 準備（シード・スナップショット）を除き、面の実行は合計約 16 分（並列 8）。
  再実行（MCP のレート制限対応後）を含めても約 40 分。

### 3.4 S3 で直した実装上の問題（S4 前に必要だったもの）

1. **GPT-6 Luna の API 制約**（製品側の最小修正 + bench 設定）
   - `max_tokens` は 400（`max_completion_tokens` が必要）→ `OpenAiAgent` で gpt-6 系も
     `max_completion_tokens` を使う。
   - tools 併用時は `reasoning_effort="none"` が必須（未指定は 400）→
     `ai_models.json` のモデル定義に `reasoning_effort_with_tools` を追加し、
     `OpenAiAgent` が tools 併用時にその値を送る。`AiAgentFactory` が
     `AiModelRegistry` を `OpenAiAgent` に渡す（PluginData を最優先で読む）。
   - 製品の `Resource/config/ai_models.json` は変えず、bench のシードが
     `bench/esci/fixtures/ai_models.esci.json` をコンテナの
     `app/PluginData/AiChatAssistant42/ai_models.json` に置く。
   - `temperature: 0.0` は gpt-6 では 400（既定 1 のみ）→ 送らない。`seed: 300` は通る。
2. **チャット面の並列化**: `db_query` をコンテナ内 PHP（`query.php.tmpl`）に置き換え、
   `set_chat_model` で `plg_ai_chat_assistant_config` を書き換え、トークンは
   `plg_ai_chat_assistant_log` から取得（`MAX(CAST(tools_used AS TEXT))`）。
3. **EC-CUBE の DB を PostgreSQL に**（§5.1）。SQLite では 4 並列でも
   `database is locked`（TransactionListener が 1 リクエスト = 1 トランザクションを
   張り、LLM 呼び出し中も保持するため WAL の BUSY_SNAPSHOT になる）。
4. **MCP の製品側レート制限**: `mcp_request=600/分/IP`、ツール既定 `120/分/会員`。
   - ベンチ専用の会員 12 名をシードで作り、スレッドごとに別会員で OAuth ログイン。
   - ツール呼び出しは 540/分にクライアント側で間隔を空ける（`--mcp-rate-per-minute`）。
   - `tools/list` が空のまま進むと「ツールなしの LLM」を測ってしまうので、
     取得できるまで待ち、空なら失敗として終了する（`no_mcp_tools`）。
5. **壊れたコード出力**: モデルが `ESCI-JP-ESCI-JP-...` を返すと 2,460 文字のコードに
   なって records 生成で run 全体が落ちた。コードの接尾辞を 63 文字に制限し、記録
   生成の失敗でも記録を残す（`record_error`）。
6. **シードのメモリ**: 8 万商品の投入で dev の SQL デバッグホルダが 2GB を超える
   （`doctrine.debug_data_holder->reset()` を 200 件ごとに呼ぶ）。`dtb_product.name` は
   varchar(255) なので長いタイトルは切り詰める。
7. **ベンチの EC-CUBE 環境**: 1 リクエストの PHP 起動が dev で約 0.8 秒、prod で
   0.02〜0.1 秒。S4 は `ESCI_APP_ENV=prod` で実行（`make bench-esci-up ESCI_APP_ENV=prod`）。

---

## 4. S4（test 全 3,123 クエリ × 3 試行 = 9,369 エピソード / 面）

- 実行: `bench/.esci-data/runs/s4-luna-*`（Track A / Track B MCP / Track B chat を
  3 プロセス並列で実行し、最後に統合して `bench/.esci-data/runs/s4-luna/` を作る）。
- 予算: ランナー上限の合計 $72（Track A title-only $10、title+full $18、mcp+llm $28、
  chat+llm $16）。計画上の承認上限は $75。
- モデル・条件は S3 と同じ（`openai/gpt-6-luna`、`reasoning_effort=none`、`seed=300`、
  `max_completion_tokens=1600`、温度は送信せず）。ただし `max_completion_tokens=1600` と
  `seed=300` は Track A / `mcp+llm` のランナー発行リクエストにだけ効く。`chat+llm` は
  製品（`OpenAiAgent`）が送るため製品 `Config::max_tokens`（既定 4096）を使い、`seed`
  も温度も送らない。
- 実行: 2026-12-31 17:35〜19:09（UTC 09:35〜11:09）。構成: Track A（16 並列）／
  Track B MCP（12 並列・540/分ペーシング）／Track B chat（16 並列）の 3 プロセス並列。
- 環境: ESCI 専用 EC-CUBE `ESCI_APP_ENV=prod`（1 リクエスト 0.8 秒 → 0.02〜0.1 秒）、
  PostgreSQL 17、カタログ 79,957 商品（test 全クエリの候補和集合）。

### 4.1 結果（全クエリ分母、失敗は 0 点）

（この節の数値は T7 前・改善前の旧条件下の記録。T6b・T6c・T7 後の再計測は §4.4。）

| track | 面 | 条件 | n | 失敗 | ESCI repo nDCG | ESCI challenge nDCG | nDCG@10 (repo) | P@10 | R@10 | Exact@1 | 完全順位 | 未判定率 | 架空 ID 率 |
| --- | --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| A | random | — | 9,369 | 0 | 0.7468 | 0.7707 | 0.5402 | 0.4771 | 0.4395 | 0.4755 | 1.0000 | 0.0000 | 0.0000 |
| A | bm25-title | — | 9,369 | 0 | 0.8441 | 0.8574 | 0.7034 | 0.5730 | 0.5553 | 0.6948 | 1.0000 | 0.0000 | 0.0000 |
| A | bm25-full | — | 9,369 | 0 | 0.8420 | 0.8549 | 0.7002 | 0.5703 | 0.5550 | 0.6897 | 1.0000 | 0.0000 | 0.0000 |
| A | `llm-candidates` | title-only | 9,369 | 0 | **0.8949** | **0.9053** | 0.8007 | 0.6385 | 0.6203 | 0.8337 | 0.7738 | 0.0000 | 0.0013 |
| A | `llm-candidates` | title+full | 9,369 | 0 | 0.8884 | 0.8986 | 0.7986 | 0.6363 | 0.6186 | 0.8340 | 0.6188 | 0.0000 | 0.0021 |
| B | `ec-cube-standard` | — | 9,369 | 34 | 0.0963 | 0.0926 | 0.1141 | 0.0780 | 0.0825 | 0.1655 | 0.0000 | 0.0554 | 0.0000 |
| B | `mcp+llm` | title-only | 9,369 | 1,213 | 0.3208 | 0.3098 | 0.3791 | 0.2561 | 0.2567 | 0.5611 | 0.0000 | 0.2064 | 0.0000 |
| B | `chat+llm` | title-only | 9,369 | 1,946 | 0.2066 | 0.2002 | 0.2498 | 0.1465 | 0.1565 | 0.4288 | 0.0000 | 0.2681 | 0.0000 |

- S3（100 クエリ）と同順位: Track A は `llm-candidates`（title-only）> `bm25-title` >
  `bm25-full` > `random`。Track B は `mcp+llm` > `chat+llm` > `ec-cube-standard`。
- 失敗の内訳:

| 面 | 失敗 | 内訳 |
| --- | ---: | --- |
| `llm-candidates`（両条件） | 0 | — |
| `ec-cube-standard` | 34（0.36%） | `mcp_error: Internal error`（MCP 側の一時的 500） |
| `mcp+llm` | 1,213（12.9%） | `empty_ranking` 941、`empty_output` 272（モデルが最終回答を返さず終了） |
| `chat+llm` | 1,946（20.8%） | `empty_ranking` 1,910、`empty_output` 11、`chat_error` 25（うち 23 は HTML の HTTP 500、2 は製品のエラーメッセージ） |

- レート制限（MCP）・タイムアウト・parse 失敗は 0。
- `mcp+llm` の `empty_output` は「ツール上限（8）まで呼んで最終テキストを返さずに終わった」
  ケース。仕様では失敗 = 0 点として全クエリ分母に含める。
- Track B はカタログが 79,957 商品に増えたため未判定率が S3 より上がった
  （返した商品のうち、そのクエリの qrels に無い割合）。

### 4.2 費用・所要時間（実測）

| 面 | 条件 | エピソード | 入力 / 出力トークン | 実測費用 | 平均所要 |
| --- | --- | ---: | ---: | ---: | ---: |
| A `llm-candidates` | title-only | 9,369 | 16,496,130 / 3,068,336 | $3.1838 | 2.6 s |
| A `llm-candidates` | title+full | 9,369 | 61,686,675 / 3,080,281 | $7.7088 | 2.9 s |
| B `mcp+llm` | — | 9,369 | 64,312,713 / 1,306,849 | $7.0847 | 5.5 s（ツール 2.96 回/エピソード） |
| B `chat+llm` | — | 9,369 | 67,097,945 / 1,758,136 | $7.5889 | 4.5 s（ツール 1.89 回/エピソード） |
| 基線・`ec-cube-standard` | — | 37,476 | 0 / 0 | $0 | 0〜1.3 s |
| **合計** | | 74,952 | | **$25.5661**（ランナー上限合計 $72 の 35%） | |

- 見積り（S2 実測単価からの外挿）との比較:

| 面 | 事前見積り（S3 単価 × 31.23） | 実測 |
| --- | ---: | ---: |
| A `llm-candidates` 2 条件（S2 見積り） | 約 $10 | **$10.89** |
| B `mcp+llm`（S2 見積り $0.4〜$2/クエリを 100 クエリで換算） | 約 $13〜$66 | **$7.08** |
| B `chat+llm`（同上） | 約 $13〜$66 | **$7.59** |
| **合計** | 当初見積り $13〜$66（S2 時点の $1,420 はモデル変更前） | **$25.57** |

- 実行時間: 3 プロセス並列で約 1 時間 34 分（17:35〜19:09）。内訳のボトルネックは
  `mcp+llm`（1 エピソード 5.5 秒 × 9,369 を 12 並列 → 約 72 分）。逐次なら十数時間。

### 4.3 S4 で判明したこと・注意

1. **並列化は製品の制約とセット**: 製品の MCP レート制限（600/分/IP・120/分/会員）は
   変えていない。ベンチ側で会員 12 名にして 540/分に抑えた。S4 の実測でレート制限
   エラーは 0。上限を超える速度で測るには製品側の定数変更が必要（未実施）。
2. **1 リクエストの PHP コスト**: dev 環境は 1 リクエスト約 0.8 秒（Symfony debug +
   クエリログ）。prod では 0.02〜0.1 秒。Track B の約 52,000 リクエストを回すには
   prod が実用的（`ESCI_APP_ENV=prod`）。
3. **EC-CUBE の検索がボトルネック**: `search_products` は `name` / `search_word` /
   `product_code` の LIKE（ESCAPE 付き）で、`OR` がテーブルをまたぐためインデックスが
   効かず 80k 行で約 30ms（SQL のみ）。PHP 込みで 0.05〜0.1 秒（prod）。
   Track B の低さは主に「クエリ全体 LIKE で 0 件」になるため（S3 と同じ）。
4. **失敗は「モデルの振る舞い」と「過渡障害」に分かれる**:
   - `empty_ranking`（モデルが「該当なし」と回答）は仕様どおり失敗（0 点）として記録。
   - `empty_output`（最終回答なし）も同様。
   - `ec-cube-standard` の 34 件（MCP の一時 500）と `chat_error` 25 件（HTTP 500）は
     環境の過渡障害。記録は残し、分母に含めた（削除・再試行していない）。
5. **温度**: `temperature: 0.0` は gpt-6-luna が拒否するため送っていない（S3 と同じ）。
   manifest に要求値 0.0 と実際に送った値（なし = 既定 1）を記録。
6. **完全順位率**: Track A title-only 0.77 / title+full 0.62。候補数が多いクエリで
   モデルが全候補を返さないことがある（出力上限 1600 トークン、400 では 40 候補が切れた）。
7. **T7 前の旧条件で測った数値**: S4（および S3）は、MCP のツール結果を
   4,000 文字で切り詰め（`--max-tool-result-chars 4000` 相当）、`max_tool_calls`（8）に
   到達したら最終回答ターンなしで打ち切る実装で実行した。T7 後は既定が
   **切り詰め無制限（`0`）**・**上限到達後に最終回答ターンを 1 回**に変わるため、
  上の S4 の数値（特に `mcp+llm` の失敗 1,213 件・`empty_output` 272 件・nDCG）は
   新既定とは同じ条件ではない。S4 の数値・表は書き換えず、旧条件の記録として残す。
   再実行・比較の方法は §5.2 と `bench/esci/README.md` §10（S3-lite 回帰ゲート）を参照。
   T7 後の再計測は §4.4。

### 4.4 改善後の S4 再計測（T6b・T6c・T7 後、test 全 3,123 クエリ × 1 試行）

T6b・T6c の製品改善、T7 のハーネス修正、PostgreSQL の `shm_size: 1gb` を入れたあとに
Track B 3 面を再計測した。**§4.1〜§4.3 の旧 S4 の数値・表は書き換えず、旧条件の記録と
して残す。**

- 実行: `bench/.esci-data/runs/s4-luna-v2-t1/`（2027-01-01 19:02〜20:12 JST、約 70 分）。
  test 全 3,123 クエリ × **1 試行** × Track B 3 面。Track A は再実行していない
  （§4.1 の旧 S4・3 試行のまま）。
- 製品コードの改善（取り込み済み）:
  - **T6b**: `ProductRepository::search()` を語分割 AND→OR ＋ 候補内 BM25 再ランクに
    変更（案 B。`ProductSearchNormalizer` / `ProductSearchRanker` を追加）。
  - **T6c**: チャットのシステムプロンプトに「商品検索の進め方」（0 件でも語を変えて
    再検索）を追加し、`search_products` の説明を更新。
  - 詳細とオフライン評価: [ESCI_TRACK_B_OFFLINE_EVAL.md](ESCI_TRACK_B_OFFLINE_EVAL.md)、
    [BENCH_NEXT_PLAN.md](BENCH_NEXT_PLAN.md) §6。
- ハーネスの修正（T7、旧 S4 との違い）: MCP ツール結果の切り詰め既定を**無制限**
  （`--max-tool-result-chars 0`）にし、`max_tool_calls`（8）到達後に**最終回答ターン
  を 1 回**行う。`manifest.json` の `tool_result` は `max_chars: 0` / `truncation:
  unlimited`、`records.jsonl` の `tool_result_truncations` は全件 0。
- 環境: ESCI 専用 EC-CUBE `ESCI_APP_ENV=prod`、PostgreSQL 17 の `shm_size: 1gb`
  （`31f9481` / `6b8b3ff`。Docker 既定の `/dev/shm` 64MB では 4 並列時に
  `SQLSTATE[53100] Disk full: could not resize shared memory segment` で失敗した）、
  カタログ 79,957 件（フル、`--no-seed-fixtures`）。
- 条件: モデル `openai/gpt-6-luna`、concurrency 8、予算上限は面ごと $4。
  `mcp+llm` は `seed=300`・`max_completion_tokens=1600`・`reasoning_effort=none`。
  `chat+llm` は製品経由で `Config::max_tokens`（既定 4096）を使い、`seed` も
  `temperature` も送らない。温度は今回も送っていない（`temperature_requested: 0.0`
  / `temperature_applied: null`）。

**結果（全クエリ分母、失敗は 0 点）**

| 面 | n | 失敗 | 内訳 | ESCI repo nDCG | ESCI challenge nDCG | nDCG@10 (repo) | P@10 | R@10 | Exact@1 | 未判定率 | 費用 | 平均所要 |
| --- | ---: | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `ec-cube-standard` | 3,123 | 0 | — | 0.3466 | 0.3363 | 0.4208 | 0.3051 | 0.3048 | 0.5427 | 28.43% | $0 | 883 ms |
| `mcp+llm` | 3,123 | 67 | `empty_ranking` 67 | 0.4362 | 0.4227 | 0.5046 | 0.3565 | 0.3536 | 0.6795 | 17.92% | $2.0288 | 4,603 ms |
| `chat+llm` | 3,123 | 27 | `empty_ranking` 19、`chat_error` 8 | 0.3523 | 0.3398 | 0.4185 | 0.2463 | 0.2771 | 0.6635 | 19.44% | $3.1433 | 6,062 ms |

- 合計費用 **$5.1721**。1 エピソードあたりでは `mcp+llm` $0.00065（旧 S4
  $0.00076）、`chat+llm` $0.00101（旧 S4 $0.00081）。
- `chat+llm` の `chat_error` 8 件は製品が返した HTTP 500「AI 応答の生成中にエラーが
  発生しました。」（製品の応答生成エラー）。HTML のシステムエラー画面は 0。
- `empty_output` は 3 面とも 0（旧 S4 は `mcp+llm` 272・`chat+llm` 11）。T7 の
  最終回答ターンで解消した。
- 完全順位率・架空 ID 率は 3 面とも 0（旧 S4 と同じ。Track B は候補全件を返さない）。

**旧 S4（§4.1、3 試行・T7 前・改善前）との比較**

| 面 | ESCI repo nDCG（旧 → 新） | 差 | 倍率 | ESCI challenge nDCG（旧 → 新） | 差 | 倍率 |
| --- | --- | ---: | ---: | --- | ---: | ---: |
| `ec-cube-standard` | 0.0963 → **0.3466** | +0.2503 | 3.6 倍 | 0.0926 → **0.3363** | +0.2437 | 3.6 倍 |
| `mcp+llm` | 0.3208 → **0.4362** | +0.1154 | +36.0% | 0.3098 → **0.4227** | +0.1128 | +36.4% |
| `chat+llm` | 0.2066 → **0.3523** | +0.1457 | +70.5% | 0.2002 → **0.3398** | +0.1396 | +69.7% |

| 面 | 失敗（旧 → 新） | 失敗率（旧 → 新） | 未判定率（旧 → 新） | nDCG@10 (repo)（旧 → 新） |
| --- | ---: | ---: | ---: | ---: |
| `ec-cube-standard` | 34 → 0 | 0.36% → 0% | 5.54% → 28.43% | 0.1141 → 0.4208 |
| `mcp+llm` | 1,213 → 67 | 12.9% → 2.1% | 20.64% → 17.92% | 0.3791 → 0.5046 |
| `chat+llm` | 1,946 → 27 | 20.8% → 0.9% | 26.81% → 19.44% | 0.2498 → 0.4185 |

**同じ条件での前後比較（S3-lite A/B、100 クエリ × 1 試行）**

旧→新の差には製品コード（T6b・T6c）とハーネス（T7）の両方が効いているため、製品改善
だけの効果は同じ条件で測った S3-lite A/B で読む。両方とも T7 後・フルカタログ（79,957
件投入）・`openai/gpt-6-luna`・concurrency 4・`seed=300` で、違うのは製品コードだけ
（`bench/.esci-data/runs/s3-lite/`（改善前）と `s3-lite-improved/`（改善後））。

| 面 | 改善前 `esci_repo_ndcg` | 改善後 `esci_repo_ndcg` | 差 | 倍率 | 失敗（前 → 後） |
| --- | ---: | ---: | ---: | ---: | ---: |
| `ec-cube-standard` | 0.1057 | **0.3234** | +0.2177 | 3.1 倍 | 0 → 0 |
| `mcp+llm` | 0.3393 | **0.4242** | +0.0849 | +25.0% | 11 → 5 |
| `chat+llm` | 0.1926 | **0.3372** | +0.1446 | +75.1% | 21 → 2 |

- 方向と大きさは S4 再計測と一致する（標準は 3 倍前後、`mcp+llm` +25〜36%、
  `chat+llm` +70% 前後）。
- `ec-cube-standard` の 0.3234 はオフライン評価（案 B、100 クエリ top10 = 0.3296）、
  S4 再計測の 0.3466 は案 B の全 3,123 クエリ top10 = 0.3460 とほぼ一致する
  （[ESCI_TRACK_B_OFFLINE_EVAL.md](ESCI_TRACK_B_OFFLINE_EVAL.md) §2.1）。

**読み方の注意**

1. **1 試行 vs 3 試行**: 新 S4 は 1 試行（3,123 エピソード/面）、旧 S4 は 3 試行
   （9,369 エピソード/面）。同じクエリ集合でも試行数が違い、1 試行のほうが標本分散は
   大きい。ただし差（+0.11〜+0.25）は S3-lite A/B でも同じ方向・大きさで出ている。
2. **T7 前後でハーネス条件が違う**: 旧 S4 は MCP ツール結果を 4,000 文字で切り詰め
   （`--max-tool-result-chars 4000`）、`max_tool_calls` 到達後に最終回答ターンなし。
   新 S4 は無制限・最終回答ターン 1 回。したがって旧→新の差は製品改善（T6b・T6c）と
   ハーネス（T7）の合効果で、製品改善単独の効果は上の S3-lite A/B で読む。
3. **Track A は再計測していない**: Track A（`random` / `bm25-*` / `llm-candidates`）の
   数値は §4.1 の旧 S4（3 試行）のまま。Track A は今回の変更（`ProductRepository::
   search()` とチャットのプロンプト）の影響を受けない。
4. **未判定率は標準で上がる**: `ec-cube-standard` の未判定率は 5.54% → 28.43%。語分割
   OR 検索で 0 件が減り、qrels に無い商品も返すようになったためで、失敗ではない。
   `mcp+llm`・`chat+llm` は低下した（20.64% → 17.92%、26.81% → 19.44%）。
5. **旧 S4 の `Internal error` 34 件は `/dev/shm` が原因と推定**: 旧 S4 の
   `ec-cube-standard` 34 件（`mcp_error: Internal error`）と `chat+llm` の HTML の
   HTTP 500 23 件は、PostgreSQL の `/dev/shm`（Docker 既定 64MB）不足による並列検索
   の失敗と見られる（`bench/esci/README.md` §1、`31f9481`）。新 S4 は `shm_size: 1gb`
   で実行し、`ec-cube-standard` の失敗は 0。
6. **新 S4 の `chat+llm` HTTP 500 8 件は製品の応答生成エラー**: 製品のエラーメッセージ
   を返したもので、HTML の 500 は 0。過渡障害との切り分けは記録からはできないため、
   失敗（0 点）として分母に含めた。
7. **§4.3 の 3・§6 の 5 は T6b で解消**: クエリ全体 LIKE による 0 件が主因だった標準
   検索は、語分割 OR ＋ 候補内 BM25 に変わった（§4.3 の数値は旧実装の記録）。
8. **T6e（レビュー修正）後の再確認**: 全角商品名のフォールバック・重複トークン除去・
   `knowledge_only` の整合を入れたあとに S3-lite（100 クエリ）をもう一度回した
   （`s3-lite-fixed`、費用 $0.1811）。標準 0.3264 / MCP 0.4252（失敗 4）/ chat 0.3318
   （失敗 2）で、修正前の改善後（0.3234 / 0.4242 / 0.3372）と変わらなかった（標本差）。
   上の S4 再計測の数値はそのまま有効。

---

## 5. 環境と再現手順（S3 以降）

### 5.1 ESCI 専用 EC-CUBE（PostgreSQL）

| 項目 | 値 |
| --- | --- |
| compose | `bench/esci/compose.yml`（`eccube` + `postgres`） |
| DB | PostgreSQL 17（`esci_pgdata` ボリューム）。SQLite は並列で書けないため |
| ポート | 8093（`ESCI_PORT`） |
| 起動 | `ESCI_APP_ENV=prod make bench-esci-up`（既定は dev） |
| シード | `make bench-esci-seed ESCI_SPLIT=test ESCI_QUERIES=3123 ESCI_SEED=300` |
| シード差し替え | `python -m esci.fixtures --split test --queries 100 --seed 300 --no-snapshot` |
| スナップショット | `bench/.esci-data/snapshots/esci-baseline.sql`（pg_dump） |
| スキーマ互換 | `name` 255 文字切り詰め、`secret_key` 一意、並列用の追加会員 12 名 |

### 5.2 実行コマンド（S3/S4 の実際の設定）

S4 は `bench/.esci-data/runs/s4-luna-a`・`bench/.esci-data/runs/s4-luna-b-mcp`・
`bench/.esci-data/runs/s4-luna-b-chat` の 3 プロセス並列で実行し、最後に統合して
`bench/.esci-data/runs/s4-luna/` を作る（`--run-dir` はリポジトリ直下ではなく
`bench/.esci-data/runs/...` に統一する）。

```bash
# Track A（基線 + LLM 候補ランキング）
for s in random bm25-title bm25-full; do
  PYTHONPATH=bench uv run --project bench python -m esci.runner run --surface $s \
    --split test --queries 3123 --seed 300 --trials 3 \
    --run-dir bench/.esci-data/runs/s4-luna-a --append
done
PYTHONPATH=bench uv run --project bench python -m esci.runner run --surface llm-candidates \
  --condition title-only --model openai/gpt-6-luna --max-tokens 1600 --reasoning-effort none \
  --split test --queries 3123 --seed 300 --trials 3 --concurrency 16 --budget-usd 10 \
  --run-dir bench/.esci-data/runs/s4-luna-a --append
PYTHONPATH=bench uv run --project bench python -m esci.runner run --surface llm-candidates \
  --condition title+full --model openai/gpt-6-luna --max-tokens 1600 --reasoning-effort none \
  --split test --queries 3123 --seed 300 --trials 3 --concurrency 16 --budget-usd 18 \
  --run-dir bench/.esci-data/runs/s4-luna-a --append

# Track B（MCP 検索 + 標準検索。EC-CUBE は prod で起動済み、カタログはシード済み）
PYTHONPATH=bench uv run --project bench python -m esci.runner run --surface ec-cube-standard \
  --no-seed-fixtures --split test --queries 3123 --seed 300 --trials 3 \
  --concurrency 12 --mcp-rate-per-minute 540 \
  --run-dir bench/.esci-data/runs/s4-luna-b-mcp --append
PYTHONPATH=bench uv run --project bench python -m esci.runner run --surface mcp+llm \
  --no-seed-fixtures --split test --queries 3123 --seed 300 --trials 3 --concurrency 12 \
  --mcp-rate-per-minute 540 --model openai/gpt-6-luna --max-tokens 1600 --max-tool-calls 8 \
  --max-tool-result-chars 4000 \
  --reasoning-effort none --budget-usd 28 \
  --run-dir bench/.esci-data/runs/s4-luna-b-mcp --append

# Track B（チャット面）
PYTHONPATH=bench uv run --project bench python -m esci.runner run --surface chat+llm \
  --no-seed-fixtures --split test --queries 3123 --seed 300 --trials 3 --concurrency 16 \
  --model openai/gpt-6-luna --budget-usd 16 \
  --run-dir bench/.esci-data/runs/s4-luna-b-chat --append
```

- **S4 再現コマンドの注意（T7 以降）**: S4 は MCP ツール結果を 4,000 文字で
  切り詰めて実行したので、上の `mcp+llm` コマンドには `--max-tool-result-chars 4000`
  を明記している。T7 後の既定は `0`（無制限）で、`max_tool_calls` 到達後は最終回答用の
  LLM 呼び出しを 1 回行う。切り詰めは上記で S4 と同じ 4,000 文字に戻せるが、
  最終回答ターンは常に有効で旧挙動には戻せないため、S4 と厳密に同じ条件にはならない
  （`empty_output` 等が変わり得る）。S4 の数値は旧条件の記録として扱う。
  軽い再測定は `make bench-esci-smoke`（S3-lite、README §10）を使う。
- 設定（温度 0.0 要求・実際に送った値・seed・reasoning_effort・並列数・予算）は
  run ごとに `manifest.json` と `manifests/<surface>-<model>-<condition>.json` に残る。
  チャット面の `model_settings` は、製品が使う `Config::max_tokens` に従うため
  `max_tokens: null`・`seed_applied: null`・`temperature_applied: null`・
  `reasoning_effort: null` と記録する（実際に送っていない値を記録しない）。
  非 LLM 面（`random` / `bm25-*` / `ec-cube-standard`）も同様に `null` と
  `not_applicable` の注記を記録する。

---

## 6. 未解決事項・上流の不明点

1. **nDCG 重みの不一致**: 上流に決着がない。両方式を別列で出し、外部値と比べるときは
   同じ方式で揃える。公開 README の nDCG 0.83 とは直接比較しない。
2. **未判定率の定義**: 「返した ID のうち qrels に無い割合」（クエリ平均）。Track A は
   候補 = 注釈済みなので常に 0。Track B のみ意味を持つ。カタログ外の注釈済み商品を
   返した場合も未判定として数える（I ではない）。
3. **Precision/Recall の関連定義**: Exact のみを既定にした（S/C を含める設定は可能）。
4. **日本語 BM25 のトークン化**: 文字 unigram+bigram（NFKC・小文字化）。形態素解析や
   Lucene とは一致しない。
5. **Track B のカタログと標準検索**: ESCI クエリに LIKE で当たらない商品名が多いため、
   標準検索はほぼ 0 件になる。クエリ全体 LIKE のため、語分割して検索する条件を
   別途定義するかは要相談（製品コードは変更しない前提。T6b で語分割 AND→OR ＋ 候補内
   BM25 に変更済み。再計測は §4.4）。
6. **温度**: 依頼は 0.0 だったが gpt-6-luna は 0.0 を拒否する（既定 1 のみ）。
   全サーフェスで温度は送っていない（chat 面の製品コードも温度を送らない）。
   manifest に `temperature_requested: 0.0` / `temperature_applied: null` を記録。
7. **API キー**: `bench/.env`（gitignore）は分離 worktree に無いため、`bench/scripts/env.sh`
   または環境変数で渡す。チャット面用のキーはシード時に `bench/.env` から DB へ入るので、
   シェルの export だけでは足りない。
8. **MCP のレート制限**: 製品の定数（`mcp_request=600/分/IP`、既定 120/分/会員）。
   S4 では会員 12 名 + 540/分のペーシングで回避した。この定数は変えていない。

---

## 7. 残作業

- 結果を Issue #42 に進捗コメントとして投稿する（S3/S4 完了報告）。
- T6b で Track B の検索条件（語分割 AND→OR ＋ 候補内 BM25、案 B）を実装済み
  （§4.4）。案 A（正規化テーブル）は未着手。
- MCP レート制限を超える並列測定が必要なら製品定数の扱いを相談（現状は未変更）。
- S3-lite の改善前後 A/B（T6d）と S4 再計測（T8、1 試行）は完了（§4.4）。
  §4.1 の S4 の数値は T7 前の旧条件のまま（§4.3 の 7 を参照）。
- S5（Task 2/3）は別計画。
