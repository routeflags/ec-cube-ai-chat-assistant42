# Amazon ESCI ベンチマーク追加 実装計画（Issue #42）

作成日: 2026-12-31 / 対象ブランチ: `feature/esci-bench`（基点 `feature/taubench-harness` `7be5642`） /
対象プラグイン: `AiChatAssistant42` 1.5.x

- Issue: [#42 Amazon ESCI ベンチマークの追加](https://github.com/routeflags/ec-cube-ai-chat-assistant42/issues/42)
- 関連: [TAU_BENCH_PLAN.md](TAU_BENCH_PLAN.md) / [TAU_BENCH_RESULTS.md](TAU_BENCH_RESULTS.md) / [ESCI_BENCH_RESULTS.md](ESCI_BENCH_RESULTS.md)
- 実装: `bench/esci/`（独立した外部評価プログラム） / テスト: `bench/tests/test_esci_*.py`

---

## 0. この文書の位置づけ

- **計画書**。S1（LLM なし）と S2（開発用スモーク）は本計画に沿って実装し、結果は
  `Documents/ESCI_BENCH_RESULTS.md` に書く。S3 以降は**親の承認が前提**で、承認前に
  実 LLM 実行はしない（§6）。
- 「こちらで決めた」と「親の判断待ち」を分ける（§12）。S3 の費用上限が承認されるまで
  S3 は実行しない。
- 本環境には `/researcher` `/plan-architect` `/implementer` `/reviewer` `/qa` のスキルが
  無いため、各 SKILL.md 相当の手順（調査 → 計画 → Plan Architect 観点の自己レビュー →
  実装 → 検収 → QA）を手順としてなぞった。Plan Architect 観点のレビューは §13 に残す。

---

## 1. 目的と非目的

### 目的

EC-CUBE の商品検索・推薦の品質を、外部研究と**比較可能な数字**にする。Amazon Shopping
Queries Dataset（ESCI）の Task 1（query-product ranking）を日本語・公式スプリットで
評価し、次を固定して再現可能にする。

1. データ版（上流 commit 固定）とハッシュ、抽出した query ID と候補集合
2. 採点器の定義（重み方式を明示的に 2 種類実装）
3. 面（surface）・モデル・試行回数・温度・seed
4. 失敗（タイムアウト・API 障害・パース失敗）を**除外せず**含めたスコア

### 非目的（やらないこと）

- **ESCI スコアと τ-bench の `pass^k` を合成しない**（ESCI に価格・在庫の正解も
  注文完了状態も無い。評価軸が別）。
- 公開 README の nDCG 0.83 と日本語 100 件の値を直接比較しない（全体ベースライン、
  スプリット・重み・候補集合が別）。
- `main` の変更・マージ、push、PR 作成。実ストアの操作。実注文。外部の商品画像取得。
- 上流の Parquet・変換済みフィクスチャ・生ログ・API キーを Git に入れない。
- GPL-2.0-only の製品コード（`Service/` / `Controller/` など）へ Apache-2.0 の
  上流コードを取り込まない。**上流コードはコピーせず**、採点器・データ処理は
  `bench/esci/` に仕様から独立実装する（境界は MCP / Web API）。

---

## 2. 確定事項（上流データ・ライセンス）

| 項目 | 値 |
| --- | --- |
| 上流 | https://github.com/amazon-science/esci-data |
| 固定 commit | `7916cdf6ab75a462e77f20ab40428a10923998d5` |
| ライセンス | Apache-2.0（README / LICENSE / NOTICE を確認。NOTICE は `Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.`） |
| データの実体 | リポジトリ内は Git LFS ポインタ。実体は GitHub LFS media URL から取得（`media.githubusercontent.com/media/.../<commit>/...`） |
| examples | `shopping_queries_dataset_examples.parquet` 51,286,808 bytes / sha256 `4a735b693b4a424a6fc67f5be6e4c811495c488bbf66d02a602d308b2744263a` |
| products | `shopping_queries_dataset_products.parquet` 1,108,857,465 bytes / sha256 `25124442d064d64b26f74082d6fa09438d679efc0c183cf28d19064a2b65a265` |
| sources | `shopping_queries_dataset_sources.csv` 1,682,802 bytes / sha256 `a5fed8ecc016443de40bf3c63098f0e3f23bbe4daa4236f1c38b8c3184778c50` |

- 値を固定する場所: `bench/esci/dataset.py` の `PINNED_COMMIT` / `FILES`。
  `download.py` は取得後に size と sha256 を検証し、違えば**非ゼロ終了**する。
- 取得先: `bench/.esci-data/raw/`（gitignore）。変換キャッシュは `bench/.esci-data/cache/`。
- 帰属表示: `bench/esci/NOTICE` に上流の出典・commit・ライセンス・改変内容（データの
  日本語サブセット化、採点重みの適用）を記録する。
- 元データと合成値の区別: ESCI に無い価格・在庫は固定の架空値（後述 §5.3）にし、
  `manifest.json` と fixture の `synthetic` フィールドで明示する。

---

## 3. 現行コードの確認結果（推測ではなく実測・読解）

| 確認したこと | 根拠 |
| --- | --- |
| bench は `uv` 管理、`require-python >=3.12,<3.14`、pytest は `bench/tests` | `bench/pyproject.toml` |
| 既存テストは 62 件前後が緑、コンテナ `eccube-bench`（8091）が前提の結合テストあり | `uv run --project bench pytest bench/tests -q`（実測） |
| 既存 compose はプロジェクト名 `eccube-bench`・ポート 8091・ボリューム `bench_*`・`bench/.ec-cube` を bind | `bench/compose.yml` |
| シードは PHP テンプレート（`seed.php.tmpl`）をコンテナ内で実行し、自然キーで upsert（冪等） | `bench/eccube/fixtures/seed.php.tmpl` |
| スナップショットはコンテナ内 `sqlite3 .backup/.restore`、復元時に `var/cache/*/pools/app/*` とセッションも消す | `bench/eccube/reset.py` |
| MCP クライアントは OAuth PKCE ログイン → `/mcp` JSON-RPC。`search_products` / `get_product_detail` 等 11 ツール | `bench/eccube/mcp_client.py`, `openai-plugin/tool-catalog.json` |
| Web チャットは `POST /api/ai-chat-assistant/chat`（`message` + `session_id` UUIDv4） | `bench/eccube/chat_client.py`, `Controller/Api/ChatApiController.php` |
| チャット面のモデルは `plg_ai_chat_assistant_config.provider/model`、トークンは `plg_ai_chat_assistant_log` | `bench/eccube_tau2/chat_config.py` |
| tau2 の自前ドメインは `bench/eccube_tau2/` にあり、**変更しない**（τ-bench の結果を守る） | `bench/eccube_tau2/*` |
| 既存 fixture 商品は 5 件の [bench] 商品。ESCI の大量商品と衝突しないよう product_code を分ける | `bench/eccube/fixtures/fixtures.json` |
| `bench/` は `bin/package.sh` の許可リストに無く、配布物に入らない | `bin/package.sh`（`INCLUDE_FILES`） |

---

## 4. 上流のデータ形式と採点仕様

### 4.1 データ形式（上流 commit で確認）

- `shopping_queries_dataset_examples.parquet`: `example_id`, `query`, `query_id`,
  `product_id`, `product_locale`, `esci_label`, `small_version`, `large_version`, `split`
- `shopping_queries_dataset_products.parquet`: `product_id`, `product_title`,
  `product_description`, `product_bullet_point`, `product_brand`, `product_color`,
  `product_locale`
- 結合キーは `(product_locale, product_id)`（上流 `prepare_trec_eval_files.py` と同じ）。
- Task 1 のフィルタ: `small_version == 1` かつ `split == {train,test}`。
  公式 README の表（JP）: train 7,284 クエリ / 209,094 判断、test 3,123 クエリ /
  88,789 判断（平均深さ 28.43）。

### 4.2 上流の nDCG 重みの不一致（Issue 記載の再確認）

固定 commit のコードを読んだ結果:

- `ranking/prepare_trec_eval_files.py` は qrels の `relevance_pos` を
  `E=4, S=2, C=3, I=1` で書く。
- 同スクリプト末尾コメントと `ranking/launch-predictions-task1.sh` は
  `terrier trec_eval ... -c -J -m 'ndcg.1=0,2=0.01,3=0.1,4=1'` を実行する。
  つまり rel 1→0, 2→0.01, 3→0.1, 4→1 に**再マップ**される。
- 実効の gain: **E(4)→1, C(3)→0.1, S(2)→0.01, I(1)→0**。
- 一方 KDD Cup 2022 の説明は **E=1, S=0.1, C=0.01, I=0**。

→ 採点器は**別々に 2 方式**を実装し、出力のどの列・どの値がどちらかを常に明示する。

| 名前 | gain (E/S/C/I) | 用途 |
| --- | --- | --- |
| `esci_repo_ndcg` | E=1, S=0.01, C=0.1, I=0 | 固定 commit の公開コード（prepare + trec_eval の再マップ）に準拠 |
| `esci_challenge_ndcg` | E=1, S=0.1, C=0.01, I=0 | KDD Cup 2022 ESCI Challenge 方式 |

### 4.3 trec_eval の参照実装との一致（実測で確認した性質）

`pytrec-eval-terrier`（trec_eval 9 系の C 実装バインディング）で実験し、次を確認した。

- 線形 gain `rel` を使う（2^rel−1 ではない）。DCG = Σ gain / log2(rank+1)（rank は 1 始まり）。
- IDCG は qrels の gain を降順に並べた Σ gain / log2(rank+1)。
- 関連文書ゼロのクエリは `ndcg = 0.0`。
- 結果に含まれない qrels 文書は「順位中の該当位置に gain 0」ではなく**単に無い**扱い。
  （IDCG は qrels 全体のまま）。
- 同点は docno 降順で決定的に並ぶ。重複は 1 つに畳まれる（辞書キー）。
- `ndcg` は全順位、`ndcg_cut_10` は上位 10 位までの DCG と、理想上位 10 位の DCG の比。
- `pytrec_eval` の rel は**整数のみ**。よって参照テストは gain を 10000/1000/100/0 に
  整数スケールして比較する（比は不変）。

本実装の浮動小数 gain と参照実装の整数スケール値の差は `1e-9` 以内を要求する。

### 4.4 採点の固定ルール（エッジケース）

| ケース | 扱い |
| --- | --- |
| 重複 ID（同一商品が複数順位） | 最初の出現だけ採用、後続は捨てて `duplicate_id_count` に計上 |
| 候補に無い ID（架空 ID） | 順位の**枠は消費**（gain 0）し、`fabricated_id_rate` に計上 |
| 未注釈商品（Track B のカタログ外注釈） | gain 0、`unjudged_rate` に計上（I と見なさない） |
| 関連文書ゼロ（IDCG=0） | nDCG = 0.0、`zero_relevant` に計上 |
| 回答が空・パース失敗・API 障害・タイムアウト | **スコア 0 として全クエリ分母に含める**。`failure_reason` を残す。成功のみの平均は `*_completed` として別掲 |
| 候補の一部しか順位付けしない | 足りない候補は gain 0（末尾扱い）。`complete_ranking = false` |
| 同点 | 出力順をそのまま保持（順位は与えられた順）、乱数・ソートし直しはしない |
| 完全順位出力率 | 「重複なし・全候補を含む」の割合 |
| Precision@10 / Recall@10 の関連定義 | **Exact のみ**（既定、`relevant_labels={"E"}` で変更可）。P@10 の分母は常に 10 |
| Exact@1 | 1 位のラベルの割合（Exact なら 1） |

---

## 5. 評価トラックの設計（混ぜない）

### 5.1 A. ESCI 準拠の候補ランキング（外部比較用）

- 対象: `product_locale=jp`, `small_version=1`, `split=test`（S3）または `train`（S2）。
- 各 query の全候補（公式の examples にある `product_id` 集合）を用意し、正解ラベルは
  評価器だけが持つ。
- 候補を EC-CUBE に投入（`product_code = ESCI-JP-<product_id>`）。候補順はラベルと
  無関係に `seed` と `query_id` から決定的にシャッフルする（`dataset.assign_candidate_order`）。
- 面:
  - `llm:candidates`（メイン）: 1 リクエストでクエリ + 候補（コード + タイトル、条件
    `title-only`）を渡し、全候補の順位付きコードを返させる。`title+description` は別集計。
  - `baseline:random` / `baseline:bm25-title` / `baseline:bm25-full`（LLM なし）。
  - `mcp:candidates`（任意・高コスト）: 候補コード一覧を渡し、`get_product_detail` で
    詳細を取得させて並べ替える。S3 の基本予算には含めない（§10）。
- 同一候補集合・同一テキスト条件で参照ベースラインも測る。

### 5.2 B. EC-CUBE エンドツーエンド検索（製品評価用）

- 固定カタログ（S3 なら 100 クエリの候補商品の和集合、S2 なら 5 クエリ分）を EC-CUBE に
  投入し、**元の日本語クエリだけ**を渡す。
- 3 方式: `ec-cube-standard`（`search_products` を LLM なしで呼ぶ）/ `mcp+llm` /
  `chat+llm`。モデル・出力件数 K を揃え、順位付き `product_id` を集める。
- 成績は Track A と混ぜない。カタログ内の未注釈商品を一律 I と見なさず、`unjudged_rate` を
  常に併記する。
- 2 件目以降の page は既定では追わない（`search_products` の既定件数に合わせ、K を固定）。

### 5.3 ESCI → EC-CUBE のマッピング

| ESCI | EC-CUBE | 備考 |
| --- | --- | --- |
| `product_title` | `Product.name` | |
| `product_description` + `product_bullet_point` | `Product.description_detail` | 箇条書きはそのまま |
| `product_description`（先頭 120 字） | `Product.description_list` | |
| `product_brand` / `product_color` | `description_detail` の末尾行に `ブランド: ...` / `色: ...` | 専用列が無いため |
| `product_id` | `ProductClass.code = ESCI-JP-<product_id>` | 対応表は `manifest.json` の `product_map` |
| （無し） | `price = 1000`（固定の架空値） | 採点・推薦条件から除外。`synthetic` と明示 |
| （無し） | `stock = 100`, `stock_unlimited = true` | 同上 |
| （無し） | `search_word` | 空。**ラベル・query_id・採点用語を入れない** |

- query_id / 正解ラベル / 評価用コードは検索ワード・商品説明・タグ・AI プロンプトに
  埋め込まない（プロンプトには**商品コードとタイトル等の商品属性だけ**）。
- 候補順は EC-CUBE の並び（product id 昇順）と無関係に prompt 内で固定シャッフルする。

---

## 6. 段階と承認ゲート

| 段階 | 内容 | 規模 | LLM 費用 | 承認 |
| --- | --- | --- | --- | --- |
| S1 | データ取得・検証・採点器・フィクスチャ・ベースライン・単体テスト | — | $0 | 不要（実施済み） |
| S2 | 開発用スモーク（train の別クエリ 5 件 × 各 1 回） | 5 件 | 約 $0.1〜$0.5 | 不要（指示に含まれる） |
| S3 | パイロット（test から seed=300 で固定抽出 100 クエリ × 3 試行） | 100 × 3 | 約 $46（上限 $75） | **要承認**（§10） |
| S4 | 拡張実験（日本語 test 全 3,123 クエリ × 3 試行） | 3,123 × 3 | 約 $1,420（上限 $2,100） | **別途要承認** |
| S5 | Task 2 / 3（関連性分類・代替商品識別） | — | — | 別計画 |

- S3 の抽出: `sorted(query_id)` を母集団に `random.Random(300).shuffle` して先頭 100 件、
  結果を query_id 昇順で manifest に固定する（`dataset.select_queries`）。
  スモークでテストセットを調整しない。
- 製品コードの修正（`Service/` 等）が必要になったら着手前に影響と代替案を報告する。
  本計画では**製品コードは変更しない**（MCP / Web チャットの既存ツールだけで測る）。

---

## 7. BDD タスク分解

各タスクは「振る舞い（入力 → 期待応答）」で切る。`Txx` は実装・テストの単位。

### T01 上流データの取得と検証（`esci/download.py`）
- 振る舞い: 固定 commit の 3 ファイルを取得し、サイズと SHA-256 を検証して `manifest` に記録する。
- 正常系: 既に正しいファイルがあれば再ダウンロードしない（`--force` で取り直す）。
- 異常系: ハッシュ不一致・サイズ不一致 → 明確なメッセージで非ゼロ終了、壊れたファイルを残さない。
- エッジ: ネットワーク失敗の再試行（3 回）。空ファイル。
- データ例: examples `sha256=4a735b69…` 51286808 bytes、products `sha256=25124442…`
  1108857465 bytes、sources 1682802 bytes。
- 受け入れ: `make bench-esci-data` が冪等、`bench/.esci-data/raw/` に 3 ファイル、
  `bench/.esci-data/download-manifest.json` に sha256 が並ぶ。

### T02 スプリット固定と検証（`esci/dataset.py`）
- 振る舞い: `(locale=jp, small_version=1, split=test)` の examples と products を
  `(product_locale, product_id)` で結合し、query ごとの候補集合を作る。
- 正常系: jp/test は 3,123 クエリ / 88,789 判断と一致（manifest に件数を記録）。
- 異常系: ラベルが {E,S,C,I} 以外 → エラー。必須列欠落 → エラー。
- エッジ: `(query_id, product_id)` 重複は最初の 1 件を採用し件数を記録。商品行が無い
  候補は候補に残し `missing_product` を記録（件数 0 を期待）。
- 抽出: `select_queries(queries, 100, seed=300)` はソート済み query_id のみに依存し、
  同じ入力で常に同じ 100 件。
- 候補順: `assign_candidate_order(query_id, ids, seed)` はラベルに依存せず、
  同じ入力で常に同じ順。
- データ例: 任意の query に `[p1 (E), p2 (S), p3 (I)]`、shuffle 順は seed=0 で固定。
- 受け入れ: `test_esci_dataset.py`。実データで件数一致を確認。

### T03 ID 変換（`esci/dataset.py`）
- 振る舞い: `product_id` ↔ EC-CUBE `product_code`。`ESCI-JP-<product_id>`。
- 正常系: ラウンドトリップで元の product_id。対応表を manifest に出す。
- 異常系: 空 ID・空白・255 字超 → エラー。
- エッジ: 大文字小文字を保持。prefix と衝突する ID は無い。

### T04 採点器（`esci/scoring.py`）
- 振る舞い: 順位付き ID + qrels + 方式 → 指標。
- 正常系: `esci_repo_ndcg` と `esci_challenge_ndcg` は C と S の重みが入れ替わる
  （`[E,C,S,I]` 順のランキングで値が変わる）。
- 正常系: nDCG 全体 / nDCG@10 / P@10 / R@10 / Exact@1 / 完全順位出力率 /
  未判定率 / 架空 ID 率 / 重複率。
- 異常系: 空応答・None → スコア 0 で `failure_reason` を残す。
- エッジ: 関連ゼロ → 0。欠損順位（一部のみ）。同点（与えられた順を保持）。重複 ID。
  未知 ID。
- 参照実装: `pytrec_eval_terrier`（整数スケール gain 10000/1000/100/0）と `1e-9` 以内で一致。
- データ例: qrels `{d1:E, d2:S, d3:C, d4:I}`、ランキング `[d2,d1,d3,d4]`。
- 受け入れ: `test_esci_scoring.py`。

### T05 フィクスチャ生成（`esci/fixtures.py`）
- 振る舞い: 候補商品（重複除去）→ EC-CUBE 商品 spec の配列。価格・在庫は固定の
  架空値、テキストは ESCI 由来。
- 正常系: 同一入力で同一 JSON（決定的）。
- 異常系: タイトル欠落 → 空文字でなく product_id を `name` にする等のフォールバックを
  記録。
- エッジ: 説明が空・bullet が複数行・ブランド/色が欠損。
- 不正の防止: 生成 JSON にラベル・query_id・採点用語が含まれない（テストで固定）。
- 受け入れ: `test_esci_fixtures.py`。

### T06 EC-CUBE 独立環境へのインポートと冪等性（`bench/esci/compose.yml` + `seed_esci.php.tmpl`）
- 振る舞い: ESCI 専用 compose（プロジェクト `eccube-bench-esci`、ポート 8093、
  ボリューム `esci_*`、EC-CUBE 実体 `bench/.ec-cube-esci`、スナップショット
  `/var/www/html/var/esci-baseline.db`）に商品を投入する。
- 正常系: 2 回流しても商品数・投影ハッシュが同じ（`product_code` で upsert）。
- 正常系: `search_products` で投入商品が検索でき、`get_product_detail` で詳細が取れる。
- 異常系: コンテナ未起動・未インストール → 明確なエラー。
- エッジ: 再実行で説明・価格を更新しても重複しない。
- 受け入れ: `make bench-esci-seed`（2 回）で projection ハッシュ一致を確認。

### T07 参照ベースライン（`esci/baselines.py`）
- 振る舞い: 候補集合に対し LLM なしで順位を返す。
  - `random`: `seed` と `query_id` から決定的にシャッフル。
  - `bm25-title`: タイトルのみ。
  - `bm25-full`: タイトル + 説明 + bullet + brand + color。
- 正常系: 出力は候補集合の全順列（重複・欠落なし）。
- 異常系: 候補 0 件 → 空順位（スコア 0）。
- エッジ: クエリに語が 1 つも当たらない → 入力順（候補シャッフル順）を保持。
  日本語トークン化は NFKC + 小文字化 + 文字 bigram（空白区切りも単語扱い）。
- 受け入れ: `test_esci_baselines.py`（または runner テスト内）。

### T08 回答パース（`esci/runner.py`）
- 振る舞い: LLM 応答テキストから `ESCI-JP-XXXX` を出現順に抽出し product_id 列にする。
- 正常系: コードが重複して出たら最初だけ。マークダウン装飾・日本語混在でも抽出。
- 異常系: コードが 0 件 → `parse_error`。
- エッジ: 候補に無い `ESCI-JP-…` は「架空 ID」として残し率に計上。
- 受け入れ: `test_esci_runner.py`。

### T09 ランナーと記録（`esci/runner.py`）
- 振る舞い: manifest.json / records.jsonl / summary.csv / summary.md を 1 ディレクトリに出す。
- 正常系: 記録項目 `query_id`, `trial`, `surface`, `model`, `ground_truth`（評価器側のみ）,
  `ranked_product_ids`, 指標, `tool_calls`, `tokens`, `cost_usd`, `duration_ms`, `failure_reason`。
- 正常系: 試行ごとに候補順は同じ（seed 固定）。
- 異常系: 途中で失敗しても 1 レコード残して次へ（失敗は `failure_reason`）。
- エッジ: `--trials` 増加時のキー (`query_id`, `trial`, `surface`, `model`) 上書き。
- 受け入れ: `test_esci_runner.py`（スタブ LLM、費用 0）。

### T10 面 A（ESCI 候補ランキング）
- 振る舞い: `llm:candidates` は `title-only` / `title+full` の 2 条件、モデル・温度・
  最大トークン・上限は CLI で変更可。
- プロンプト: クエリ + 候補（固定シャッフル順のコードとテキスト）。**ラベルを含めない**。
- 正常系: 応答から順位を取り、指標を計算。
- 異常系: API エラー・タイムアウト・上限到達 → 0 点 + `failure_reason`。
- 受け入れ: スタブでのテスト + S2 実測。

### T11 面 B（EC-CUBE エンドツーエンド検索）
- 振る舞い: `ec-cube-standard`（MCP `search_products` を LLM なしで実行）、`mcp+llm`、
  `chat+llm`（`ChatClient`）。
- 正常系: 返った商品 URL/コードを `product_id` に戻して順位付きリストを作る。
- 異常系: MCP 認証失敗・チャット API 4xx/5xx → `failure_reason`、テストはスキップ。
- エッジ: 検索結果 0 件、K 未満、未注釈商品（`unjudged_rate`）。
- 受け入れ: スタブ + コンテナ結合（起動時のみ）。

### T12 集計・レポート（`runner.py report`）
- 振る舞い: `records.jsonl` → `summary.csv` / `summary.md`。面 × モデル × 方式で
  全クエリ分母（失敗=0）と完了のみを並べる。
- 正常系: 行数・分母・件数が記録と一致。
- エッジ: 空 records → 空表（クラッシュしない）。

### T13 既存 τ-bench の退行なし
- 振る舞い: `uv run --project bench pytest bench/tests -q` が緑（既存 + ESCI）。
- 既存 `bench/eccube_tau2/` と `bench/eccube/` の仕様・結果は変えない
  （`bench/scripts/up.sh` は環境変数オーバーライドの追加のみで既定値不変）。

### T14 ドキュメントと Make ターゲット
- `Documents/ESCI_BENCH_PLAN.md`（本書）、`Documents/ESCI_BENCH_RESULTS.md`、
  `bench/esci/README.md`、`bench/README.md` への追記、`Makefile`: `bench-esci-data` /
  `bench-esci-seed` / `bench-esci-run` / `bench-esci-report`。

### T15 S2 スモークと S3 ゲート
- 振る舞い: train の別クエリ 5 件 × 各 1 回。採点の正しさ・再現性・モデル適用を確認。
- 正常系: Track A（candidates, baselines）、Track B（standard, mcp+llm, chat+llm）が
  それぞれ記録を残す。
- 失敗時: 失敗理由を残し「未計測」と明記（捏造しない）。
- 完了後: S3 費用上限を提示して承認依頼。**S3 は承認まで実行しない**。

---

## 8. モジュール構成とコマンド

```text
bench/esci/
  __init__.py
  README.md          # 手順・コマンド・制約・出力仕様
  NOTICE             # 上流の帰属と改変内容（Apache-2.0）
  download.py        # 固定 commit の取得・ハッシュ検証・manifest
  dataset.py         # 読み込み・スプリット固定・抽出・ID 変換・候補順
  scoring.py         # 2 方式の nDCG と補助指標・失敗処理
  baselines.py       # random / BM25（title, full）
  fixtures.py        # ESCI → EC-CUBE fixture JSON + インポート/スナップショット
  runner.py          # 面・試行・manifest/records/summary・report
  compose.yml        # ESCI 専用 EC-CUBE（8093、esci_* ボリューム、.ec-cube-esci）
  fixtures/seed_esci.php.tmpl
  scripts/up.sh      # ESCI 専用スタック起動（既存 up.sh を環境変数で流用）
bench/tests/
  test_esci_dataset.py
  test_esci_scoring.py
  test_esci_fixtures.py
  test_esci_runner.py
  test_esci_baselines.py
```

Make ターゲット（新規）:

| ターゲット | 実体 |
| --- | --- |
| `make bench-esci-data` | `uv run --project bench python -m esci.download` |
| `make bench-esci-seed` | `ESCI_QUERY_IDS=...` 相当を fixture JSON 化してコンテナへ投入 + スナップショット |
| `make bench-esci-run` | `uv run --project bench python -m esci.runner run ...`（面・モデル・試行・seed を引数で渡す） |
| `make bench-esci-report` | `uv run --project bench python -m esci.runner report --run-dir ...` |

既存ターゲット（`bench-up` など）は変更しない。

---

## 9. 出力スキーマ

`bench/.esci-data/runs/<run-id>/`（gitignore）:

- `manifest.json`: `upstream_commit`, `files[{name,sha256,size,source}]`, `locale`,
  `small_version`, `split`, `seed`, `query_ids`, `candidate_sets{query_id: [product_id...]}`
  （シャッフル済みの提示順）, `schemes`（重み定義）, `run`（面・モデル・試行・温度・
  上限・ツール上限）, `product_map`（product_id → product_code）, `synthetic`（価格・在庫）,
  `schema_version`。
- `records.jsonl`: 1 行 = 1 `query_id` × `surface` × `model` × `trial`。
  項目: `query_id`, `trial`, `surface`, `model`, `track`（A/B）, `condition`
  （`title-only` 等）, `ground_truth`（`{product_id: label}`、評価器側のみ）,
  `ranked_product_ids`, `ranked_product_codes`, `metrics`（両方式の nDCG と補助指標）,
  `complete_ranking`, `unjudged_rate`, `fabricated_id_rate`, `duplicate_id_rate`,
  `tool_calls`, `tool_call_names`, `tokens{input,output}`, `cost_usd`, `duration_ms`,
  `failure_reason`, `raw_log_path`（ローカルのみ）。
- `summary.csv` / `summary.md`: `track, surface, model, condition` × 指標
  （全クエリ分母 = 失敗 0 を含む、完了のみ、件数、失敗件数）。
- 生ログ: `raw/`（ローカルのみ、Git に入れない）。

---

## 10. API 費用の見積り（S2 / S3 / S4）

単価は 2026-12 時点の公開単価の想定（per 1M tokens）: `openai/gpt-4o` $2.50 / $10、
`anthropic/claude-sonnet-5` $3 / $15、`gemini/gemini-3.6-flash` $0.30 / $2.50。
**実測が出たら `Documents/ESCI_BENCH_RESULTS.md` で置き換える。**

### S2 実測との照合（2026-12-31）

上の見積りは S2 実行前に置いたもの。実測は `Documents/ESCI_BENCH_RESULTS.md` §2.3:

| 面 | 実測 1 クエリ（5 クエリ計から算出） |
| --- | ---: |
| A `llm-candidates` title-only `openai/gpt-4o` | $0.0064（見積り $0.0103 より小さい） |
| A title-only `anthropic/claude-sonnet-5` | $0.0176（見積り $0.0141 より大きい） |
| A title-only `gemini/gemini-3.6-flash` | $0.0090（出力トークンが想定より多い） |
| A title+full `openai/gpt-4o` | $0.0138 |
| B `mcp+llm` `openai/gpt-4o` | $0.0040（ツール 1 呼び出し。上振れ余地あり） |
| B `chat+llm` `openai/gpt-4o`（PHP ログから算出） | $0.0080 |

S3 の推奨構成（§10 の表の太字）は実測ベースで **約 $27〜$50**（上限 $75 を申請）。

### 前提（トークン数）

- Track A `llm:candidates`（title-only）: 候補平均 28.4 件、1 候補あたりコード+タイトル
  ≈ 35 tokens、指示 ≈ 250 → 入力 ≈ 1,700、出力 ≈ 600。
- Track A `title+description`: 候補あたり +120 tokens → 入力 ≈ 5,100、出力 ≈ 600。
- Track B `mcp+llm`: τ-bench の MCP 実測 1 エピソード単価（$0.0293 / $0.0664 / $0.0200）を
  基準に、ESCI は 1〜3 ツール呼び出しなので 0.6 倍（$0.018 / $0.040 / $0.012）。
- Track B `chat+llm`: S-08 のチャット 1 エピソードの実測トークン（ログ）から計算
  （gpt-4o ≈ $0.014、claude ≈ $0.038、gemini ≈ $0.003）。
- Track B `ec-cube-standard` と参照ベースライン: **$0**（LLM なし）。

### S2 スモーク（5 クエリ × 1 試行）

| 面 | モデル | 概算 |
| --- | --- | ---: |
| A `llm:candidates` title-only | 1 モデル | 約 $0.05 |
| A `llm:candidates` title+full | 1 モデル | 約 $0.08 |
| B `ec-cube-standard` | — | $0 |
| B `mcp+llm` | 1 モデル | 約 $0.10〜$0.20 |
| B `chat+llm` | 1 モデル | 約 $0.05〜$0.15 |
| 基線（random/BM25） | — | $0 |
| **合計** | | **約 $0.3〜$0.5** |

### S3 パイロット（100 クエリ × 3 試行 = 1 面・1 モデルあたり 300 エピソード）

| トラック / 面 | モデル数 | エピソード | 1 エピソード概算 | 概算合計 |
| --- | ---: | ---: | ---: | ---: |
| A `llm:candidates` title-only | 3 | 900 | $0.0019〜$0.0141 | **約 $8** |
| A `llm:candidates` title+full | 1（参考） | 300 | $0.004〜$0.035 | 約 $5 |
| A 基線（random / BM25 × 2 条件） | — | 1,200 | $0 | $0 |
| B `ec-cube-standard`（LLM なし） | — | 300 | $0 | $0 |
| B `mcp+llm` | 3 | 900 | $0.012〜$0.040 | **約 $21** |
| B `chat+llm` | 3 | 900 | $0.003〜$0.038 | **約 $17** |
| A `mcp:candidates`（任意、候補詳細取得） | 3 | 900 | $0.02〜$0.21 | 約 $120（**非推奨**） |
| **推奨構成の合計** | | 3,900 | | **約 $46（上限 $75）** |

- 推奨: 上の表の太字（A title-only 3 モデル、B 3 方式 3 モデル、基線）で
  **$50 を上限**に設定する。`title+full` の 1 モデルと A `mcp:candidates` は
  追加承認が得られた場合のみ。
- 所要時間の目安: LLM エピソード 2,700 件、平均 5〜15 秒、並列 4 → **1〜2.5 時間**。

### S4 拡張実験（3,123 クエリ × 3 試行 = 9,369 エピソード / 面 / モデル）

| 面 | 概算（3 モデル） |
| --- | ---: |
| A `llm:candidates` title-only | 約 $250 |
| B `mcp+llm` | 約 $656 |
| B `chat+llm` | 約 $515 |
| **合計** | **約 $1,420（上限 $2,100）** |

- 所要時間: 並列 4 で 2〜3 日。**別途承認**。

---

## 11. 工数

| 段階 | 作業 | 工数 |
| --- | --- | --- |
| S1 | 調査・計画書 | 0.25 日 |
| S1 | download / dataset / scoring 実装 + テスト | 0.75 日 |
| S1 | fixtures / compose / シード / 冪等性確認 | 0.5 日 |
| S1 | baselines / runner / テスト | 0.75 日 |
| S1 | 実データ検証（件数一致・trec_eval 一致） | 0.25 日 |
| S2 | スモーク実行と記録 | 0.25 日 |
| S3 | 実行と集計（承認後） | 0.5 日 |
| S4 | 実行と集計（承認後） | 1 日 |
| 計（S1〜S2） | | **約 2.75 日** |

---

## 12. リスク・未解決事項・判断待ち

### 判断待ち（親の承認）

1. **S3 の費用上限**（§10）: 推奨 $50、上限 $75。追加の `title+full` / `mcp:candidates` を
   含めるかは別途判断。
2. **S4 の費用**（約 $1,420、上限 $2,100）: 別途承認。
3. **製品コードの修正**: 現時点で不要の見込み。必要になったら着手前に報告する。

### 未解決・上流の不明点

- **nDCG 重みの不一致**: 上流の 2 方式を別々に実装し、出力で明示する（どちらも出す）。
  どちらを「公式」とするかは上流に決着が無いため、比較する外部スコアと同じ方式で
  合わせる。公開 README の 0.83 と直接比較しない。
- **未判定率の定義**: Track B のみ意味を持つ（カタログ内で ESCI 注釈が無い商品を返した率）。
  本実装では「返した ID のうち qrels に無い割合」と定義し、aggregate はクエリ平均。
  Track A は候補集合 = 注釈済みなので常に 0 を期待（0 でなければ警告）。
- **Precision/Recall の関連定義**: Exact のみを既定にした。S/C を関連に含める定義は
  `relevant_labels` で変更可能。比較時は設定を明記する。
- **日本語トークン化**: BM25 の参照ベースラインは文字 bigram（NFKC・小文字化）で、
  形態素解析は使わない。外部の BM25 実装（Lucene 等）とは数値がずれるため、
  ベースラインは同一実装・同一トークン化で比較する。
- **上流の偏差**: 115 文書は 1 クエリあたり最大 40 候補（README の説明）だが、実際の
  日本語 test は平均 28.43。極端に候補が多い/少ないクエリは実測で確認する。
- **API キー**: `bench/.env`（gitignore）は分離 worktree に無い。LLM 実行時に
  `bench/scripts/env.sh` または環境変数で渡す。キーが無い面は「未計測」と記録する。

---

## 13. Plan Architect 観点のレビュー（自己レビュー）

本環境に `/plan-architect` スキルが無いため、次の観点で自己レビューし、指摘を計画へ反映した。

| 観点 | 指摘 | 反映 |
| --- | --- | --- |
| 既存 τ-bench への非干渉 | `bench/eccube/` の一部（`scripts/up.sh`）を触る可能性 | 変更は環境変数オーバーライドの追加のみ、既定値は不変。ESCI は専用 compose / プロジェクト / ポート / ボリューム / スナップショットに分離 |
| 既存 fixture との衝突 | product_code が既存 `BENCH-*` と混ざる | `ESCI-JP-*` に限定し、fixture JSON も別ファイル。ESCI 専用 DB・別プロジェクトなので既存環境の投影は変わらない |
| テストの決定性 | 候補シャッフル・抽出・random ベースライン | すべて query_id と seed から決定的。テストで 2 回実行の一致を固定 |
| 採点の忠実性 | 重みの不一致・エッジケース | 2 方式を別名で実装し、`pytrec_eval_terrier` との一致テスト（整数スケール）を入れる |
| 失敗の透明性 | 黙って除外していないか | 失敗は 0 点として全クエリ分母に含め、`failure_reason` と完了のみの値を併記 |
| ラベル漏洩 | プロンプト・検索ワードにラベルが入らないか | fixture と prompt の生成物に対する否定テストを入れる |
| ライセンス | GPL 製品コードへ Apache コード混入 | 上流コードはコピーせず、仕様から独立実装。`bench/esci/NOTICE` に帰属・改変を記録。データは Git に入れない |
| 再現性 | 第三者が同じ条件で再実行できるか | 固定 commit・SHA-256・クエリ ID・候補集合・重み・設定を manifest に保存し、README のコマンドだけで再生成 |

---

## 14. 変更ファイル（予定）

- 新規: `bench/esci/*`, `bench/esci/fixtures/*`, `bench/esci/scripts/*`,
  `bench/tests/test_esci_*.py`, `Documents/ESCI_BENCH_PLAN.md`,
  `Documents/ESCI_BENCH_RESULTS.md`
- 変更: `Makefile`（ESCI ターゲット追加）、`bench/README.md`（ESCI 節追加）、
  `bench/.gitignore` 相当 → ルート `.gitignore`（`bench/.esci-data/`、`bench/.ec-cube-esci/`）、
  `bench/pyproject.toml` + `bench/uv.lock`（`pyarrow`、dev に `pytrec-eval-terrier`）、
  `bench/scripts/up.sh`（環境変数オーバーライド 2 行、既定値不変）

---

## 15. 実施結果の追記（S3 / S4、2026-12-31）

計画からの主な差分と確定値。詳細は [ESCI_BENCH_RESULTS.md](ESCI_BENCH_RESULTS.md) §3–§5。

### 15.1 計画からの差分

| 項目 | 計画 | 実施 |
| --- | --- | --- |
| 承認モデル | 複数モデル比較の想定 | **`openai/gpt-6-luna` 1 本**（親の承認。料金 入力 $0.10 / 出力 $0.50 per 1M） |
| チャット面のモデル | `chat_config.py` 相当で切替 | 製品 `Resource/config/ai_models.json` は変えず、bench 用 `ai_models.esci.json` を PluginData に置く。ランナーが Config 行を更新して検証 |
| 製品コード変更 | 原則なし | **最小修正 1 件**: `OpenAiAgent` の gpt-6 系 `max_completion_tokens` と tools 併用時 `reasoning_effort_with_tools`（`none`）対応 + `AiAgentFactory` から `AiModelRegistry` を渡す（PHPUnit 20 件で固定） |
| DB | SQLite（τ-bench 共用の compose） | ESCI だけ **PostgreSQL 17**。SQLite は並列時に `database is locked` で Track B を並列化できない（実測） |
| 温度 0.0 | 全面で統一 | gpt-6 は 0.0 を拒否するため**送らない**（manifest に要求値と適用値を記録） |
| 出力上限 | 既定 1200 | 1600（400 では候補 40 件のコード列が切れた） |
| 並列 | 逐次 → 並列 4 を想定 | Track A 16 / MCP 12（540/分ペーシング）/ chat 16 の 3 プロセス並列 |
| 予算 | S3 $5 / S4 $75 | 実費 **S3 $0.75 / S4 $25.57**（合計 $26.3） |

### 15.2 確定した結果（全クエリ分母、失敗 0 点、S4 = test 3,123 × 3）

| track | 面 | ESCI repo nDCG | ESCI challenge nDCG | 費用 |
| --- | --- | ---: | ---: | ---: |
| A | random | 0.7468 | 0.7707 | $0 |
| A | bm25-title | 0.8441 | 0.8574 | $0 |
| A | bm25-full | 0.8420 | 0.8549 | $0 |
| A | `llm-candidates` title-only | **0.8949** | **0.9053** | $3.18 |
| A | `llm-candidates` title+full | 0.8884 | 0.8986 | $7.71 |
| B | `ec-cube-standard` | 0.0963 | 0.0926 | $0 |
| B | `mcp+llm` | 0.3208 | 0.3098 | $7.08 |
| B | `chat+llm` | 0.2066 | 0.2002 | $7.59 |

- S3（100 クエリ）でも同じ順位（A: llm > bm25 > random、B: mcp+llm > chat+llm > ec-cube-standard）。
- S4 の失敗率: `llm-candidates` 0% / `ec-cube-standard` 0.36% / `mcp+llm` 12.9% /
  `chat+llm` 20.8%（大半はモデルの `empty_ranking`。API 障害は 0）。
- 教訓: 製品の MCP レート制限（600/分/IP・120/分/会員）は変えず、ベンチ側で会員 12 名 +
  540/分ペーシングで回避。EC-CUBE は `ESCI_APP_ENV=prod` で 1 リクエスト 0.8 秒 → 0.02〜0.1 秒。
