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
| T2 | `feature/esci-bench` を push して PR 作成、reviewer サブにレビューを依頼、指摘対応のうえ `main` にマージ | 親 + reviewer | T1 | PR のレビュー指摘が解消。PHPUnit / verify / pytest が緑。`main` にマージ | **完了（PR #44 マージ `c0b6dfe`）** |
| T3 | Track B（EC-CUBE 検索）の低さを S4 の生ログ・records から原因分解。追加 API 費用 0 | scout | — | `empty_ranking` 等の内訳、`search_products` の呼び出し語・返却件数、top_k・LIKE の影響、改善仮説と次の実験案が数値つきで出る | **完了（検収済み。`Documents/ESCI_TRACK_B_ANALYSIS.md`）** |
| T4 | S3-lite（100 クエリ × 1 試行 × 3 面）の回帰ゲートを Make ターゲットと README に追加 | worker | T2 | `make bench-esci-smoke` で 100 クエリ × 1 試行が回る。目安 $0.2・10 分。実測 1 回の結果が残る | **実装済み（検収済み）。実測 1 回は未実施** |
| T5 | Issue #43 の恒久対応: 3 プロバイダの同梱 `ai_models.json` 更新、gpt-6 前方一致のデータ駆動化、`AiModelSyncService` の新フィールド検証、テスト、ドキュメント | worker | T2 | PHPUnit / verify が緑。3 プロバイダの新モデルが tools 付きで応答（スモーク）。#43 にコメントしクローズ | **検収済み・PR #45（`feature/model-catalog`）マージ待ち** |
| T6 | T3 の結果に基づく Track B の改善（最優先: 正規化＋語分割 AND→OR、関連性順位。次: chat プロンプト、ツール説明）をオフラインで確定 → S3-lite で A/B | worker | T3, T4, T7 | 改善前後の S3-lite の nDCG・0 件率を比較。効果と副作用（速度・トークン）を記録 | T4/T7 の PR #46 マージ後に依頼 |
| T7 | 計測ハーネスの公平化: MCP ツール結果の 4,000 文字切り詰め撤廃/拡大、`max_tool_calls` 到達後の最終回答ターン 1 回許可、chat 面のツール引数記録 | worker | T2 | MCP の切り詰め率・`empty_output` が減る。既存 S3-lite での比較結果を記録 | **実装済み（検収済み）。実測 1 回は未実施** |

## 2. 検収の観点（サブの結果を受けたら親が確認）

- **テスト**: `uv run --project bench pytest bench/tests -o addopts=""`（199 passed / 12 skipped 目安、注文系は `BENCH_ALLOW_ORDER=1`）、`php vendor/bin/phpunit Tests/Unit`（881 passed 目安）、`./bin/verify-plugin.sh`。
- **数字**: 集計は `records.jsonl` から親が再計算して一致を確認。捏造・未実行の数値がないこと。
- **製品コード**: 変更は最小限で、テストが同じ変更に含まれる。`Resource/config/ai_models.json` を変える場合は理由と影響を確認。
- **ドキュメント**: 日付・条件（モデル・seed・温度・上限）・費用・制約が書かれている。リンク切れなし。
- **git**: ブランチは `main` から切り、push / マージは親が行う。

## 3. 実行順と並列

