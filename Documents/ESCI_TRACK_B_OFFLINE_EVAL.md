# ESCI Track B（EC-CUBE 商品検索）オフライン評価 — WIP

> **状態: 途中経過（一時停止により保存）**。100 クエリでのプロトタイプ実行と S4 検算の
> 一部は完了。全 3,123 クエリの確定実行・結果表の最終化・T6b 実装スペック・単体テストは
> 未完了（末尾「残作業」参照）。既存の `Documents/ESCI_TRACK_B_ANALYSIS.md` は未変更。

実施日: 2026-12-31 / ブランチ: `feature/bench-offline-eval`（`origin/main` = `f6bc537` から作成）
データ: 別 worktree の `bench/.esci-data`（読み取り専用、`ESCI_DATA_DIR` で参照）
スクリプト（WIP）: [`bench/esci/scripts/offline_search_eval.py`](../bench/esci/scripts/offline_search_eval.py)

## 1. ここまでで確認できたこと

### 1.1 データとカタログの復元

- `dataset.build_dataset("test")` で test split（jp / small_version=1）: 3,123 クエリ /
  88,789 判断 / ユニーク商品 79,957。既存の `cache/products_jp.parquet` と
  `raw/` だけで読める（データディレクトリへの書き込みなし）。読み込みは約 2.8 秒。
- カタログは `fixtures.py` と同じ規則で復元: 候補和集合 79,957 件、`name=title[:255]`、
  `search_word=""`、`product_code=ESCI-JP-<product_id>`。
- 採点は既存の `scoring.score_query(..., candidate_ids=catalog_ids)`（全 79,957 件を
  候補に持ち、0 件は 0 点、全クエリ分母）。

### 1.2 S4 実測の標準検索との検算（途中）

S4 `ec-cube-standard`（`bench/.esci-data/runs/s4-luna/records.jsonl`、9,369 レコード）
との比較:

| 指標 | S4 実測 | オフライン再現 |
| --- | ---: | ---: |
| 全クエリ平均 `esci_repo_ndcg`（失敗 0 点込み） | **0.096339** | 0.096872（product_id 降順のみ） |
| 成功レコード平均 | 0.096690 | — |
| 0 件率（成功レコード） | 72.40%（6,759 / 9,335） | 72.398%（2,261 / 3,123） |
| 100 クエリ（`select_queries(...,100,seed=300)`）平均 | **0.105741** | 0.117038（product_id 降順のみ） |

- **重要**: T3 の見込み値の起点 `0.1057` は S4 実測の 100 クエリ部分平均（0.105741）と一致する。
  一方、単純な product_id 降順の再現は 100 クエリで 0.117038（全 3,123 では 0.096872）で、
  クエリごとの結果リストが全 3,122 クエリ中 55 件で S4 とずれる（一致 3,067 / 3,122 = 98.2%）。
- ずれの原因は **S4 カタログの投入履歴**: S3 の 100 クエリ用 fixture（2,949 商品）を先に投入し、
  その後 S4 の全クエリ fixture（79,957 商品）を upsert したため、既存 2,949 商品の `id` が
  新規商品より小さい（`fixtures/test-seed300-n100.json` と `test-seed300-n3123.json` の
  重複 2,949 件で確認）。その順（先に n100、次に残りを product_id 昇順）で並べた
  `ORDER BY id DESC` を再現すると、一致は **3,100 / 3,122（99.3%）** まで上がった。
  残る 22 件のずれは個別の `update_date` 差などが候補（未確定）。
- 結論: 標準検索の再現は「全クエリで 99% 以上の完全一致」まで到達。残りの差は
  カタログ投入順・更新日時の差であり、検索仕様（LIKE の対象・順序）の差ではない。

### 1.3 100 クエリでの方式比較（プロトタイプ、`top_k` 別）

`dataset.select_queries(..., 100, seed=300)` の 100 クエリ・全 79,957 カタログ・
`esci_repo_ndcg`（全件分母、0 件は 0 点）。

