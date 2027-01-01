<?php

/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Plugin\AiChatAssistant42\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Service\ChatFlowService;

/**
 * ChatFlowService のシナリオマッチングとナレッジ注入を検証する。
 *
 * SQLite in-memory に実テーブルを作り、実際の SQL（is_active 絞り込み・
 * priority DESC の並び順）まで含めて検証する。exact / contains / regex の
 * 判定意味論、無効行の除外、壊れた正規表現の安全な扱い、knowledge_only の
 * 断定禁止・メール誘導、シナリオ非マッチ時の AI 委譲（response キーなし）を固める。
 */
class ChatFlowScenarioTest extends TestCase
{
    private const DDL_SCENARIO = <<<'SQL'
CREATE TABLE plg_ai_chat_assistant_scenario (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  trigger_keyword VARCHAR(128) NOT NULL,
  trigger_type VARCHAR(32) NOT NULL DEFAULT 'exact',
  response_text TEXT NOT NULL,
  response_type VARCHAR(32) NOT NULL DEFAULT 'text',
  priority INT NOT NULL DEFAULT 0,
  is_active SMALLINT NOT NULL DEFAULT 1,
  create_date DATETIME NOT NULL,
  update_date DATETIME NOT NULL
)
SQL;

    private const DDL_KNOWLEDGE = <<<'SQL'
CREATE TABLE plg_ai_chat_assistant_knowledge (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  title VARCHAR(255) NOT NULL,
  content TEXT NOT NULL,
  category VARCHAR(64) NULL,
  is_active SMALLINT NOT NULL DEFAULT 1,
  display_order INT NOT NULL DEFAULT 0,
  create_date DATETIME NOT NULL,
  update_date DATETIME NOT NULL
)
SQL;

    /** 時刻依存のフレークを避けるための固定値 */
    private const FIXED_TIME = '2026-01-01 00:00:00';