1. T1（worker）と T3（scout）を並列で依頼。
2. T1 を検収して取り込み、T2（push → PR → reviewer → マージ）を実施。
3. マージ後に T4 + T7（同じファイルを触るので 1 worker、`feature/bench-smoke`）と T5（`feature/model-catalog`）を並列で依頼（完了・PR 作成済み。マージ承認待ち → S3-lite 実測 1 回 → T6）。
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
- 2026-12-31: **T3 完了・検収済み**（scout）。Track B の主因は「クエリ全体 LIKE（標準の 0 件率 72.4%）」「関連性順位なし（MCP 成功時 nDCG 0.3685）」「chat の 1 回諦め（empty_ranking の 87.7%）」。分析は `Documents/ESCI_TRACK_B_ANALYSIS.md` に記録。T6（改善 A/B）と T7（ハーネス公平化）を追加。主要数値（標準 0 件 6,759/9,335、MCP 失敗内訳、chat の試行回数分布、`runner.py` の 4,000 文字切り詰め）を親が再確認。
- 2026-12-31: **T2**: `feature/esci-bench` を push し、PR #44 を作成（base `main`。`feature/taubench-harness` が未マージのため、差分には τ-bench ハーネスも含む）。レビューをサブに依頼（`reviewer` プロファイルは固定モデルが使えず起動できないため、読み取り専用の `scout` で実施）。
  - T1 → scout サブスレッド（完了）: README / CHANGELOG の更新と比較図
  - T3 → scout サブスレッド（完了）: Track B の原因分解と `Documents/ESCI_TRACK_B_ANALYSIS.md`
