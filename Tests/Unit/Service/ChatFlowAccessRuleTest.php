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
use Plugin\AiChatAssistant42\Service\ChatFlowService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * ChatFlowService::checkAccessRules() の拒否経路を検証する。
 *
 * SQLite in-memory に実スキーマ（DoctrineMigrations/Version20260816000001.php の
 * plg_ai_chat_assistant_access_rule）を作り、有効ルールの block_keyword / ip が
 * 拒否になること、is_active=0 の行が無視されることを固定する。
 *
 * なお `action` 列は現行実装が SELECT していない（allow/throttle も拒否扱い）。
 * 本テストは deny 経路のみを固定し、action 対応は別チケット（不具合 A）。
 */
class ChatFlowAccessRuleTest extends TestCase
{
    private const DDL = <<<'SQL'
CREATE TABLE plg_ai_chat_assistant_access_rule (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  rule_type VARCHAR(32) NOT NULL,
  rule_value VARCHAR(255) NOT NULL,
  action VARCHAR(32) NOT NULL DEFAULT 'deny',
  is_active SMALLINT NOT NULL DEFAULT 1,
  create_date DATETIME NOT NULL,
  update_date DATETIME NOT NULL
)
SQL;

    private const FIXED_TIME = '2026-01-01 00:00:00';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
        $this->connection->executeStatement(self::DDL);
    }

    // ================================================================
    //  Helper
    // ================================================================

    private function createService(?RequestStack $requestStack = null): ChatFlowService
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);

        return new ChatFlowService($entityManager, null, null, null, $requestStack);
    }

    private function insertRule(string $type, string $value, string $action = 'deny', int $isActive = 1): void
    {
        $this->connection->executeStatement(
            'INSERT INTO plg_ai_chat_assistant_access_rule'
            . ' (rule_type, rule_value, action, is_active, create_date, update_date)'
            . ' VALUES (?, ?, ?, ?, ?, ?)',
            [$type, $value, $action, $isActive, self::FIXED_TIME, self::FIXED_TIME]
        );
    }

    // ================================================================
    //  許可 / 拒否
    // ================================================================

    public function testNoActiveRulesAllows(): void
    {
        $result = $this->createService()->checkAccessRules('s1', 'this is test');

        self::assertSame(['allowed' => true], $result);
    }

    public function testDenyBlockKeywordRuleBlocks(): void
    {
        $this->insertRule('block_keyword', 'test', 'deny');

        $result = $this->createService()->checkAccessRules('s1', 'this is test');

        self::assertFalse($result['allowed']);
        self::assertStringContainsString('キーワード', $result['reason']);
    }

    public function testInactiveRuleIsIgnored(): void
    {
        $this->insertRule('block_keyword', 'test', 'deny', 0);

        $result = $this->createService()->checkAccessRules('s1', 'this is test');

        self::assertTrue($result['allowed']);
    }

    public function testIpWildcardRuleBlocks(): void
    {
        $this->insertRule('ip', '192.168.1.*', 'deny');

        $requestStack = new RequestStack();
        $requestStack->push(Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '192.168.1.9']));

        $result = $this->createService($requestStack)->checkAccessRules('s1', 'こんにちは');

        self::assertFalse($result['allowed']);
        self::assertStringContainsString('IP', $result['reason']);
    }
}
