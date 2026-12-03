# Tests

チャットのユースケース質問（13 件）を Unit レベルで固定するためのテストと、
その読み方・未カバー範囲・保留中の注文系ユースケースをまとめる。

## 1. 実行方法

```bash
# Unit テスト（DB・AI API 不要。vendor/ があれば動く）
vendor/bin/phpunit Tests/Unit

# プラグインとしての 5 チェック（composer validate / php -l / ハードコード / EA 依存 / ルート数）
make verify

# 1 コード × 3 DB（SQLite / MySQL / PostgreSQL）のマトリクス。DB 起動が必要
make test-matrix
```

`vendor/` は git 管理外。無い場合は先に `composer install --no-interaction` を実行する。
`make test-matrix` は `Tests/Matrix` を対象にし、`brew services` で MySQL / PostgreSQL を
起動する。Unit テストとは実行対象が別なので、`vendor/bin/phpunit Tests/Unit` の結果に
DB 依存の検証は含まれない。

外部 AI API・ネットワークには一切依存しない（AI 応答は Guzzle の `MockHandler` で差し替える）。

## 2. シナリオ番号 ↔ テストメソッド対応表

| # | ユースケース | テスト（`ファイル::メソッド`） |
|---|---|---|
| S1 | 商品検索（キーワード） | `ProductToolExecutorTest::testSearchProductsDispatchesKeywordToRepository` / `::testSearchProductsDefaultsLimitAndOffset` / `AiAgentToolLoopTest::testSearchToolResultReachesFinalReply` / `ChatApiControllerTest::testSuccessfulChatReturnsReplyAndToolsUsed`（※S1 行の最後の 1 件は検索実行ではなくコントローラ正常系: ログと `tools_used` の受け渡しを確認） |
| S2 | カテゴリ別の商品 | `ProductToolExecutorTest::testSearchProductsCastsCategoryIdToInt` / `::testGetCategoriesDispatchesParentId` / `::testGetCategoryProductsDispatchesWithDefaultLimit` |
| S3 | 商品詳細（規格・画像・タグ） | `ProductToolExecutorTest::testGetProductDetailPassesThroughClassesImagesTags` / `::testGetProductDetailReturnsErrorForUnknownProduct` / `AiAgentToolLoopTest::testProductDetailToolExposesClassesImagesTags` |
| S4 | 商品比較 | `AiAgentToolLoopTest::testComparisonPreservesEmptyCollectionsInToolResult`（2 商品の取り違えなし・欠損＝空配列で推測を足さない）/ `ProductToolExecutorTest::testGetProductDetailPreservesEmptyCollections`（executor の無加工契約） |
| S5 | 価格（税抜であること） | `ProductToolExecutorTest::testPriceToolsDeclareTaxExcludedPrices` / `AiAgentToolLoopTest::testToolDefinitionsSentToProviderCarryTaxExcludedNote` |
| S6 | 在庫（規格単位） | `ProductToolExecutorTest::testGetStockReturnsVariantRowsWithUnlimitedFlag` / `::testStockToolDescriptionMentionsVariantGranularity` / `AiAgentToolLoopTest::testStockToolResultListsVariants` |
| S7 | 複数ターンの文脈（履歴） | `AiAgentToolLoopTest::testHistoryIsPrependedBeforeNewMessage` |
| S8 | タグ検索 | `ProductToolExecutorTest::testGetTagsReturnsIdNameRows` / `::testSearchByTagDispatchesTagIdAndLimit` / `::testSearchByTagWithoutTagIdReturnsGuidanceInsteadOfThrowing` / `AiAgentToolLoopTest::testTagSearchToolIsCalledWithTagId` |
| S9 | ナレッジベース / FAQ | `ChatFlowScenarioTest::testKnowledgeOnlyModeWithoutKnowledgeInstructsNotToGuess` / `::testKnowledgeIsInjectedWithCategoryAndTitle` / `::testInactiveKnowledgeIsNotInjected` |
| S10 | 定型シナリオ（即答） | `ChatFlowScenarioTest::testExactScenarioMatchesOnlyExactInput` / `::testContainsScenarioMatchesSubstring` / `::testRegexScenarioMatchesPattern` / `::testHigherPriorityScenarioWins` / `::testInactiveScenarioIsIgnored` / `::testInvalidRegexIsTreatedAsNoMatch` / `::testMatchedScenarioPropagatesResponseType` / `ChatApiControllerTest::testScenarioMatchShortCircuitsProvider` |
| S11 | 曖昧な質問（AI に委譲） | `ChatFlowScenarioTest::testAmbiguousQuestionDoesNotMatchScenario`（＋ `::testKnowledgeOnlyModeWithoutKnowledgeInstructsNotToGuess` で断定禁止を補強） |
| S12 | メール返信依頼 | `ChatApiControllerTest::testEmailReplyRequestStoresHashedAddressAndNotifies` / `::testEmailReplyRequestReturns404WhenNoLogMatches` / `::testEmailReplyRequestReturns400ForInvalidEmail` / `::testEmailReplyRateLimitReturns429` / `::testEmailReplySucceedsEvenWhenMailerFails` |
| S13 | 無効・未設定・障害時の応答 | `ChatApiControllerTest::testDisabledConfigReturns403` / `::testAccessRuleBlockReturns403` / `::testMissingApiKeyReturns400` / `::testInvalidModelReturns400` / `::testSessionRateLimitReturns429` / `::testSessionRateLimitMessageIsTagged` / `::testIpRateLimitReturns429` / `::testIpRateLimitIsTwiceSessionLimit` / `::testProviderFailureReturns500AndLogsError` / `::testMissingMessageReturns400` / `::testTooLongMessageReturns400` |