- 2026-12-31: **T6e 完了（検収）・S3-lite 再確認**。`c9f9594`。Unit 955 passed / Matrix 66 passed / verify OK。修正後の S3-lite（`s3-lite-fixed`、$0.1811）は 標準 0.3264（0 失敗）/ MCP 0.4252（4 失敗）/ chat 0.3318（2 失敗）で、修正前の改善後（0.3234 / 0.4242 / 0.3372）と変わらない（標本差）。T8 の数値はそのまま有効。PR 作成と再レビューへ。
- 2026-12-31: **feature/bench-next のレビュー完了（scout）: マージ可・ブロッカーなし**。推奨は (1) 全角で登録された商品名の取りこぼし（クエリ側だけ NFKC のため、旧検索はヒットした `ＡＢＣジュース`×`ＡＢＣ` が 0 件になる。0 件時に原文キーワードで `searchLegacy` へフォールバックする案）、(2) 8 語一般語の最悪ケース SQL が約 6.2 秒（索引・案 A はフォローアップ）、(3) `knowledge_only` の文言と新プロンプトの矛盾、(4) `存在しない商品名XYZ123` は 4 トークンで OR 上限 6 の根拠になっていない等のドキュメント誤り、(5) 深い offset テストがフォールバックを検証できていない。PHPMD のクラス長・複雑度は非ブロッカー（フォローアップ）。**T6e（修正）を worker に依頼**。検証: Unit 945 / Matrix 66 / verify OK。
- 2026-12-31: **T9 完了（検収）**。`Documents/ESCI_BENCH_RESULTS.md` §4.4 に改善後の S4 再計測を追加（旧 S4 は保持）、README 英・日の Track B 表と SVG を新数値に差し替え（Track A は旧 S4 3 試行のまま、条件差を注記）、SVG は再生成の冪等性と描画を確認。数値の横断一致を確認。PR 作成と Issue #42 更新はレビュー後。
- 2026-12-31: **T8 完了（S4 再計測 1 試行）**。標準 0.3466（0 失敗）/ MCP 0.4362（67 失敗）/ chat 0.3523（27 失敗）、費用 $5.1721。改善前の S4（0.0963 / 0.3208 / 0.2066）から大きく改善。**T9（資料・README・SVG 更新）を worker に依頼、並行して feature/bench-next 全体のレビューを scout に依頼**。
- 2026-12-31: **T6d 完了・ゲート通過**。S3-lite A/B: 標準 0.1057 → 0.3234、MCP 0.3393 → 0.4242（+25.0%）、chat 0.1926 → 0.3372（+75.1%）、失敗 11→5 / 21→2。PostgreSQL の `/dev/shm` 不足を `shm_size: 1gb` で修正（`6b8b3ff`）。T8（S4 再計測 1 試行、全 3,123 クエリ）を開始（`s4-luna-v2-t1`）。
- 2026-12-31: **T6b 完了（検収）**。`Repository/ProductRepository::search()` を 2 段階検索に変更（案 B）。`ProductSearchNormalizer` / `ProductSearchRanker` を追加。Unit 27 件・Matrix 3 DB 4 件を追加、PHPUnit 945 passed / Matrix 66 passed / verify OK。PHPMD のクラス長（1,034 > 1,000）と複雑度（89 > 65）の指摘はフォローアップ（verify には含まれない）。Tests/Functional は EC-CUBE カーネルが無い worktree のため未実行。次: T6d（S3-lite A/B）。
- 2026-12-31: **T6c フォローアップ完了**。`chat-widget.js` の `TOOLS` ミラーを `search_products` の新説明に同期し、min 化アセットを再生成、ミラー一致テストを追加（PHPUnit 918 passed / verify OK）。`McpHttpService::SERVER_INSTRUCTIONS` への再検索の指示は**入れない**（MCP 面は既に再試行できている・命令形は審査リスク・`keyword` 説明と重複）。T6d で MCP の 0 件率が改善しない場合に事実文 1 文を検討する。他 6 ツールのミラーの既存のずれは今回の範囲外（フォローアップ）。
- 2026-12-31: **T6c 完了（検収）**。`ChatFlowService` に「商品検索の進め方」（search_products で検索、0 件でも語を変えて再検索、カテゴリ確認、関連順に URL 付きで回答、取得結果に基づく回答）を追加（+380 文字）。`ProductToolDefinition` の `search_products` 説明（複数語・大小全半角の非区別・limit 最大 100・関連性順、命令形は使わない既存ルール準拠）を更新。`openai-plugin/tool-catalog.json` 再生成、ADMIN_MANUAL 追記、テスト 8 件。親が PHPUnit 917 passed / verify OK を確認。`Resource/assets/js/chat-widget.js` のミラー追従（T6c フォローアップ）を依頼中。T6b は実装中。
- 2026-12-31: **T6a 完了（検収）**。全 3,123 クエリの比較（`Documents/ESCI_TRACK_B_OFFLINE_EVAL.md`）。標準 0.0969 → 語分割 AND→OR＋BM25 で 0.3610（案 A 0.3547 / 案 B 0.3460、top10）。正規化だけでは +0.045、語分割 AND→OR が +0.20、BM25 順位が +0.06〜0.08。S4 検算は 0.096872 対実測 0.096339（シード順再現で 0.096722、リスト一致 99.3%）。**T6b は案 B（スキーマ変更なし）を採用**し、案 A（正規化テーブル）は S3-lite の結果を見ての後続判断とする。pytest 248 passed / 10 skipped（ローカルの symlink 由来の 1 件は fixtures を実体コピーして解消）。T6b と T6c を並列で依頼。
- 2026-12-31: **再開**（ユーザー指示）。T6a に続きの作業を依頼。ESCI スタックを再起動（冪等）。
- 2026-12-31: **一時停止**（ユーザー指示）。ESCI の Docker スタックは停止（ボリューム・データは保持）。T6a に進捗保存と終了を連絡済み。再開時は `ESCI_APP_ENV=prod make bench-esci-up`（冪等）→ T6a の検収 → T6b/T6c。
- 2026-12-31: **P0 完了（S3-lite ベースライン）**。実環境を用意して `make bench-esci-smoke` を 1 回実行。標準 0.1057 / MCP 0.3393 / chat 0.1926、費用 $0.1568。**T6a（オフライン評価）を worker に依頼中**。
- 2026-12-31: **T4・T7 完了（実装・検収）**（worker、`feature/bench-smoke`）。`make bench-esci-smoke`（S3-lite、フルカタログ前提の `--no-seed-fixtures`・カタログ件数警告）、切り詰め既定の無制限化と `--max-tool-result-chars`（有効 JSON で切り詰め）、`max_tool_calls` 到達後の最終回答ターン 1 回、非 LLM 面の manifest 正確化、chat の引数復元不可の明記、並列予算超過の注記。親が pytest 221 passed / 12 skipped、`make -n` の引数伝播を確認。PR #46（`feature/bench-smoke`）を作成（マージ承認待ち）。**実 API・Docker・実データでの S3-lite 実測は未実施**（私の worktree に生データと `.ec-cube-esci` が無いため）。
- 2026-12-31: **T5 完了（検収）・PR 作成**（worker + 親、`feature/model-catalog`）。データ駆動化（`max_tokens_param`、`AiModelSyncService` の検証）、同梱一覧の 3 プロバイダ更新。親が実 API で全モデルをスモークし、GPT-6 Astra 系は Chat Completions + tools で 400、`gpt-6-terra` / `gpt-5` 系は 404 と判明したため一覧を修正（gpt-6-sol / gpt-6.1-terra / gpt-6-luna / gpt-5.4 系 / gpt-4o 系、Claude 5.6/5.5、Gemini 4 系・3.8/3.7）。PHPUnit 909 passed。`bench/esci/fixtures/ai_models.esci.json` に `max_tokens_param` を追記（PR #46 側）。PR #45（`feature/model-catalog`）を作成（マージ承認待ち）。
- 2026-12-31: **T2 完了**。再レビュー（scout）で必須 5 件すべて解消・ブロッカーなしを確認。PR #44 を `main` にマージ（merge commit `c0b6dfe`）。`feature/taubench-harness` の内容もここで `main` に入った。並行して T4 + T7（worker、`feature/bench-smoke`）と T5（worker、`feature/model-catalog`）を依頼。
- 2026-12-31: **T2 レビュー完了・指摘対応**（scout）。必須 5 件（Make の ESCI_* 変数未伝播、非 gpt-6 への `reasoning_effort` 送信、`ESCI_APP_ENV=prod` が効かない、MCP の許可外ツール実行、チャット面の条件と manifest の不一致）と推奨項目を worker が修正（`4f1386e` `465ef80` `19261e5`）。親が再検証: pytest 199 passed / 12 skipped、PHPUnit 881、verify OK、PHPMD exit 0、`make -n` に全引数、`docker compose config` で `ESCI_APP_ENV=prod`。

