# 既知の不具合と修正状況（A〜E）

本ファイルは、レビューで再現済みだった不具合 A〜E の内容・修正状況・残る制約を
**追跡対象として**記録する。作業計画 `Documents/plans/dev/chat-usecase-tests.md` は
`/Documents/plans` が gitignore 対象のため、恒久記録は本ファイルを正本とする。

- 対象バージョン: プラグイン 1.3.1（EC-CUBE 4.2）
- 検証: `vendor/bin/phpunit Tests/Unit`（634 tests / 2015 assertions、1.3.1 時点 632 / 2010 + 会員単位レート制限 2）/ `vendor/bin/phpunit Tests/Integration`（44 tests / 293 assertions）/ `vendor/bin/phpunit Tests/Matrix`（3 DB で 45 tests / 225 assertions、スキップ 0）/ `make verify`（6/6、PHPCS 含む）

## 一覧

| # | 重大度 | 不具合 | 状態 | 回帰テスト |
|---|---|---|---|---|
| A | 高 | アクセスルールの `action` が無視され、`allow` でも 403 になる | 修正済み | `ChatFlowAccessRuleTest`（8 件）/ `AccessRuleRepositoryTest`（4 件）/ `AccessRuleServiceTest`（既存 8 件） |
| B | 中 | 必須引数の欠落で PHP 警告（`Undefined array key`）が出て `(int)null=0` に落ちる | 修正済み | `ProductToolExecutorTest`（必須引数 8 件）/ `McpHttpServiceTest`（3 件） |
| C | 中 | 壊れた正規表現で E_WARNING が出る（`try/catch` では捕まらない） | 修正済み | `RegexMatcherTest`（3 件）/ `ChatFlowScenarioTest::testInvalidRegexEmitsNoPhpWarning` / `ScenarioRepositoryTest`（3 件） |
| D1 | 低 | `message` に `"0"` を送ると未入力扱いで 400 | 修正済み | `ChatApiControllerTest::testZeroStringMessageIsAccepted` |
| D2 | 低 | session 単位のレート制限集計だけ try/catch の外にあった | 修正済み | `ChatApiControllerTest::testSessionRateLimitFailureDoesNotBreakChat` |
| D3 | 低 | シナリオ即答の応答に `response_type` が無い | 修正済み | `ChatApiControllerTest::testScenarioMatchReturnsScenarioResponseType` |
| D4 | 低 | 非推奨の `ProductRepository::executeTool()` を直接呼んでいた | 修正済み | `ChatApiControllerTest::testToolExecutorIsDelegatedToProductToolExecutor` |
| E | 低 | `session_id` の汎用 UUID フォールバックが version/variant を見ない | 修正済み | `ChatApiControllerTest::testNonV4UuidIsRegenerated` / `::testUuidWithWrongVariantIsRegenerated` |

## A. アクセスルールの `action` が無視される（高）

**症状**: 管理画面（`Entity/AccessRule::action`）で `allow` を選んでも、ルールに一致
するとチャットが 403 になる。`throttle` でも拒否されていた。

**原因**: `ChatFlowService::checkAccessRules()` が `SELECT rule_type, rule_value` しか
取らず、一致したルールを常に拒否していた。`action` を正しく扱う `AccessRuleService`
は定義されていたが未使用だった。

**修正**: ルール評価を `AccessRuleService` に一本化し、`ChatFlowService` は接続元 IP の
解決と委譲のみを行う（重複していた IP/時間帯/キーワードの判定実装を削除）。

**採用した仕様**（既存 `AccessRuleService` の実装を正として踏襲）:

- `deny`: 拒否する。
- `throttle`: **許可する**（拒否しない）。速度制限のトリガーとしてログに記録する。
  実際のレート制限はチャット側の `RateLimitService`（`rate_limit_per_minute`）が担う。
  アクセスルールの回数制限を追加するのは本修正の範囲外。
- `allow`: 拒否しない。ただし `deny` に優先はしない（同一入力で `deny` が 1 件でも
  一致すれば拒否）。管理画面はルール単位で action を持つため両方が併存しうる。