    private Connection $connection;
    private ChatFlowService $service;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
        $this->connection->executeStatement(self::DDL_SCENARIO);
        $this->connection->executeStatement(self::DDL_KNOWLEDGE);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);

        $this->service = new ChatFlowService($entityManager);
    }

    // ================================================================
    //  Helper
    // ================================================================

    private function insertScenario(
        string $keyword,
        string $type,
        string $responseText,
        int $priority = 0,
        int $isActive = 1,
        string $responseType = 'text'
    ): void {
        $this->connection->executeStatement(
            'INSERT INTO plg_ai_chat_assistant_scenario'
            . ' (trigger_keyword, trigger_type, response_text, response_type, priority, is_active,'
            . ' create_date, update_date)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$keyword, $type, $responseText, $responseType, $priority, $isActive, self::FIXED_TIME, self::FIXED_TIME]
        );
    }

    private function insertKnowledge(
        string $title,
        string $content,
        ?string $category,
        int $isActive = 1,
        int $displayOrder = 0
    ): void {
        $this->connection->executeStatement(
            'INSERT INTO plg_ai_chat_assistant_knowledge'
            . ' (title, content, category, is_active, display_order, create_date, update_date)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$title, $content, $category, $isActive, $displayOrder, self::FIXED_TIME, self::FIXED_TIME]
        );
    }

    // ================================================================
    //  S10 シナリオマッチング
    // ================================================================

    public function testExactScenarioMatchesOnlyExactInput(): void
    {
        $this->insertScenario('返品', 'exact', '返品は商品到着後7日以内です。');
        $this->insertScenario('FAQ', 'exact', 'FAQ はこちらです。');

        self::assertSame('返品は商品到着後7日以内です。', $this->service->matchScenario('返品')['response'] ?? null);
        self::assertFalse($this->service->matchScenario('返品について')['matched'], 'exact は部分一致しない');
        self::assertSame('FAQ はこちらです。', $this->service->matchScenario('faq')['response'] ?? null, '大文字小文字は無視する');
    }

    public function testContainsScenarioMatchesSubstring(): void
    {
        $this->insertScenario('送料', 'contains', '送料は全国一律 500 円です。');

        $result = $this->service->matchScenario('送料はいくらですか');

        self::assertTrue($result['matched']);
        self::assertSame('送料は全国一律 500 円です。', $result['response']);
    }

    public function testRegexScenarioMatchesPattern(): void
    {
        $this->insertScenario('/^(返品|キャンセル)/u', 'regex', '返品・キャンセルはマイページからお手続きください。');

        $result = $this->service->matchScenario('キャンセルしたい');

        self::assertTrue($result['matched']);
        self::assertSame('返品・キャンセルはマイページからお手続きください。', $result['response']);
    }

    public function testHigherPriorityScenarioWins(): void
    {
        $this->insertScenario('返品', 'contains', '優先度1の応答', 1);
        $this->insertScenario('返品', 'contains', '優先度10の応答', 10);

        $result = $this->service->matchScenario('返品できますか');

        self::assertSame('優先度10の応答', $result['response'], 'priority DESC で先に評価される');
    }

    public function testInactiveScenarioIsIgnored(): void
    {
        $this->insertScenario('返品', 'exact', '無効な応答', 0, 0);

        self::assertFalse($this->service->matchScenario('返品')['matched']);
    }

    public function testInvalidRegexIsTreatedAsNoMatch(): void
    {
        $this->insertScenario('/[unclosed/', 'regex', '壊れた正規表現の応答');

        $result = $this->service->matchScenario('キャンセルしたい');

        self::assertFalse($result['matched'], '壊れた正規表現は例外にせず不一致扱い');
    }

    /**
     * 壊れた正規表現で E_WARNING を出さない（不具合 C）。
     *
     * PHPUnit は警告を例外に変換するため `try { preg_match() } catch` でも
     * 見かけ上は通ってしまう。ここでは set_error_handler で警告自体を収集し、
     * 表に出ていないことを直接確認する。
     */
    public function testInvalidRegexEmitsNoPhpWarning(): void
    {
        $this->insertScenario('/[unclosed/', 'regex', '壊れた正規表現の応答');

        $warnings = [];
        set_error_handler(
            static function (int $severity, string $message) use (&$warnings): bool {
                if ((error_reporting() & $severity) === 0) {
                    return true; // @ による抑制
                }
                $warnings[] = $message;

                return true;
            },
            E_WARNING | E_NOTICE | E_DEPRECATED
        );

        try {
            $result = $this->service->matchScenario('キャンセルしたい');
        } finally {
            restore_error_handler();
        }

        self::assertFalse($result['matched']);
        self::assertSame([], $warnings, 'preg_match の Compilation failed 警告を表に出さない');
    }

    public function testMatchedScenarioPropagatesResponseType(): void
    {
        $this->insertScenario('返品', 'contains', '定型応答', 0, 1, 'carousel');

        $result = $this->service->matchScenario('返品について');

        self::assertTrue($result['matched']);
        self::assertSame('carousel', $result['response_type']);
    }

    // ================================================================
    //  S9 ナレッジと knowledge_only
    // ================================================================

    public function testKnowledgeOnlyModeWithoutKnowledgeInstructsNotToGuess(): void
    {
        $config = new Config();
        $config->setSystemPrompt('ベースプロンプト');
        $config->setResponseMode('knowledge_only');

        $prompt = $this->service->buildSystemPrompt($config);

        self::assertStringContainsString('該当する情報がございません', $prompt);
        self::assertStringContainsString('メールにてお問い合わせ', $prompt);
    }

    public function testKnowledgeIsInjectedWithCategoryAndTitle(): void
    {
        $this->insertKnowledge('返品ポリシー', '商品到着後7日以内', '返品');

        $config = new Config();
        $config->setSystemPrompt('ベースプロンプト');
        $config->setResponseMode('knowledge_only');

        $prompt = $this->service->buildSystemPrompt($config);

        self::assertStringContainsString('【返品】', $prompt);
        self::assertStringContainsString('返品ポリシー', $prompt);
        self::assertStringContainsString('商品到着後7日以内', $prompt);
        // knowledge_only でも商品検索の結果は商品情報として根拠に含める。
        self::assertStringContainsString(
            '上記のナレッジベースと、search_products で取得した商品情報のみを根拠に回答してください',
            $prompt
        );
    }

    public function testInactiveKnowledgeIsNotInjected(): void
    {
        $this->insertKnowledge('返品ポリシー', '商品到着後7日以内', '返品', 0);

        self::assertSame('', $this->service->buildKnowledgeContext());
    }

    /**
     * プロンプトが根拠を商品情報とナレッジベースに限定していることを断言する。
     *
     * S4（推測で断言しない）・S9（ナレッジ外を答えない）の前提となる指示が、
     * 実装の buildSystemPrompt() に実際に含まれることを固定する。
     */
    public function testSystemPromptRestrictsSourcesToProductsAndKnowledge(): void
    {
        $config = new Config();
        $config->setSystemPrompt('ベースプロンプト');
        $config->setResponseMode('hybrid');

        $prompt = $this->service->buildSystemPrompt($config);

        self::assertStringContainsString(
            '回答は提供される商品情報とナレッジベースのみを根拠にしてください。',
            $prompt
        );
        self::assertStringContainsString(
            '外部サイト（ウェブサイト・URL）へのリンクや参照は一切含めないでください。',
            $prompt
        );
    }

    // ================================================================
    //  S11 曖昧な質問はシナリオに誤マッチしない（= AI へ委譲）
    // ================================================================

    public function testAmbiguousQuestionDoesNotMatchScenario(): void
    {
        $this->insertScenario('返品', 'exact', '返品は商品到着後7日以内です。');

        $result = $this->service->matchScenario('これについて教えて');

        self::assertFalse($result['matched']);
        self::assertArrayNotHasKey('response', $result, '非マッチ時は定型応答を返さず AI に委譲する');
    }
}