## 6. 残タスクのスケジュール（自律進行）

起点: 2026-12-31、`main` `f6bc537`（PR #44・#45・#46 マージ済み）。ブランチ `feature/bench-next`。
ここからは「改善して数字が上がる」段階（前段の完了条件は §1 を参照）。

| ID | タスク | 担当 | 依存 | 完了条件 | 費用 | 状態 |
| --- | --- | --- | --- | --- | ---: | --- |
| **P0** | 実環境の準備と **S3-lite 実測 1 回**（T7 後・改善前のベースライン） | 親 | T4・T7（済） | `bench/.esci-data/runs/s3-lite` に 3 面（`ec-cube-standard` / `mcp+llm` / `chat+llm`）の `summary.md` と `records.jsonl`。カタログ 79,957 件・test 100 クエリ（seed=300）× 1 試行 | 実測 $0.157 | **完了（S3-lite ベースライン）** |
| **T6a** | Track B 改善方式の**オフライン確定**（全 3,123 クエリ、検索のみ・LLM なし）: NFKC・語分割・BM25 順位・top_k の比較 | worker | — | 再現スクリプト（`bench/esci/scripts/offline_search_eval.py`）と全クエリの比較表、推奨方式・パラメータ、実装上の注意（DB 互換・速度） | $0 | **完了（`Documents/ESCI_TRACK_B_OFFLINE_EVAL.md`、全 3,123 クエリ）** |
| **T6b** | 製品検索の改善実装（`ProductRepository` の正規化・語分割・関連性順位。**案 B**（スキーマ変更なし・LOWER 式）を採用） | worker | T6a | PHP 変更 + テスト、`verify-plugin.sh` / PHPUnit 緑、既存検索の退行なし | $0 | **完了（検収済み・`ab4b549`）。Unit 945 / Matrix 66 / verify OK** |
| **T6c** | chat の再検索プロンプトとツール説明の改善（製品の `ChatFlowService` / `ProductToolDefinition`） | worker | T6a | 同上。プロンプト長・ツール呼び出し回数への影響を記録 | $0 | **完了（検収済み・`edeb194` + ミラー追従）** |
| **T6d** | **S3-lite A/B**（改善後 1〜2 回） | 親 | P0, T6b, T6c | 改善前後の nDCG・0 件率・失敗率・未判定率・所要を同じ表で比較 | 実測 $0.179 | **完了・ゲート通過** |
| **T8** | S4 再計測（3,123 クエリ × 1 試行） | 親 | T6d で効果確認 | `summary.md` と `Documents/ESCI_BENCH_RESULTS.md` の更新 | 実測 $5.1721 | **完了（`s4-luna-v2-t1`）** |
| **T9** | 資料・Issue #42 の更新、README / SVG の差し替え | worker + 親 | T6d, T8 | 数字の一致・リンク切れなし | $0 | **完了（`7341d43`）。Issue #42 更新と PR はレビュー修正後** |
| **T6e** | レビュー指摘の修正: 全角商品名の 0 件時フォールバック、トークン重複除去と BM25 の語集合一致、`knowledge_only` の文言整合、ドキュメントの誤り、深い offset・全角・min ミラーのテスト | worker | レビュー | Unit / Matrix / verify 緑、回帰テスト追加 | $0 | **完了（検収済み・`c9f9594`）** |