- 評価順は `ip` → `time` → `block_keyword`（種別ごとに評価対象の入力が違うため）。
  旧実装はルール id 順だったので、複数種別が同時に一致した場合に返る**理由文**が
  変わりうる（許可/拒否の結論は同じ）。
- 接続元 IP が不明（CLI・プロキシ設定不備など）の場合は IP ルールを評価しない
  （従来どおりのフェイルオープン。空文字との一致で全リクエストを拒否しないため）。
- IP の一致規則は管理者向けヘルプ（`access_rule.twig`）と同じ「完全一致または末尾
  `.*` のプレフィックス一致」。旧実装の正規表現方式が許していた中間ワイルドカード
  （例: `192.*.1.5`）は、実装が予告なく受け付けていたもので仕様外。

**再現手順**: 管理画面 → AI チャットアシスタント → アクセスルール → ルール種別
`禁止キーワード`、値 `test`、アクション `allow` を追加 → チャットで `this is test` を送信。
修正前は 403、修正後は通常応答。

**残る制約**: 一致判定（IP ワイルドカード・キーワード包含）は
`AccessRuleRepositoryTest` でリポジトリ層として固定している（Doctrine の
`findBy` だけをモック）。時間帯（time）ルールは現在時刻依存のため Unit 対象外で、
実 DB での SQL 実行も EC-CUBE 実環境で確認する。`ChatFlowAccessRuleTest` は
リポジトリのクエリ条件（rule_type / is_active）をテストダブルで代行し、`action` の
意味論と種別ごとの入力割り当てを固定する。

## B. 必須引数欠落時の PHP 警告（中）

**症状**: AI が `product_id` 無しで `get_product_detail` / `get_stock` /
`get_category_products` を呼ぶと `Undefined array key` 警告が出て、`(int) null = 0`
の商品 ID で検索していた。`search_by_tag` だけはガードがあり非対称だった。

**修正**: `ProductToolDefinition` の `input_schema.required` を正本とする一元検証を
`ProductToolExecutor::execute()` の入口に置いた（ツールごとの個別ガードは削除）。
不足時は例外ではなく `['error' => 'product_id is required.']` を返す（`tag_id` は
従来どおり `get_tags` 先取得の案内を付ける）。

MCP 経由（`Service/McpHttpService::handleToolsCall()`）では、ツール結果に `error`
キーが含まれる場合に `isError: true` を付けるようにした。これにより、必須引数不足
以外（例: 存在しない商品 ID）も MCP クライアントからは失敗として扱われる。
監査ログもその場合は `result=error`（`error_code=ToolError`）で 1 行記録する。

**再現手順**: `ProductToolExecutor::execute('get_product_detail', [])` を実行。
修正前は警告＋`getDetail(0)`、修正後は `['error' => 'product_id is required.']`。

**残る制約**: 引数の**型**（例: `"abc"` を product_id に渡す）は検証しない。
`(int)` キャストのままで、型違反の拒否はスキーマ宣言（AI 側の責務）に委ねる。

## C. 壊れた正規表現で E_WARNING（中）

**症状**: 管理画面で不正な正規表現（例: `/[unclosed/`）をシナリオに登録すると、
チャットのたびに `preg_match(): Compilation failed` の警告が出ていた。

**原因**: `preg_match()` は不正パターンで警告＋`false` を返すだけで例外を投げない。
`try { preg_match(...) } catch (\Throwable)` では捕捉できていなかった。
PHPUnit は警告を例外に変換するため、単体テストでは見かけ上通っていた。

**修正**: `Service/RegexMatcher::matches()` を唯一の実装とし、`@preg_match()` の戻り値
だけで判定する（警告を出さず、不正パターンは「不一致」）。`ChatFlowService`（チャット
実行時）と `ScenarioRepository`（管理画面の判定）の両方が同じ実装を使う。

**再現手順**: シナリオに `trigger_type=regex`、`trigger_keyword=/{unclosed/` を登録し、
どのメッセージでもチャットを送信。修正前は PHP の警告ログが増える。

