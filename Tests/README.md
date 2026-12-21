# Tests

チャットのユースケース質問（13 件）を Unit レベルで固定するためのテストと、
その読み方・未カバー範囲・保留中の注文系ユースケースをまとめる。

## 1. 実行方法

```bash
# Unit テスト（DB・AI API 不要。vendor/ があれば動く）
vendor/bin/phpunit Tests/Unit

# プラグインとしての 6 チェック（composer validate / php -l / ハードコード / EA 依存 / ルート数 / PHPCS）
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
| S10 | 定型シナリオ（即答） | `ChatFlowScenarioTest::testExactScenarioMatchesOnlyExactInput` / `::testContainsScenarioMatchesSubstring` / `::testRegexScenarioMatchesPattern` / `::testHigherPriorityScenarioWins` / `::testInactiveScenarioIsIgnored` / `::testInvalidRegexIsTreatedAsNoMatch` / `::testInvalidRegexEmitsNoPhpWarning` / `::testMatchedScenarioPropagatesResponseType` / `ChatApiControllerTest::testScenarioMatchShortCircuitsProvider` / `::testScenarioMatchReturnsScenarioResponseType` |
| S11 | 曖昧な質問（AI に委譲） | `ChatFlowScenarioTest::testAmbiguousQuestionDoesNotMatchScenario`（＋ `::testKnowledgeOnlyModeWithoutKnowledgeInstructsNotToGuess` で断定禁止を補強） |
| S12 | メール返信依頼 | `ChatApiControllerTest::testEmailReplyRequestStoresHashedAddressAndNotifies` / `::testEmailReplyRequestReturns404WhenNoLogMatches` / `::testEmailReplyRequestReturns400ForInvalidEmail` / `::testEmailReplyRateLimitReturns429` / `::testEmailReplySucceedsEvenWhenMailerFails` |
| S13 | 無効・未設定・障害時の応答 | `ChatApiControllerTest::testDisabledConfigReturns403` / `::testAccessRuleBlockReturns403` / `::testMissingApiKeyReturns400` / `::testInvalidModelReturns400` / `::testSessionRateLimitReturns429` / `::testSessionRateLimitMessageIsTagged` / `::testSessionRateLimitFailureDoesNotBreakChat` / `::testIpRateLimitReturns429` / `::testIpRateLimitIsTwiceSessionLimit` / `::testProviderFailureReturns500AndLogsError` / `::testMissingMessageReturns400` / `::testZeroStringMessageIsAccepted` / `::testTooLongMessageReturns400` |

### シナリオ番号に紐づかないが同じ層で固定しているテスト

| 内容 | テスト |
|---|---|
| 未知ツールは `InvalidArgumentException` | `ProductToolExecutorTest::testUnknownToolThrowsInvalidArgumentException` |
| ツール実行失敗でターンが死なない | `AiAgentToolLoopTest::testToolExecutionFailureKeepsTurnAlive` |
| 不正 `session_id` の UUID v4 再発行（'abc'） | `ChatApiControllerTest::testInvalidSessionIdIsRegenerated` |
| ハイフン無し 32 hex の正規化 | `ChatApiControllerTest::testSessionIdWithoutHyphensIsNormalized` |
| v4 以外の UUID は再発行（不具合 E） | `ChatApiControllerTest::testNonV4UuidIsRegenerated`（version 1）/ `::testUuidWithWrongVariantIsRegenerated`（variant `c`） |
| アクセスルールの `action` 意味論（不具合 A） | `ChatFlowAccessRuleTest::testAllowRuleDoesNotBlock` / `::testAllowRuleDoesNotOverrideDeny` / `::testThrottleRuleAllowsRequestAndIsLogged` / `AccessRuleServiceTest`（既存 8 件） |
| アクセスルールの deny 経路（キーワード / IP / 無効行 / IP 不明） | `ChatFlowAccessRuleTest::testNoActiveRulesAllows` / `::testDenyBlockKeywordRuleBlocks` / `::testInactiveRuleIsIgnored` / `::testIpWildcardRuleBlocks` / `::testIpRuleIsSkippedWhenClientIpIsUnknown` |
| 必須引数の一元検証（不具合 B） | `ProductToolExecutorTest::testRequiredArgumentsComeFromToolDefinition`（dataProvider 4 件）/ `::testGetProductDetailWithoutProductIdReturnsError` / `::testGetProductDetailWithNullProductIdReturnsError` / `::testGetStockWithoutProductIdReturnsError` / `::testGetCategoryProductsWithoutCategoryIdReturnsError` / `::testMissingRequiredArgumentEmitsNoPhpWarning` |
| MCP 経由のエラー表現（不具合 B） | `McpHttpServiceTest::testMissingRequiredArgumentIsReportedAsMcpError` / `::testSuccessfulToolCallIsNotMarkedAsError` / `::testThrowingToolCallIsReportedAsMcpError` |
| 壊れた正規表現で E_WARNING を出さない（不具合 C） | `RegexMatcherTest::testBrokenPatternEmitsNoPhpWarning` / `ChatFlowScenarioTest::testInvalidRegexEmitsNoPhpWarning` / `ScenarioRepositoryTest::testBrokenRegexEmitsNoPhpWarning` |
| アクセスルールの一致判定（IP / キーワード） | `AccessRuleRepositoryTest::testIpRuleMatchesExactOrTrailingWildcard` / `::testKeywordRuleMatchesAnyCommaSeparatedKeywordCaseInsensitively` / `::testInactiveRuleIsNotReturned` / `::testUnknownRuleTypeNeverMatches` |
| `ScenarioRepository` の trigger_type 判定（不具合 C） | `ScenarioRepositoryTest::testExactAndContainsAndRegexAreEvaluated` / `::testBrokenRegexIsTreatedAsNoMatch` |
| ツール実行の `ProductToolExecutor` 委譲（不具合 D4） | `ChatApiControllerTest::testToolExecutorIsDelegatedToProductToolExecutor` |
| プロンプトの根拠限定指示 | `ChatFlowScenarioTest::testSystemPromptRestrictsSourcesToProductsAndKnowledge` |

### 追加・更新したファイル

| ファイル | 件数 | 検証対象 |
|---|---|---|
| `Tests/Unit/Service/ProductToolExecutorTest.php` | 24 | ツール名→リポジトリメソッドのディスパッチ（既定値・型変換）、結果の無加工返却、空コレクションの保持、ツール定義の税抜・規格注記、`input_schema.required` を正本とする必須引数検証（警告を出さない） |
| `Tests/Unit/Service/AiAgentToolLoopTest.php` | 8 | ツールループ（`tool_calls` → `role=tool` 再送 → 最終回答）、履歴前置、ツール失敗時の継続、空コレクションの伝播 |
| `Tests/Unit/Service/ChatFlowScenarioTest.php` | 13 | `matchScenario`（exact / contains / regex / priority / `is_active` / 壊れた正規表現）、ナレッジ注入と knowledge_only の制約、根拠限定プロンプト |
| `Tests/Unit/Service/ChatFlowAccessRuleTest.php` | 8 | `checkAccessRules` が `AccessRuleService` に委譲し、`action`（deny / throttle / allow）を尊重すること |
| `Tests/Unit/Service/RegexMatcherTest.php` | 3 | 壊れた正規表現を警告なしで不一致扱いにする共通規則 |
| `Tests/Unit/Repository/ScenarioRepositoryTest.php` | 3 | `findMatching` の exact / contains / regex 判定と、壊れた正規表現の警告なし不一致 |
| `Tests/Unit/Repository/AccessRuleRepositoryTest.php` | 4 | アクセスルールの一致判定（IP の完全一致/末尾 `.*`、キーワードのカンマ区切り包含、`is_active`） |
| `Tests/Unit/Service/McpHttpServiceTest.php` | 15 | 表示名の解決、ツールカタログ、プロトコル交渉に加え、`tools/call` の `isError` 表現 |
| `Tests/Unit/Controller/Api/ChatApiControllerTest.php` | 26 | HTTP ステータス（403 / 429 / 400 / 500 / 200）、共同作業者への引数、シナリオ即答（`response_type`）、メール返信依頼、セッション ID 正規化、ツール実行の委譲 |

不具合 A〜E の修正で追加したテストは **33 件**（既存 1 件を新しい仕様の検証に置き換え）。
`Tests/Unit` 全体は **301 → 333 件**（本 README が対象とするチャット関連の追加分）。その後 OAuth の認可サーバー（`/authorize`・メタデータ・DCR/CIMD・`/mcp` の Bearer 受理・注文履歴ツール・移植可能なマイグレーション）で 207 件増え、注文書き込みツール（`prepare_order` / `place_order`、ドラフト 2 テーブル、支払方法の明示設定）で 91 件増えて、**634 件**（1.3.1 時点 632 + 会員単位レート制限 2、Integration は 44 件、Matrix は 3 DB で 45 件 / 225 assertions）。OAuth 側の内訳は [MCP_OAUTH_DESIGN.md](MCP_OAUTH_DESIGN.md) 9 章、注文書き込み側は [ORDER_TOOLS_IMPLEMENTATION_PLAN.md](Documents/ORDER_TOOLS_IMPLEMENTATION_PLAN.md) 7 章に置いている。

`Tests/Stubs/Eccube/Controller/AbstractController.php` には Symfony 6.4 `AbstractController::json` と
同一シグネチャの `json()` を追加している（EC-CUBE 4.2 は `json()` を定義しないため、スタブは
Symfony 側に合わせる）。

> 計画書 `Documents/plans/dev/chat-usecase-tests.md` は `/Documents/plans` が gitignore 対象のため
> **未追跡の作業記録**です。成果物の対応表は本 README を正本とし、既知不具合の恒久記録は
> `Documents/KNOWN_ISSUES.md` に置きます。

## 3. 未カバー・間接カバーの理由

| 対象 | 扱い | 理由 |
|---|---|---|
| S4「断言しない」という AI の語彙判断そのもの | 間接カバー | モデルの自然言語判断は呼び出し側で決定的に検証できない。ツール結果の欠損が空配列（`[]`）のまま AI に渡ること（`AiAgentToolLoopTest::testComparisonPreservesEmptyCollectionsInToolResult`）と、システムプロンプトが根拠を商品情報・ナレッジに限定していること（`ChatFlowScenarioTest::testSystemPromptRestrictsSourcesToProductsAndKnowledge`）で担保する |
| S11「AI に委譲する」ことの実挙動 | 間接カバー | 委譲=シナリオ非マッチの場合に `response` キーが無いことまでを検証する。その後の AI 応答内容はプロバイダ次第なので対象外 |
| S9 「ナレッジに無いのに断定しない」実応答 | 間接カバー | プロンプトに「該当する情報がございません」「メールにてお問い合わせ」が入ること（`ChatFlowScenarioTest::testKnowledgeOnlyModeWithoutKnowledgeInstructsNotToGuess`）と、根拠を商品情報・ナレッジに限定する指示が入ること（`ChatFlowScenarioTest::testSystemPromptRestrictsSourcesToProductsAndKnowledge`）までを検証する |
| `checkAccessRules` の時間帯（time）ルール、および `findBy` の実 SQL 実行 | 一部カバー | 一致判定（IP ワイルドカード・キーワード包含）は `AccessRuleRepositoryTest` でリポジトリ層として固定する。ただし Doctrine のクエリ（`findBy`）はモックし、時間帯判定は `date('Gi')` 依存のため Unit 対象外。実 DB での SQL 実行は EC-CUBE 実環境（Functional / 手動）で確認する |
| 実 DB における SQL 方言差（`Tests/Matrix`） | 対象外 | `make test-matrix` の責務。Unit では SQLite in-memory のみ |
| `emailReplyRequest` のレート制限（1 時間 10 件） | 一部カバー | `ChatApiControllerTest::testEmailReplyRateLimitReturns429` で **session 上限**（10 件）と、上限超過時に保存も通知も行わないことを固定。**IP 単位の上限（`ChatApiController::enforceEmailReplyRateLimit()` の IP 集計）は未カバー** |
| 管理画面（ナレッジ / シナリオ / 通知の CRUD） | 対象外 | `Tests/Unit/Controller/Admin/*` の既存テストが担う |
| `Tests/Functional/Controller/Api/ChatApiControllerTest.php` との関係 | 重複しない | Functional 側は EC-CUBE フルスタック（カーネル・DB）前提で `vendor/bin/phpunit Tests/Unit` では実行されない。Unit 側は各分岐のステータスコードを固定する（分岐の優先順位そのものはテストしていない） |
| `Tests/Functional/Repository/ProductRepositoryTest.php` の `executeTool` ルーティング | 重複しない | Functional 側は実 DB で各ツールの結果形を確認する。Unit 側はリポジトリをモックし、引数・既定値・型変換と無加工返却の契約を固定する |
| `ChatFlowServiceTest::testBuildSystemPromptKnowledgeOnlyFallbackWhenEmpty` との一部重複 | 意図的 | 既存は `Connection` をモックしており、ナレッジ 0 件時のフォールバック文のみを確認している。`ChatFlowScenarioTest` 側は SQLite in-memory の実テーブルで `is_active` 絞り込みを含む SQL 経路を通し、かつメール誘導文まで確認するため、検証内容は同一でない |

## 4. 注文系ユースケース（14〜19）の扱い

旧版の「保留リスト」は解消済み。現状は次のとおり。

| # | ユースケース | 状態 | 根拠 |
|---|---|---|---|
| 14 | 会員の注文履歴を見る | **実装済み** | `get_order_history`（`orders.read`、会員はトークンで決まる） |
| 15 | 特定注文の状況を確認する | **実装済み** | `get_order_detail`（他人の注文番号は「存在しない」と同じ応答） |
| 16 | 商品をカートに入れる | **別の形で実装** | `add_to_cart` は出さない。`prepare_order` 1 回でドラフトを作り、やり直しで代替する（`Documents/ORDER_TOOLS_DESIGN.md` 6 章） |
| 17 | 注文確認・注文確定 | **実装済み（1.3.0）** | `prepare_order`（金額と一度きりの token、TTL 15 分）→ `place_order`（1 トランザクション、二重実行防止、金額・在庫の再検証） |
| 18 | 銀行振込の案内 | **別の形で実装** | 支払方法の案内ツールは出さない。管理者が設定した 1 件の `Payment` を `prepare_order` の応答に含める |
| 19 | 上限超過・対象外支払方法の拒否 | **実装済み** | 5 万円上限、`rule_max`、`Cash` クラス以外の拒否、`findAllowedPayments()` 対象外の拒否。設定不備は汎用文言で閉じる |

ツールを追加するときは、`ProductToolDefinition` → `McpToolScopeMap` → `ProductToolExecutor` の
3 か所を揃え、本 README の対応表と `Tests/Unit/Service/McpToolScopeMapTest.php` を更新する
（scope の漏れは同テストが検出する）。