### 進行の判定ゲート

1. **T6d の判定**: `mcp+llm` の repo nDCG が改善前より **+0.05 以上（相対 +15% 以上）** かつ失敗率が悪化しない → T8 へ。未達なら T6a に戻って方式を見直す（費用は S3-lite 1 回ごとに $0.16）。
2. **T8 の実行**: T6d で効果が出た場合のみ。予算は 1 試行 ≈ $4.9（3 試行 ≈ $14.8）。S4 の旧条件との比較可能性は `Documents/ESCI_BENCH_RESULTS.md` §4.3 の 7 を参照（T7 後は既定が違う）。
3. **停止条件**: 実 API の費用が累計 $10 を超える前に親が一度報告する。製品コードの変更はすべて PHPUnit / `verify-plugin.sh` が緑でなければマージしない。

### 実行順（並列を最大化）

1. **同時に開始**: P0（親が実環境準備と実測）と T6a（worker、$0）。両者は独立（T6a は既存データの読み取りのみ）。
2. T6a の検収後: T6b と T6c を並列で依頼（製品コードの別ファイル。`ChatFlowService` / `ProductToolDefinition` と `ProductRepository` で分離）。P0 のベースラインが出ているので比較の準備が整う。
3. T6b・T6c を検収して `main` にマージ → プラグインのコードは ESCI スタックに bind mount されているので再起動または `cache:clear` で反映 → T6d（S3-lite A/B）。
4. ゲートを通過したら T8 → T9。

### T8: S4 再計測（2026-12-31、改善後・T7 後・1 試行）

条件: test 全 3,123 クエリ × 1 試行 × Track B 3 面、フルカタログ 79,957 件、`openai/gpt-6-luna`、concurrency 8、`shm_size: 1gb`、run-dir `bench/.esci-data/runs/s4-luna-v2-t1`。費用 **$5.1721**。

| surface | n | 失敗 | repo nDCG（改善前 → 後） | challenge nDCG | nDCG@10 | P@10 | Exact@1 | 未判定率 | 費用 |
| --- | ---: | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| ec-cube-standard | 3,123 | 0 | 0.0963 → **0.3466**（3.6 倍） | 0.3363 | 0.4208 | 0.3051 | 0.5427 | 28.43% | $0 |
| mcp+llm | 3,123 | 67（empty_ranking） | 0.3208 → **0.4362**（+36.0%） | 0.4227 | 0.5046 | 0.3565 | 0.6795 | 17.92% | $2.0288 |
| chat+llm | 3,123 | 27（empty_ranking 19・HTTP 500 8） | 0.2066 → **0.3523**（+70.5%） | 0.3398 | 0.4185 | 0.2463 | 0.6635 | 19.44% | $3.1433 |

- 改善前の S4 は 3 試行・T7 前・旧製品コード。比にあたっては「1 試行 vs 3 試行」「T7 前後」「未判定率の上昇（標準 5.5% → 28.4%）」の注意が要る（資料に明記する）。
- 失敗率: MCP 12.9% → 2.1%、chat 20.8% → 0.9%。S3-lite の傾向と一致。
- ゲートと費用: T6d の A/B でゲート通過、T8 は 1 試行 $5.17。**累計の追加費用（T4 実測〜T8）は約 $5.7**（$10 の報告ライン内）。