**テスト方針**: PHPUnit の警告変換に頼らず、`set_error_handler` で E_WARNING を収集し
**1 件も出ないこと**を検証する（`@` による抑制は `error_reporting()` を見て除外）。

## D. ChatApiController の 4 点（低）

1. **`"0"` が未入力扱い**: `empty($data['message'])` を
   `!is_scalar($message) || (string) $message === ''` に変更（`"0"` を受理）。
2. **session 集計が try/catch の外**: IP 集計と同じフェイルセーフに揃え、集計失敗時は
   警告ログを残して IP 制限のみで継続する。
3. **シナリオ即答が `response_type` を返さない**: `success` / `reply` / `tools_used` に
   `response_type` を**追加**（既存キーは変更しない後方互換）。
4. **非推奨 `ProductRepository::executeTool()` の直呼び**: `ProductToolExecutor` を
   コンストラクタ注入して委譲。`ProductRepository::executeTool()` 自体は互換のため残す
   （`McpHttpService` と Functional テストが使用）。

**再現手順**: (1) `{"message":"0"}` を POST → 修正前 400 / 修正後 200。
(2) `countRecentBySession` が例外を投げる環境でチャット → 修正前 500 / 修正後 200。
(3) シナリオ一致時の応答に `response_type` が無い → 修正後 `"text"` 等が入る。
(4) 静的確認（`ChatApiControllerTest::testToolExecutorIsDelegatedToProductToolExecutor`）。

## E. `session_id` の UUID 版数未検査（低）

**症状**: version 1 など v4 以外の UUID 形式（8-4-4-4-12）を `session_id` に送ると、
そのまま採用されていた。

**原因**: `normalizeSessionId()` の汎用 UUID フォールバックが version/variant を見ずに
素通ししていた。

**修正**: そのフォールバックを削除し、厳密な v4（`4xxx` + variant `8/9/a/b`）のみを
受理する。ハイフン無し 32 hex の後方互換正規化は維持。v4 以外は新規 v4 を再発行し、
`logger->info('Invalid session_id format, generated new UUID')` を残す。

**再現手順**: `{"message":"こんにちは","session_id":"11111111-1111-1111-8111-111111111111"}`
を送信し、`ChatLog.session_id` が送信値と異なる（v4）こと。

## 共通の残る制約

- **PHPMD は `make verify` に入れていない。** 既存コードがしきい値を超えており（例: `Service/ProductToolExecutor.php` のクラス循環的複雑度 66 > 65）、ゲートにすると新しい変更と無関係な失敗で常時赤になる。`make lint-phpmd` で単体実行できる。しきい値見直しか既存違反の解消は別タスク。
- **注文系ツールのレート制限は会員・トークン・IP 単位。** OAuth トークンで会員が確定できる場合は会員単位（`cust.<customer_id>`）、静的トークンはトークン単位（`tok.<hash>`）、未提示は IP 単位（`ip.<ip>`）。`prepare_order` 20/分、`place_order` 5/分。会員単位にしたため、NAT 配下や再同意でトークンが変わっても同じ会員の上限を共有する（カウンタの read-modify-write は非アトミックのまま）。

- 外部 AI API・ネットワーク・`sleep` に依存するテストは追加していない（決定論のみ）。
- `Tests/Matrix`（SQLite / MySQL / PostgreSQL）と `Tests/Functional`（EC-CUBE
  フルスタック）は本修正（A〜E）の検証に含めていない。実 DB でのアクセスルール一致判定は
  EC-CUBE 実環境で確認する（`Documents/LOCAL_VERIFICATION.md`）。
  （1.3.1 時点の `Tests/Matrix` は 3 DB で 45 tests / 225 assertions OK を実測済み）
- `throttle` は現状「許可＋ログ」のみ。ルール単位の回数制限を実装するのは別作業。
- 既知の未対応範囲は `Tests/README.md` の「未カバー・間接カバーの理由」に一覧がある。