### シナリオ番号に紐づかないが同じ層で固定しているテスト

| 内容 | テスト |
|---|---|
| 未知ツールは `InvalidArgumentException` | `ProductToolExecutorTest::testUnknownToolThrowsInvalidArgumentException` |
| ツール実行失敗でターンが死なない | `AiAgentToolLoopTest::testToolExecutionFailureKeepsTurnAlive` |
| 不正 `session_id` の UUID v4 再発行（'abc'） | `ChatApiControllerTest::testInvalidSessionIdIsRegenerated` |
| ハイフン無し 32 hex の正規化 | `ChatApiControllerTest::testSessionIdWithoutHyphensIsNormalized` |
| 汎用 UUID（version 1）の現行素通し挙動（不具合 E） | `ChatApiControllerTest::testGenericUuidWithWrongVersionIsAcceptedByLegacyFallback` |
| アクセスルール deny 経路（キーワード / IP / 無効行） | `ChatFlowAccessRuleTest::testNoActiveRulesAllows` / `::testDenyBlockKeywordRuleBlocks` / `::testInactiveRuleIsIgnored` / `::testIpWildcardRuleBlocks` |
| プロンプトの根拠限定指示 | `ChatFlowScenarioTest::testSystemPromptRestrictsSourcesToProductsAndKnowledge` |

### 追加したファイル

| ファイル | 件数 | 検証対象 |
|---|---|---|
| `Tests/Unit/Service/ProductToolExecutorTest.php` | 15 | ツール名→リポジトリメソッドのディスパッチ（既定値・型変換）、結果の無加工返却、空コレクションの保持、ツール定義の税抜・規格注記 |
| `Tests/Unit/Service/AiAgentToolLoopTest.php` | 8 | ツールループ（`tool_calls` → `role=tool` 再送 → 最終回答）、履歴前置、ツール失敗時の継続、空コレクションの伝搬 |
| `Tests/Unit/Service/ChatFlowScenarioTest.php` | 12 | `matchScenario`（exact / contains / regex / priority / `is_active` / 壊れた正規表現）、ナレッジ注入と knowledge_only の制約、根拠限定プロンプト |
| `Tests/Unit/Service/ChatFlowAccessRuleTest.php` | 4 | `checkAccessRules` の deny 経路（block_keyword / ip ワイルドカード / `is_active=0`） |
| `Tests/Unit/Controller/Api/ChatApiControllerTest.php` | 21 | HTTP ステータス（403 / 429 / 400 / 500 / 200）、共同作業者への引数、シナリオ即答、メール返信依頼、セッション ID 正規化 |

合計 **60 テスト**（`Tests/Unit` 全体は 241 → 301）。

`Tests/Stubs/Eccube/Controller/AbstractController.php` には Symfony 6.4 `AbstractController::json` と
同一シグネチャの `json()` を追加している（EC-CUBE 4.2 は `json()` を定義しないため、スタブは
Symfony 側に合わせる）。プロダクションコードは変更していない。

> 計画書 `Documents/plans/dev/chat-usecase-tests.md` は `/Documents/plans` が gitignore 対象のため
> **未追跡の作業記録**です。成果物の対応表は本 README を正本とします。

## 3. 未カバー・間接カバーの理由