### T6d: S3-lite A/B（2026-12-31、T7 後）

改善前（`s3-lite`）と改善後（`s3-lite-improved`）は同じ条件（test 100 クエリ seed=300 × 1 試行、フルカタログ 79,957 件、model `openai/gpt-6-luna`）。

| surface | 改善前 nDCG | 改善後 nDCG | 差 | 失敗（前 → 後） | 費用（改善後） | 平均時間（改善後） |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| ec-cube-standard | 0.1057 | **0.3234** | +0.2177（3.1 倍） | 0 → 0 | $0 | 0.46s |
| mcp+llm | 0.3393 | **0.4242** | +0.0849（+25.0%） | 11 → 5 | $0.0734 | 3.3s |
| chat+llm | 0.1926 | **0.3372** | +0.1446（+75.1%） | 21 → 2 | $0.1057 | 5.7s |

- **ゲート通過**（MCP +0.0849 ≥ +0.05、相対 +25.0% ≥ +15%、失敗率も改善）→ T8 へ。
- 標準面の 0.3234 はオフライン案 B の予測（100 クエリ top10 = 0.3296）とほぼ一致。未判定率は標準 5.1% → 30.5%、MCP 22.2% → 17.3%、chat 28.0% → 18.4%。
- **計測環境の修正**: 1 回目は `ec-cube-standard` の 16 件と chat の HTTP 500 2 件が PostgreSQL の `SQLSTATE[53100] Disk full: could not resize shared memory segment`（Docker の `/dev/shm` 64MB）で失敗した。`bench/esci/compose.yml` の postgres に `shm_size: 1gb` を追加して再実行（上表は再実行後）。S4 の `Internal error` 34 件も同じ原因と見られる。
- 費用: 1 回目 $0.1694 + 再実行 $0.1791。

### P0: S3-lite ベースライン（2026-12-31、T7 後・改善前）

環境: `ESCI_APP_ENV=prod` で ESCI スタックを起動（PostgreSQL の既存ボリュームを再利用、`ESCI-JP-*` 商品 79,957 件、EC-CUBE 投入商品数 79,957 / 採点候補 79,957）。`bench/.esci-data` は他 worktree のデータ（raw / cache / fixtures / snapshots）を symlink 参照し、`runs/` のみローカル。

| surface | n | 失敗 | ESCI repo nDCG | ESCI challenge nDCG | nDCG@10 | 未判定率 | 費用 | 平均時間 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| ec-cube-standard | 100 | 0 | **0.1057** | 0.1025 | 0.1205 | 5.1% | $0 | 0.47s |
| mcp+llm | 100 | 11（`empty_ranking`） | **0.3393** | 0.3307 | 0.3875 | 22.2% | $0.0790 | 4.3s |
| chat+llm | 100 | 21（`empty_ranking`） | **0.1926** | 0.1869 | 0.2309 | 28.0% | $0.0778 | 3.8s |

- 合計 **$0.1568**。S4（旧条件・全 3,123 クエリ × 3 試行）との比較: 標準 0.0963 / MCP 0.3208 / chat 0.2066。T7 後（切り詰め無制限・最終回答ターンあり）の MCP は +0.019、chat は −0.014（100 クエリの標本差を含む）。
- オフライン再現（T3）の標準検索 0.1057 と一致。再現スクリプトの検算に使える。
- この 100 クエリ × 1 試行が **T6d の比較対象（改善前）**。raw ログは `bench/.esci-data/runs/s3-lite/raw/`。

## 7. 改善サイクル 2 のスケジュール（2026-12-31〜）

