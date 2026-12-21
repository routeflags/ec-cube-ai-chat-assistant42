<?php

declare(strict_types=1);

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

namespace Plugin\AiChatAssistant42\Tests\Unit\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\ChatLog;
use Plugin\AiChatAssistant42\Service\LogSyncService;
use Psr\Log\Test\TestLogger;

/**
 * チャットログの外部同期先の検証（#40）。
 *
 * 会話本文を含むログを送るため、平文の http やリダイレクトは使わない。
 * 匿名化したペイロードの中身ではなく、送信先と送るかどうかを固定する。
 */
class LogSyncServiceTest extends TestCase
{
    private const ENV = 'AI_CHAT_SYNC_ENDPOINT';

    /** @var string|false */
    private $originalEnv;

    protected function setUp(): void
    {
        $this->originalEnv = getenv(self::ENV);
    }

    protected function tearDown(): void
    {
        if ($this->originalEnv === false) {
            putenv(self::ENV);
        } else {
            putenv(self::ENV . '=' . $this->originalEnv);
        }
        parent::tearDown();
    }

    private function setEndpoint(string $endpoint): void
    {
        putenv(self::ENV . '=' . $endpoint);
    }

    /**
     * @param ChatLog[] $logs
     */
    private function entityManager(array $logs): EntityManagerInterface
    {
        $query = $this->createMock(Query::class);
        $query->method('getResult')->willReturn($logs);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('setMaxResults')->willReturnSelf();
        $queryBuilder->method('getQuery')->willReturn($query);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('createQueryBuilder')->willReturn($queryBuilder);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        return $entityManager;
    }

    private function chatLog(): ChatLog
    {
        $log = new ChatLog();
        $log->setSessionId('11111111-1111-4111-8111-111111111111');
        $log->setProvider('openai');
        $log->setModel('gpt-4o');
        $log->setUserMessage('秘密の相談');
        $log->setAssistantReply('返信');

        return $log;
    }

    public function testHttpEndpointIsNotUsedAndWarns(): void
    {
        $this->setEndpoint('http://sync.example.com/hook');
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->expects(self::never())->method('request');
        $logger = new TestLogger();

        $service = new LogSyncService($this->entityManager([$this->chatLog()]), $httpClient, $logger);

        self::assertSame(0, $service->sync());
        self::assertTrue($logger->hasWarningThatContains('https'));
    }

    public function testNonHttpsSchemeIsNotUsed(): void
    {
        $this->setEndpoint('ftp://sync.example.com/hook');
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->expects(self::never())->method('request');
        $logger = new TestLogger();

        $service = new LogSyncService($this->entityManager([$this->chatLog()]), $httpClient, $logger);

        self::assertSame(0, $service->sync());
        self::assertTrue($logger->hasWarningThatContains('https'));
    }

    public function testHttpsEndpointIsSyncedWithRedirectsDisabled(): void
    {
        $this->setEndpoint('https://sync.example.com/hook');
        $log = $this->chatLog();
        $entityManager = $this->entityManager([$log]);
        $entityManager->expects(self::once())->method('flush');

        $captured = null;
        $response = $this->createMock(\Psr\Http\Message\ResponseInterface::class);
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->expects(self::once())
            ->method('request')
            ->willReturnCallback(static function (string $method, string $url, array $options) use (&$captured, $response) {
                $captured = [$method, $url, $options];

                return $response;
            });
        $logger = new TestLogger();

        $service = new LogSyncService($entityManager, $httpClient, $logger);

        self::assertSame(1, $service->sync());
        self::assertIsArray($captured);
        self::assertSame('POST', $captured[0]);
        self::assertSame('https://sync.example.com/hook', $captured[1]);
        self::assertSame(['https'], $captured[2]['protocols']);
        self::assertFalse($captured[2]['allow_redirects']);
        self::assertNotNull($log->getSyncedAt());
    }

    public function testNoUnsyncedLogsDoesNotWarn(): void
    {
        $this->setEndpoint('https://sync.example.com/hook');
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->expects(self::never())->method('request');
        $logger = new TestLogger();

        $service = new LogSyncService($this->entityManager([]), $httpClient, $logger);

        self::assertSame(0, $service->sync());
        self::assertSame([], $logger->recordsByLevel['warning'] ?? []);
    }
}
