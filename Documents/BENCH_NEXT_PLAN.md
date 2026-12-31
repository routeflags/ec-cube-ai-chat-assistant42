# ベンチマーク計測を製品改善につなげる計画（ESCI S4 の後）

作成日: 2026-12-31 / 起点: `feature/esci-bench` `9aa0c85`（Issue #42 の S1〜S4 完了後） / 更新: 随時（§5）

## 0. ゴール

計測を「一発の報告」で終わらせず、製品改善の判断に使える状態にする。

| ゴール | 意味 | この計画での寄与 |
| --- | --- | --- |
| G1 計測できる | 同じ手順・同じ入力で誰でも再現できる | T4（軽い回帰ゲート）で日常的に回せるようにする |
| G2 数字が実力を表す | タスク・採点が妥当 | 完了済み（τ-bench S-09、ESCI S1〜S4） |
| G3 外部と比べられる | 公式タスク・ベースラインとの比較 | T1（README に ESCI の公式比較を載せる） |
| G4 改善につなげる | 数字から次の改善を決め、効果を測る | T3（原因分解）→ T4（ゲート）→ T6（改善） |
| G5 出荷・共有 | 製品修正と結果をレビュー・マージ・公開する | T2（PR とマージ）、T5（#43 の製品修正） |

## 1. タスク一覧（進行管理）

状態: 未着手 / 依頼中 / 検収中 / 完了 / 保留。

| ID | タスク | 担当 | 依存 | 完了条件 | 状態 |
| --- | --- | --- | --- | --- | --- |
| T1 | README（英・日）の「ベンチマーク」節を ESCI の結果中心に更新し、ESCI の比較グラフを 1 枚追加。`Documents/CHANGELOG.md` に `[Unreleased]` で ESCI と gpt-6 対応を追記 | worker | — | README に ESCI S4 の数字（Track B の 3 方式、Track A 対ベースライン）と出典・注意が載る。図が 1 枚（SVG）。ja/en で内容が一致。リンク切れなし | **完了（検収済み）** |
| T2 | `feature/esci-bench` を push して PR 作成、reviewer サブにレビューを依頼、指摘対応のうえ `main` にマージ | 親 + reviewer | T1 | PR のレビュー指摘が解消。PHPUnit / verify / pytest が緑。`main` にマージ | **レビュー依頼中（PR #44）** |
| T3 | Track B（EC-CUBE 検索）の低さを S4 の生ログ・records から原因分解。追加 API 費用 0 | scout | — | `empty_ranking` 等の内訳、`search_products` の呼び出し語・返却件数、top_k・LIKE の影響、改善仮説と次の実験案が数値つきで出る | 依頼中 |
| T4 | S3-lite（100 クエリ × 1 試行 × 3 面）の回帰ゲートを Make ターゲットと README に追加 | worker | T2 | `make bench-esci-smoke`（仮）で 100 クエリ × 1 試行が回る。目安 $0.2・10 分。実測 1 回の結果が残る | 未着手 |
| T5 | Issue #43 の恒久対応: 3 プロバイダの同梱 `ai_models.json` 更新、gpt-6 前方一致のデータ駆動化、`AiModelSyncService` の新フィールド検証、テスト、ドキュメント | worker | T2 | PHPUnit / verify が緑。3 プロバイダの新モデルが tools 付きで応答（スモーク）。#43 にコメントしクローズ | 未着手 |
| T6 | T3 の結果に基づく Track B の改善（候補: クエリ語分割検索、n-gram、top_k 拡大）を S3-lite で A/B | worker | T3, T4 | 改善前後の S3-lite の nDCG を比較。効果と副作用（速度・トークン）を記録 | T3 待ち |

## 2. 検収の観点（サブの結果を受けたら親が確認）

- **テスト**: `uv run --project bench pytest bench/tests`（179 passed / 10 skipped 目安、注文系は `BENCH_ALLOW_ORDER=1`）、`php vendor/bin/phpunit Tests/Unit`（881 passed 目安）、`./bin/verify-plugin.sh`。
- **数字**: 集計は `records.jsonl` から親が再計算して一致を確認。捏造・未実行の数値がないこと。
- **製品コード**: 変更は最小限で、テストが同じ変更に含まれる。`Resource/config/ai_models.json` を変える場合は理由と影響を確認。
- **ドキュメント**: 日付・条件（モデル・seed・温度・上限）・費用・制約が書かれている。リンク切れなし。
- **git**: ブランチは `main` から切り、push / マージは親が行う。

## 3. 実行順と並列

1. T1（worker）と T3（scout）を並列で依頼。
2. T1 を検収して取り込み、T2（push → PR → reviewer → マージ）を実施。
3. マージ後に T4（worker）と T5（worker）を並列で依頼。
4. T3 の結果が出たら T6 を起票して依頼（T5 と並列可、ファイル重複に注意）。

## 4. 費用の目安

| 項目 | 概算 |
| --- | ---: |
| T1〜T5 | $0（LLM を使わない。T4 の実測 1 回のみ ≈ $0.2） |
| T6（S3-lite 1 回） | 約 $0.2 |
| S4 再計測（必要な場合） | $25.57（2026-12-31 実測） |

## 5. 進捗ログ

- 2026-12-31: 計画作成。T1（README / CHANGELOG）を worker、T3（Track B 原因分解）を scout に依頼。
- 2026-12-31: **T1 完了・検収済み**（`b1c2768`）。README のベンチ節を ESCI 中心に再構成、`Resource/images/bench-esci.svg`（2 パネル）を追加、CHANGELOG に `[Unreleased]`。図は描画して確認、数字は `ESCI_BENCH_RESULTS.md` §4.1 と一致。T2（push → PR → reviewer → マージ）へ。
- 2026-12-31: **T2**: `feature/esci-bench` を push し、PR #44 を作成（base `main`。`feature/taubench-harness` が未マージのため、差分には τ-bench ハーネスも含む）。レビューをサブに依頼（`reviewer` プロファイルは固定モデルが使えず起動できないため、読み取り専用の `scout` で実施）。
  - T1 → [Implement ...](delta://thread/ksQQb4hqGNnFTEKJlAk5PVF3E5LOBJbLzZIBxBClAl1ht_5HwaY1YVp1XKUd)
  - T3 → [Analyze Track B ...](delta://thread/ksQQb4hqGNnFTEKJlAk5PVF3E5LOBJbL25IBxBClAl1ht_5HwaY1YVp1XKUd)