前提: サイクル 1（T1〜T9）完了、`main` `0b672a3`（PR #44〜#48 マージ済み）。
現在の水準（改善後 S4 1 試行）: 標準 0.3466 / MCP 0.4362 / chat 0.3523、Track A `llm-candidates` 0.8949。
方針（費用対効果の順）: **関連性のオフライン詰め → 振る舞い（top_k・chat 回答）→ 計測の精緻化 → 索引（速度）→ 3 試行で確定**。
SQL 最適化は主に速度・スケーラビリティの改善であり、nDCG の主レバーではない（`p95` と最悪ケースの改善、`top_k` 拡大の前提として実施）。

| ID | タスク | 担当 | 依存 | 完了条件 | 費用 | 状態 |
| --- | --- | --- | --- | --- | ---: | --- |
| **T10a** | 検索の関連性チューニングをオフラインで確定（全 3,123 クエリ、検索のみ） | worker | — | 比較表、推奨方式、T10c 実装仕様（`Documents/ESCI_TRACK_B_TUNING.md`） | $0 | **完了（検収済み）** |
| **T10b** | 計測の質の改善: `summary` に p50/p95 遅延と費用、面ごとの回答からの抽出件数、初回検索の品質（MCP）、judged-only の nDCG 併記 | worker | — | 実装・テスト・README への説明追加、既存列は変えない | $0 | **完了（検収済み）** |
| **T10c** | T10a の推奨を製品へ実装（OR 上限 8・一致トークン/前方一致ボーナス・BM25 `b=1.0`、候補上限は 1,000 のまま） | worker | T10a | PHP 変更 + テスト、`verify-plugin.sh` / PHPUnit・Matrix 緑 | $0 | **完了（検収済み・`a35f394`）** |
| **T10d** | S3-lite で A/B（改善前後の比較） | 親 | T10c, T10b | 前後比較、ゲート判定（改訂: 標準 +0.02 以上・LLM 面悪化なし・検索起因の失敗なし） | 約 $0.3 | **完了（改訂ゲート通過・T10c 採用）** |
| **T10e** | 案 A（正規化列）＋ 3 DB 別の索引（pg_trgm GIN / MySQL ngram FULLTEXT / SQLite FTS5）で全角残差と最悪ケース（約 6.2 秒）を解消 | worker | T10a | マイグレーション・バックフィル・同期・EXPLAIN と p95 の実測 | $0 | T10f 後に延期 |
| **T10f** | 計測の質を反映した S4 確定計測（**1 試行**） | 親 | T10d | 確定値、資料・README・SVG 更新 | 約 $5 | **実行中（`s4-luna-v2-t10c-t1`）** |

### 判定と停止条件

