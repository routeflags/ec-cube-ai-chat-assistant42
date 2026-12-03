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

namespace Plugin\AiChatAssistant42\Tests\Unit\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\AccessRule;
use Plugin\AiChatAssistant42\Repository\AccessRuleRepository;

/**
 * AccessRuleRepository::findMatchingRules() の一致判定を検証する。
 *
 * アクセスルールの一致規則（IP の完全一致／末尾 `.*`、キーワードの
 * カンマ区切り包含）はここが正本で、`ChatFlowService` はこれを委譲して使う。
 * Doctrine のクエリ（`findBy(['rule_type' => ..., 'is_active' => 1])`）だけを
 * モックし、一致判定は実装をそのまま通す。
 *
 * 時間帯（time）ルールは `date('Gi')` に依存するため Unit では検証しない
 * （EC-CUBE 実環境での確認とする）。
 */
class AccessRuleRepositoryTest extends TestCase
{
    /** @var AccessRule[] */
    private array $rules = [];

    protected function setUp(): void
    {
        $this->rules = [];
    }

    private function createRepository(): AccessRuleRepository
    {
        // 実 DB の代わりに、rule_type / is_active の WHERE 相当を再現する
        $entityRepository = $this->createMock(EntityRepository::class);
        $entityRepository->method('findBy')->willReturnCallback(
            function (array $criteria): array {
                return array_values(array_filter(
                    $this->rules,
                    static fn (AccessRule $rule): bool => $rule->getRuleType() === $criteria['rule_type']
                        && $rule->getIsActive() === $criteria['is_active']
                ));
            }
        );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($entityRepository);

        return new AccessRuleRepository($this->createMock(ManagerRegistry::class), $entityManager);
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

    public function testIpRuleMatchesExactOrTrailingWildcard(): void
    {
        $this->addRule('ip', '192.168.1.100');
        $this->addRule('ip', '10.0.0.*');

        $repository = $this->createRepository();

        self::assertCount(1, $repository->findMatchingRules('192.168.1.100', 'ip'), '完全一致');
        self::assertCount(1, $repository->findMatchingRules('10.0.0.55', 'ip'), '末尾 .* のプレフィックス一致');
        self::assertCount(0, $repository->findMatchingRules('192.168.1.101', 'ip'));
        self::assertCount(0, $repository->findMatchingRules('10.0.1.55', 'ip'), 'プレフィックスが違えば一致しない');
    }

    public function testKeywordRuleMatchesAnyCommaSeparatedKeywordCaseInsensitively(): void
    {
        $this->addRule('block_keyword', '競合社名,NGWORD');

        $repository = $this->createRepository();

        self::assertCount(1, $repository->findMatchingRules('競合社名の商品は？', 'block_keyword'));
        self::assertCount(1, $repository->findMatchingRules('this is ngword', 'block_keyword'), '大文字小文字を無視');
        self::assertCount(0, $repository->findMatchingRules('普通の質問です', 'block_keyword'));
    }

    public function testInactiveRuleIsNotReturned(): void
    {
        $this->addRule('block_keyword', 'test', 'deny', 0);

        self::assertCount(0, $this->createRepository()->findMatchingRules('this is test', 'block_keyword'));
    }

    public function testUnknownRuleTypeNeverMatches(): void
    {
        $this->addRule('unknown', 'test');

        self::assertCount(0, $this->createRepository()->findMatchingRules('this is test', 'unknown'));
    }
}