| 方式 | top10 | top20 | top50 | 0 件率 (top10) |
| --- | ---: | ---: | ---: | ---: |
| `standard_like`（現行 EC-CUBE、任意順） | 0.1170 | 0.1228 | 0.1296 | 0.72 |
| `norm_whole_arb`（NFKC＋小文字、全体 LIKE） | 0.1375 | 0.1426 | 0.1501 | 0.68 |
| `norm_whole_bm25` | 0.1460 | 0.1505 | 0.1556 | 0.68 |
| `tok_ws_and_arb`（空白分割 AND） | 0.2237 | 0.2459 | 0.2611 | 0.48 |
| `tok_ws_and_bm25` | 0.2397 | 0.2606 | 0.2732 | 0.48 |
| `tok_ws_andor_bm25`（AND→OR） | 0.3033 | 0.3413 | 0.3736 | 0.22 |
| `tok_script_and_arb`（スクリプト境界 AND） | 0.2553 | 0.2800 | 0.2973 | 0.41 |
| `tok_script_and_light`（軽量スコア） | 0.2541 | 0.2791 | 0.2964 | 0.41 |
| `tok_script_and_bm25` | 0.2714 | 0.2959 | 0.3103 | 0.41 |
| `tok_script_andor_arb` | 0.2553 | 0.2832 | 0.3035 | 0.06 |
| `tok_script_andor_light` | 0.3133 | 0.3534 | 0.3870 | 0.06 |
| `tok_script_andor_bm25` | 0.3626 | **0.4035** | 0.4430 | 0.06 |
| `tok_script_andor_bm25_kana`（カナ→ひらがな） | 0.3754 | 0.4248 | 0.4633 | 0.05 |

T3 の 100 クエリ見込み値との比較:

- `0.1057` = S4 実測の 100 クエリ部分平均（1.2 参照。T3 のオフライン再現値ではない）。
- `0.2395`（正規化 AND＋BM25）は、本プロトタイプの `tok_ws_and_bm25` top10 = **0.2397**
  とほぼ一致（T3 の「正規化 AND」は空白分割 AND＋BM25 top10 と解釈できる）。
- `0.3873`（script 分割 AND→OR＋BM25, top20）は、本プロトタイプの
  `tok_script_andor_bm25` top20 = 0.4035。分割規則を「ひらがな＋カタカナを 1 スクリプト」に
  まとめると 0.3833（top20）まで近づくが、完全一致は未再現（T3 の分割正規表現・
  タイブレーク・原子一覧の詳細が未文書のため）。

## 2. 未完了（残作業）

1. `bench/esci/scripts/offline_search_eval.py` の完成（CLI・出力形式・variant の整理、
   上記プロトタイプを移植済みだが未実行・未検証）。
2. 全 3,123 クエリの実行と結果の確定（top_k=10/20/50、分布・中央値・0 件率・E 含有率を
   含む比較表）。1 時間以内に収まるようベクトル化済みの見込みだが全件は未測定。
3. 検算の最終化: S4 実測（0.0963 / 0 件率 72.4%）との比較、100 クエリの T3 値との差異理由の
   整理（投入順・分割規則の未確定点）。
4. 推奨方式 1〜2 案の確定と T6b 実装スペック（正規化規則・語分割・AND→OR・順位付けの
   2 段階案と候補上限・タイブレーク・互換性・インデックス・速度見込み・リスク・限界）。
5. `bench/tests/test_esci_offline_eval.py`（実データ不要の単体テスト: 正規化・分割・
   軽量スコア・BM25 の baselines 一致など）。
6. `uv run --project bench pytest bench/tests -o addopts="" -q -rs` で既存 221 passed /
   12 skipped を壊さないことの確認。

## 3. 実行したコマンド（参考）

- 作業ブランチ: `git fetch origin && git switch -c feature/bench-offline-eval origin/main`
- プロトタイプ実行（作業用の scratch スクリプト、`ESCI_DATA_DIR` は別 worktree の
  `bench/.esci-data` を読み取り専用で指定）:
  - `dataset.build_dataset("test")` → 3,123 クエリ / 79,957 商品
  - S4 `ec-cube-standard` 9,369 レコードとの比較、100 クエリでの方式比較（上表）
