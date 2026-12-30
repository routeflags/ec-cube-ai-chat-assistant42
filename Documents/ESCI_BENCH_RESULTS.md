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
| S3 | パイロット（test 100 件 × 3 試行） | **未実行**（承認待ち。§4） |
| S4 | 拡張実験（test 全 3,123 件） | **未実行**（別途承認。§4） |
| S5 | Task 2/3 | 未着手（別計画） |

**API 未実行のもの（S3 / S4）は「未計測」。数値を推測・捏造していない。**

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
  `/var/www/html/var/esci-baseline.db`）。
- train 5 クエリ（`seed=300` で抽定: `121731, 122193, 123254, 129327, 61768`）の候補和集合
  **126 商品**を投入。`search_products`（MCP）と Web チャットから参照できることを実測確認。
- **冪等性**: 同条件で再シードして投影ハッシュが一致した
  （`count=126`, `sha256=d70b3295faad8cce6a6716f7a7f2e94a5bfb546bf7849f4740a01268bd46548c`）。
  別の合成 fixture（6 商品）をシードすると `pruned=6` で削除され、再シードで元に戻ることも確認。
  コンテナを使う冪等性テストは `ESCI_DOCKER_TESTS=1` で有効化（ローカルで 11/11 緑）。
- 価格・在庫は固定の架空値（`price=1000`, `stock=100`, `stock_unlimited=true`）。
  fixture JSON の `synthetic` と manifest の `catalog.synthetic` に区別を残す。
- 商品フィールドに正解ラベル・query_id・採点用語を入れないことをテストで固定。

### 1.4 テスト

| コマンド | 結果 |
| --- | --- |
| `uv run --project bench pytest bench/tests -o addopts="" -q` | **168 passed, 10 skipped**（既存 τ-bench テストの退行なし） |
| `uv run --project bench pytest bench/tests/test_esci_*.py -o addopts="" -q` | **111 passed, 1 skipped**（skip は Docker 必須の冪等性テスト） |
| `ESCI_DOCKER_TESTS=1 uv run --project bench pytest bench/tests/test_esci_fixtures.py -o addopts="" -q` | **11 passed**（コンテナ使用） |

ESCI テストの内訳: scoring 25 / dataset 27 / runner 38 / baselines 11 / fixtures 11。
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

## 3. 未解決事項・上流の不明点

1. **nDCG 重みの不一致**: 上流に決着がない。両方式を別列で出し、外部値と比べるときは
   同じ方式で揃える。公開 README の nDCG 0.83 とは直接比較しない。
2. **未判定率の定義**: 「返した ID のうち qrels に無い割合」（クエリ平均）。Track A は
   候補 = 注釈済みなので常に 0。Track B のみ意味を持つ。カタログ外の注釈済み商品を
   返した場合も未判定として数える（I ではない）。
3. **Precision/Recall の関連定義**: Exact のみを既定にした（S/C を含める設定は可能）。
4. **日本語 BM25 のトークン化**: 文字 unigram+bigram（NFKC・小文字化）。形態素解析や
   Lucene とは一致しない。
5. **Track B のカタログ**: ESCI クエリに LIKE で当たらない商品名が多いため、
   標準検索はほぼ 0 件になる（実測）。S3 ではカタログを 100 クエリ分（数千商品）に
   広げても、クエリ全体 LIKE の性質は変わらない見込み。必要なら「クエリを語に分割して
   検索する」条件を別途定義するかは要相談（製品コードは変更しない前提）。
6. **チャット面のモデル切替**: ESCI ランナーはまだチャット面の `provider`/`model` を
   試行ごとに書き換えていない（S3 で複数モデルを測る前に `bench/eccube_tau2/chat_config.py`
   と同じ手順をランナーに組み込む必要がある）。
7. **API キー**: `bench/.env`（gitignore）は分離 worktree に無いため、`bench/scripts/env.sh`
   または環境変数で渡す。キーが無い面は未計測とする。

---

## 4. S3 パイロットの費用上限（承認依頼）と S4

### 4.1 S2 実測に基づく単価

| 面 | モデル | 1 クエリあたり実測 |
| --- | --- | ---: |
| A `llm-candidates` title-only | `openai/gpt-4o` | $0.0064 |
| A `llm-candidates` title-only | `anthropic/claude-sonnet-5` | $0.0176 |
| A `llm-candidates` title-only | `gemini/gemini-3.6-flash` | $0.0090 |
| A `llm-candidates` title+full | `openai/gpt-4o` | $0.0138 |
| B `mcp+llm` | `openai/gpt-4o` | $0.0040（ツール 1 呼び出し。ツールを増やすと上振れ） |
| B `chat+llm` | `openai/gpt-4o` | $0.0080 |
| B `ec-cube-standard` / 基線 | — | $0 |

### 4.2 S3（test 100 クエリ × 3 試行 = 300 エピソード / 面 / モデル）の見積り

| 面 | モデル数 | エピソード | 概算 |
| --- | ---: | ---: | ---: |
| A `llm-candidates` title-only | 3 | 900 | 約 $10（実測単価） |
| A `llm-candidates` title+full | 1（参考） | 300 | 約 $4 |
| A 基線（random / bm25-title / bm25-full） | — | 900 | $0 |
| B `ec-cube-standard` | — | 300 | $0 |
| B `mcp+llm` | 3 | 900 | 約 $6〜$20（ツール呼び出し回数で上振れ） |
| B `chat+llm` | 3 | 900 | 約 $7〜$15 |
| **合計（推奨構成）** | | 4,200 | **約 $27〜$50 → 上限 $75 を申請** |

- **推奨構成**: 上の表のとおり（A title-only 3 モデル、A title+full は gpt-4o のみ、
  B 3 方式 3 モデル、基線）。上限は **$75**。
- **所要時間**: 平均 3〜15 秒/エピソード、逐次実行で 3〜6 時間。並列 4 にすれば 1〜1.5 時間
  （現状のランナーは逐次。並列化は S3 前に対応可能）。
- **前提**: チャット面のモデル切替（§3-6）を S3 前に対応する。

### 4.3 S4（test 全 3,123 クエリ × 3 試行）の見積り（別途承認）

S3 の 31.23 倍。実測単価ベースで **約 $850〜$1,550**、計画時の保守見積りは **$1,420**。
上限は **$2,000** を目安に、S3 の実測を見て確定する。

---

## 5. 残作業（S3 以降）

- チャット面のモデル切替をランナーに組み込む（`chat_config.py` と同等の手順）。
- チャット面のトークン・費用を `plg_ai_chat_assistant_log` から records に取り込む。
- ランナーに並列実行（面・モデル・試行の独立実行）を入れる。
- S3 承認後: test 100 クエリ（`seed=300`）× 3 試行 × 承認された面・モデルで実行し、
  `summary.md` と本ファイルを更新。
