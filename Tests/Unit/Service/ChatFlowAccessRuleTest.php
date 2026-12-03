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

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\AccessRule;
use Plugin\AiChatAssistant42\Repository\AccessRuleRepository;
use Plugin\AiChatAssistant42\Service\AccessRuleService;
use Plugin\AiChatAssistant42\Service\ChatFlowService;
use Psr\Log\Test\TestLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * ChatFlowService::checkAccessRules() の判定を検証する。
 *
 * ルール評価は AccessRuleService を正本としており、`action` 列
 * （deny / throttle / allow）を尊重する。本テストは、リポジトリが
 * 「一致したルール」を返したときにチャットが許可/拒否されることを固定する
 * （不具合 A: `action` を無視して allow でも 403 になっていた）。
 *
 * 一致判定（IP ワイルドカード・キーワード包含・時間帯）と is_active 絞り込みは
 * `AccessRuleRepository` の責務で、Doctrine ORM を要するため本テストでは
 * クエリ条件（rule_type / is_active）だけを代行し、値の一致は再現しない。
 * 各ケースは「この入力ならこのルールが一致する」前提でルールを登録する。
 */
class ChatFlowAccessRuleTest extends TestCase
{
    /** @var array<int, AccessRule> リポジトリが保持するルール（テストごとの固定データ） */
    private array $rules = [];

    /** @var array<int, array{0: string, 1: string}> findMatchingRules の引数記録 */
    private array $matchingCalls = [];

    private TestLogger $logger;

    protected function setUp(): void
    {
        $this->rules = [];
        $this->matchingCalls = [];
        $this->logger = new TestLogger();
    }

    // ================================================================
    //  Helper
    // ================================================================

    private function createService(?RequestStack $requestStack = null): ChatFlowService
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);

        return new ChatFlowService(
            $entityManager,
            null,
            $this->logger,
            null,
            $requestStack,
            new AccessRuleService($this->createRepository(), $this->logger)
        );
    }

    /**
     * 有効なルールのうち指定種別のものを返すリポジトリ（rule_type / is_active の WHERE 相当）。
     */
    private function createRepository(): AccessRuleRepository
    {
        $repository = $this->createMock(AccessRuleRepository::class);
        $repository->method('findMatchingRules')->willReturnCallback(
            function (string $input, string $type): array {
                $this->matchingCalls[] = [$input, $type];

                return array_values(array_filter(
                    $this->rules,
                    static fn (AccessRule $rule): bool => $rule->getRuleType() === $type
                        && $rule->getIsActive() === 1
                ));
            }
        );

        return $repository;
    }

    private function addRule(string $type, string $value, string $action = 'deny', int $isActive = 1): void
    {
        $rule = new AccessRule();
        $rule->setRuleType($type);
        $rule->setRuleValue($value);
        $rule->setAction($action);
        $rule->setIsActive($isActive);

        $this->rules[] = $rule;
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
        $this->addRule('block_keyword', 'test', 'deny');

        $result = $this->createService()->checkAccessRules('s1', 'this is test');

        self::assertFalse($result['allowed']);
        self::assertStringContainsString('キーワード', $result['reason']);
    }

    public function testInactiveRuleIsIgnored(): void
    {
        $this->addRule('block_keyword', 'test', 'deny', 0);

        $result = $this->createService()->checkAccessRules('s1', 'this is test');

        self::assertTrue($result['allowed']);
    }

    public function testIpWildcardRuleBlocks(): void
    {
        $this->addRule('ip', '192.168.1.*', 'deny');

        $requestStack = new RequestStack();
        $requestStack->push(Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '192.168.1.9']));

        $result = $this->createService($requestStack)->checkAccessRules('s1', 'こんにちは');

        self::assertFalse($result['allowed']);
        self::assertStringContainsString('IP', $result['reason']);
        // 種別ごとに入力が正しく割り当てられている（ip には接続元 IP、block_keyword には本文）
        self::assertContains(['192.168.1.9', 'ip'], $this->matchingCalls);
    }

    /**
     * 接続元 IP が不明な場合は IP ルールを評価しない（従来のフェイルオープンを維持）。
     *
     * CLI やプロキシ設定不備で IP が取れないときに、空文字との一致で
     * 全リクエストを拒否してしまうのを防ぐ。
     */
    public function testIpRuleIsSkippedWhenClientIpIsUnknown(): void
    {
        $this->addRule('ip', '', 'deny');

        $request = Request::create('/', 'GET');
        $request->server->remove('REMOTE_ADDR');
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $result = $this->createService($requestStack)->checkAccessRules('s1', 'こんにちは');

        self::assertTrue($result['allowed']);
        self::assertNotContains(['', 'ip'], $this->matchingCalls);
    }

    // ================================================================
    //  不具合 A: action の意味論（deny / throttle / allow）
    // ================================================================

    public function testAllowRuleDoesNotBlock(): void
    {
        $this->addRule('block_keyword', 'test', 'allow');

        $result = $this->createService()->checkAccessRules('s1', 'this is test');

        self::assertSame(
            ['allowed' => true],
            $result,
            'action=allow のルールに一致しても拒否しない（旧実装は常に拒否していた）'
        );
    }

    public function testAllowRuleDoesNotOverrideDeny(): void
    {
        // 管理画面はルール単位で action を持つため、allow と deny が併存しうる。
        // deny が 1 件でも一致すれば拒否する（既存 AccessRuleService の意味論を踏襲）。
        $this->addRule('block_keyword', 'test', 'allow');
        $this->addRule('block_keyword', 'test', 'deny');

        $result = $this->createService()->checkAccessRules('s1', 'this is test');

        self::assertFalse($result['allowed']);
        self::assertStringContainsString('キーワード', $result['reason']);
    }

    public function testThrottleRuleAllowsRequestAndIsLogged(): void
    {
        $this->addRule('block_keyword', 'test', 'throttle');

        $result = $this->createService()->checkAccessRules('s1', 'this is test');

        self::assertSame(['allowed' => true], $result, 'throttle は拒否しない');
        self::assertTrue(
            $this->logger->hasInfoThatContains('アクセススロットリング'),
            '速度制限のトリガーとしてログに記録する'
        );
    }
}