| 対象 | 扱い | 理由 |
|---|---|---|
| S4「断言しない」という AI の語彙判断そのもの | 間接カバー | モデルの自然言語判断は呼び出し側で決定的に検証できない。ツール結果の欠損が空配列（`[]`）のまま AI に渡ること（`AiAgentToolLoopTest::testComparisonPreservesEmptyCollectionsInToolResult`）と、システムプロンプトが根拠を商品情報・ナレッジに限定していること（`ChatFlowScenarioTest::testSystemPromptRestrictsSourcesToProductsAndKnowledge`）で担保する |
| S11「AI に委譲する」ことの実挙動 | 間接カバー | 委譲=シナリオ非マッチの場合に `response` キーが無いことまでを検証する。その後の AI 応答内容はプロバイダ次第なので対象外 |
| S9 「ナレッジに無いのに断定しない」実応答 | 間接カバー | プロンプトに「該当する情報がございません」「メールにてお問い合わせ」が入ること（`ChatFlowScenarioTest::testKnowledgeOnlyModeWithoutKnowledgeInstructsNotToGuess`）と、根拠を商品情報・ナレッジに限定する指示が入ること（`ChatFlowScenarioTest::testSystemPromptRestrictsSourcesToProductsAndKnowledge`）までを検証する |
| `checkAccessRules` の deny 経路 | 一部カバー | `ChatFlowAccessRuleTest` で deny/inactive の 3 件（`testDenyBlockKeywordRuleBlocks` / `testIpWildcardRuleBlocks` / `testInactiveRuleIsIgnored`）＋ルール無し許可 1 件（`testNoActiveRulesAllows`）を固定。`action` 列（`allow`/`throttle`）は現行実装が参照しておらず、**未カバー**（不具合 A として別途報告） |
| 実 DB における SQL 方言差（`Tests/Matrix`） | 対象外 | `make test-matrix` の責務。Unit では SQLite in-memory のみ |
| `emailReplyRequest` のレート制限（1 時間 10 件） | 一部カバー | `ChatApiControllerTest::testEmailReplyRateLimitReturns429` で **session 上限**（10 件）と、上限超過時に保存も通知も行わないことを固定。**IP 単位の上限（`ChatApiController.php:344-357`）は未カバー** |
| 管理画面（ナレッジ / シナリオ / 通知の CRUD） | 対象外 | `Tests/Unit/Controller/Admin/*` の既存テストが担う |
| `Tests/Functional/Controller/Api/ChatApiControllerTest.php` との関係 | 重複しない | Functional 側は EC-CUBE フルスタック（カーネル・DB）前提で `vendor/bin/phpunit Tests/Unit` では実行されない。Unit 側は各分岐のステータスコードを固定する（分岐の優先順位そのものはテストしていない） |
| `Tests/Functional/Repository/ProductRepositoryTest.php` の `executeTool` ルーティング | 重複しない | Functional 側は実 DB で各ツールの結果形を確認する。Unit 側はリポジトリをモックし、引数・既定値・型変換と無加工返却の契約を固定する |
| `ChatFlowServiceTest::testBuildSystemPromptKnowledgeOnlyFallbackWhenEmpty` との一部重複 | 意図的 | 既存は `Connection` をモックしており、ナレッジ 0 件時のフォールバック文のみを確認している。`ChatFlowScenarioTest` 側は SQLite in-memory の実テーブルで `is_active` 絞り込みを含む SQL 経路を通し、かつメール誘導文まで確認するため、検証内容は同一でない |

## 4. 保留リスト: 注文系ユースケース（14〜19）

以下は**未実装であり、テスト対象外**。ツール（MCP）追加と、会員固有データを扱うための
OAuth 認可（`ProductToolDefinition::PUBLIC_SECURITY` を `oauth2` に変える設計）が前提になる。
今回は実装しない。

| # | ユースケース | 前提となる未実装要素 |
|---|---|---|
| 14 | 会員の注文履歴を見る | 会員認証付きの `get_orders` 相当ツール |
| 15 | 特定注文の状況を確認する | 注文 ID + 会員所有権の検証 |
| 16 | 商品をカートに入れる | 書き込み系ツール（現行 7 ツールは read-only） |
| 17 | 注文確認・注文確定 | 書き込み系ツールと CSRF 相当の保護 |
| 18 | 銀行振込の案内 | 支払方法（`dtb_payment`）参照ツール |
| 19 | 上限超過・対象外支払方法の拒否 | 与信・支払制約のルールエンジン |

実装する際は、`ProductToolDefinition` にツールを追加 → `ProductToolExecutor` にディスパッチを追加 →
本 README の対応表を更新、の順で進める。OAuth スコープは `ProductToolDefinition` のコメントに従い
ツール単位で宣言する。
