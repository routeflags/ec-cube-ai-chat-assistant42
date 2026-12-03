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
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\Scenario;
use Plugin\AiChatAssistant42\Repository\ScenarioRepository;

/**
 * ScenarioRepository::findMatching() の trigger_type 別の判定を検証する。
 *
 * findAllActive()（Doctrine クエリ）だけをモックし、findMatching() の
 * 判定ロジックは実装をそのまま通す。壊れた正規表現は警告を出さずに
 * 「不一致」として扱うことを、set_error_handler で警告自体を収集して確認する
 * （不具合 C: 従来は preg_match の E_WARNING を try/catch で抑止できていなかった）。
 */
class ScenarioRepositoryTest extends TestCase
{
    /**
     * @param Scenario[] $scenarios
     */
    private function createRepository(array $scenarios): ScenarioRepository
    {
        $repository = $this->getMockBuilder(ScenarioRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findAllActive'])
            ->getMock();
        $repository->method('findAllActive')->willReturn($scenarios);

        return $repository;
    }

    private function createScenario(string $keyword, string $type, string $response = '応答'): Scenario
    {
        $scenario = new Scenario();
        $scenario->setTriggerKeyword($keyword);
        $scenario->setTriggerType($type);
        $scenario->setResponseText($response);

        return $scenario;
    }

    public function testExactAndContainsAndRegexAreEvaluated(): void
    {
        $repository = $this->createRepository([
            $this->createScenario('返品', 'exact', 'exact 応答'),
            $this->createScenario('送料', 'contains', 'contains 応答'),
            $this->createScenario('/^キャンセル/u', 'regex', 'regex 応答'),
        ]);

        self::assertSame('exact 応答', $repository->findMatching('返品')[0]->getResponseText());
        self::assertSame([], $repository->findMatching('返品について'), 'exact は部分一致しない');
        self::assertSame('contains 応答', $repository->findMatching('送料はいくらですか')[0]->getResponseText());
        self::assertSame('regex 応答', $repository->findMatching('キャンセルしたい')[0]->getResponseText());
    }

    public function testBrokenRegexIsTreatedAsNoMatch(): void
    {
        $repository = $this->createRepository([
            $this->createScenario('/[unclosed/', 'regex', '壊れた正規表現の応答'),
            $this->createScenario('返品', 'contains', '正常な応答'),
        ]);

        $matched = $repository->findMatching('返品について');

        self::assertCount(1, $matched, '壊れた正規表現は不一致として無視される');
        self::assertSame('正常な応答', $matched[0]->getResponseText());
    }

    public function testBrokenRegexEmitsNoPhpWarning(): void
    {
        $repository = $this->createRepository([$this->createScenario('/[unclosed/', 'regex')]);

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
            $matched = $repository->findMatching('キャンセルしたい');
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $matched);
        self::assertSame([], $warnings, '壊れた正規表現で E_WARNING を出さない');
    }
}