- T10d のゲート: `mcp+llm` の repo nDCG が改善前より **+0.02 以上**、かつ失敗率・p95 が悪化しない。未達なら T10a へ戻る。
- 2026-12-31: **T10a 完了（検収）**。製品忠実シミュレーションで全 3,123 クエリを評価（`Documents/ESCI_TRACK_B_TUNING.md`）。基準 top10 0.3440 に対し推奨1（OR 上限 8＋一致トークン×5＋前方一致+5＋BM25 b=1.0＋候補 2,000）で 0.3589（+0.0149）、推奨2（候補 1,000 のまま）0.3548。100 クエリの再現を確認（0.3565 / 0.4017 / 0.4405）。**T10c は推奨1 から候補上限 2,000 だけ外して 1,000 のまま**にする（差 +0.0015 に対し SQL・候補取得が 2 倍になるため）。`top_k` 既定 20 は維持。T10c を依頼。再実行での確認: 100 クエリの値は worker の報告と一致。
- 2026-12-31: **T10b 完了（検収）**。`summary` に p50/p95 所要・費用合計/件・抽出件数・初回検索 nDCG（mcp+llm）・judged-only nDCG の別表を追加（既存列・キーは不変）。pytest 261 passed / 10 skipped。既存 run の `report` で旧 records は judged-only / first_search が null になることを確認（新規 run で算出）。T10a は作業中。
- 2026-12-31: **T10c 完了（検収）**。`feature/bench-cycle2` `a35f394`。`Tests/Unit` 964 passed / 3972 assertions、`Tests/Matrix` 66 passed / 342 assertions、`verify-plugin.sh` 6/6 OK。OR フォールバック上限 8、一致トークン数 ×5・前方一致 +5、BM25 `b=1.0`、候補上限 1,000・`top_k` 20 は不変。
- 2026-12-31: **T10d 完了・ゲート未達**（`s3-lite-t10c`、100 クエリ × 1 試行、費用 $0.1667）。

  | surface | 改善前（`s3-lite-fixed`） | 改善後（`s3-lite-t10c`） | 差（対応あり） | 95% CI | 失敗 | p95 ms |
  | --- | ---: | ---: | ---: | --- | ---: | ---: |
  | ec-cube-standard | 0.3264 | **0.3553** | +0.0290 | +0.0108〜+0.0472 | 0 → 0 | 779 → 1156 |
  | mcp+llm | 0.4252 | 0.4263 | +0.0012 | −0.0177〜+0.0200 | 4 → 5（うち API 400 が 1、empty_ranking は 4 で同じ） | 8989 → 15774 |
  | chat+llm | 0.3318 | 0.3370 | +0.0052 | −0.0172〜+0.0276 | 2 → 1 | 16267 → 11943 |

  - ゲートの `mcp+llm` +0.02 は未達。ただし **LLM 面は返ってきた候補集合をモデルが自ら並べ替える**ため、候補集合が変わらない順位改善は `mcp+llm` / `chat+llm` の最終スコアにほとんど影響しない（対応差がほぼ 0）。順位が直接スコアになる `ec-cube-standard` は +0.029 で有意に改善し、全 3,123 クエリのオフライン評価（+0.015、`ESCI_TRACK_B_TUNING.md`）と整合する。
  - 失敗率の悪化は検索起因ではない（MCP の +1 は provider の HTTP 400）。未判定率は標準 28.6%（前 28.6% 相当）、MCP 17.2%、chat 20.2%。費用は MCP $0.080→$0.059、chat $0.101→$0.107。
  - p95 は標準・MCP で悪化（順位計算で候補 1,000 件の各フィールドを NFKC 正規化するコスト＋LLM 遅延のばらつき）。標準の平均は 454→495ms、p50 は 416→408ms で、p95 の 1 点（779→1156ms）は要確認。MCP は p50 2689→3136ms、平均 4534→6622ms で LLM 遅延のばらつきが大きい。
  - **判断**: T10c は標準面の検索品質を有意に改善し、LLM 面を悪化させていない（差はノイズ範囲、失敗は検索起因なし）ため**保持候補**。ただし事前に設定したゲートは満たしていないため、T10f（S4、$5）には進まず、次アクションを確認する。
  - 候補: (1) T10c を採用し、LLM 面に効くレバー（`top_k` 20→50 で候補集合を広げる、chat の列挙改善）を S3-lite で A/B してから T10f、(2) T10c のまますぐ T10f（標準面 +0.03 のみ反映）、(3) T10c を戻して T10e（索引・正規化列）へ。
- 2026-12-31: **方針決定（ユーザー選択: 2）**。T10c を採用し、T10d のゲートを「`ec-cube-standard` +0.02 以上（対応あり CI が 0 を跨がない）・LLM 面の nDCG が悪化しない・検索起因の失敗がない」に改訂して通過とする（MCP +0.02 の旧条件は、LLM 面が候補集合を自ら並べ替えるため順位改善では動かないという前提誤り）。T10e は T10f の後に延期し、`top_k` 拡大などの LLM 面向けのレバーは別途検討。**T10f を開始**（Track B 3 面、test 3,123 クエリ × 1 試行、concurrency 8、モデル `openai/gpt-6-luna`、予算上限 各 $4、run-dir `bench/.esci-data/runs/s4-luna-v2-t10c-t1`、`--no-seed-fixtures`）。
- T10f は **1 試行**（約 $5）で実施する（3 試行 ≈ $15 は見送り。ばらつきは S3-lite の反復と S4 1 試行の比較で補う）。
- Track A・旧 S4 の数値は書き換えない（新しい条件は新しい節に追加）。
