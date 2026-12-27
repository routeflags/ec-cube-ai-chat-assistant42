<?php

declare(strict_types=1);

namespace Plugin\AiChatAssistant42\Tests\Matrix;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Builder\ClassMetadataBuilder;
use Doctrine\ORM\Mapping\ClassMetadata as OrmClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Mapping\ClassMetadata as PersistenceClassMetadata;
use Doctrine\Persistence\Mapping\Driver\MappingDriver;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\OrderDraft;
use Plugin\AiChatAssistant42\Entity\OrderDraftItem;
use Plugin\AiChatAssistant42\Repository\OrderDraftRepository;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * 注文ドラフトのリポジトリを MySQL / PostgreSQL / SQLite の 3 種で実行する。
 *
 * `claimForPlacement()` の条件付き UPDATE（affected rows と期限判定）、
 * `release()` / `markPlaced()` / `expirePreparedForCustomer()` の DQL UPDATE、
 * `findByTokenHashForCustomer()` の会員条件を 3 DB で同じ結果に固定する。
 *
 * 接続・DB 作成・skip の流儀は ChatLogMatrixTest / ProductSearchMatrixTest と同一。
 * エンティティのメタデータはプラグイン単体に doctrine/annotations が無いため、
 * テスト内の MappingDriver で組み立てる（マイグレーションと同じ列・索引・照合）。
 *
 * 実行: php vendor/bin/phpunit Tests/Matrix
 */
class OrderDraftRepositoryMatrixTest extends TestCase
{
    private const HASH_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const HASH_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const HASH_C = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    /**
     * @return iterable<string, array{string, array}>
     */
    public function provideDatabases(): iterable
    {
        $candidates = [
            'sqlite' => ['url' => 'sqlite:///' . (getenv('MATRIX_SQLITE_PATH') ?: '/tmp/matrix_ai_chat_draft_test.db')],
            'mysql' => ['url' => getenv('MATRIX_MYSQL_URL') ?: 'mysql://root@127.0.0.1:3306/matrix_test'],
            'pgsql' => ['url' => getenv('MATRIX_PGSQL_URL') ?: sprintf('pgsql://%s@127.0.0.1:5432/matrix_test', getenv('USER') ?: 'postgres')],
        ];

        foreach (['mysql' => 'ensureMysql', 'pgsql' => 'ensurePgsql'] as $label => $method) {
            try {
                $this->{$method}($candidates[$label]['url']);
            } catch (\Throwable $e) {
                fwrite(STDERR, sprintf("[matrix] %s setup failed: %s\n", $label, substr($e->getMessage(), 0, 120)));
            }
        }

        $reachable = [];
        foreach ($candidates as $label => $params) {
            try {
                $conn = DriverManager::getConnection($params);
                $conn->connect();
                $conn->close();
                $reachable[$label] = $params;
            } catch (\Throwable $e) {
                fwrite(STDERR, sprintf("[matrix] skip %s: %s\n", $label, substr($e->getMessage(), 0, 120)));
            }
        }

        if ($reachable === []) {
            $this->markTestSkipped('No reachable database. Start services with `make db-up`.');
        }

        if (getenv('MATRIX_CHAOS') === '1') {
            $seed = getenv('MATRIX_SEED') !== false ? (int) getenv('MATRIX_SEED') : random_int(0, PHP_INT_MAX);
            mt_srand($seed);
            $labels = array_keys($reachable);
            $picked = $labels[mt_rand(0, count($labels) - 1)];
            fwrite(STDERR, sprintf("[matrix][chaos] seed=%d picked=%s (of: %s)\n", $seed, $picked, implode(',', $labels)));
            yield $picked => [$picked, $reachable[$picked]];
            return;
        }

        foreach ($reachable as $label => $params) {
            yield $label => [$label, $params];
        }
    }

    private function ensureMysql(string $url): void
    {
        if (!preg_match('#^mysql://([^@]*)@([^/]+)/([^?]+)#', $url, $m)) {
            return;
        }
        [$user, $pass] = array_pad(explode(':', $m[1], 2), 2, '');
        $admin = DriverManager::getConnection([
            'driver' => 'pdo_mysql', 'host' => explode(':', $m[2])[0],
            'user' => $user ?: 'root', 'password' => $pass ?: '',
        ]);
        $admin->executeStatement(sprintf(
            'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4',
            str_replace('`', '', $m[3])
        ));
        $admin->close();
    }

    private function ensurePgsql(string $url): void
    {
        if (!preg_match('#^pgsql://([^@]*)@([^/]+)/([^?]+)#', $url, $m)) {
            return;
        }
        [$user, $pass] = array_pad(explode(':', $m[1], 2), 2, '');
        [$host, $port] = array_pad(explode(':', $m[2], 2), 2, '5432');
        $dbname = explode('?', $m[3])[0];
        $admin = DriverManager::getConnection([
            'driver' => 'pdo_pgsql', 'host' => $host, 'port' => (int) $port,
            'dbname' => 'postgres', 'user' => $user ?: 'postgres', 'password' => $pass ?: '',
        ]);
        $exists = $admin->fetchOne('SELECT 1 FROM pg_database WHERE datname = ?', [$dbname]);
        if (!$exists) {
            $admin->executeStatement(sprintf('CREATE DATABASE "%s"', str_replace('"', '', $dbname)));
        }
        $admin->close();
    }

    /**
     * @param array{url: string} $params
     *
     * @return array{0: OrderDraftRepository, 1: EntityManager}
     */
    private function repositoryFor(array $params): array
    {
        $conn = DriverManager::getConnection($params);
        $config = new Configuration();
        $config->setMetadataDriverImpl(new OrderDraftMappingDriver());
        $proxyDir = sys_get_temp_dir() . '/aichat_matrix_proxies';
        if (!is_dir($proxyDir)) {
            mkdir($proxyDir, 0777, true);
        }
        $config->setProxyDir($proxyDir);
        $config->setProxyNamespace('Plugin\\AiChatAssistant42\\Tests\\Matrix\\Proxies');
        $config->setAutoGenerateProxyClasses(true);
        $config->setMetadataCache(new ArrayAdapter());
        $config->setQueryCache(new ArrayAdapter());

        $em = new EntityManager($conn, $config);
        $tool = new SchemaTool($em);
        $metadata = [
            $em->getClassMetadata(OrderDraft::class),
            $em->getClassMetadata(OrderDraftItem::class),
        ];
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        $registry = $this->createMock(ManagerRegistry::class);
        $repository = new OrderDraftRepository($registry, $em);

        return [$repository, $em];
    }

    private function draft(int $customerId, string $tokenHash, DateTimeImmutable $expiresAt, int $status = OrderDraft::STATUS_PREPARED): OrderDraft
    {
        $now = new DateTimeImmutable();

        return (new OrderDraft())
            ->setCustomerId($customerId)
            ->setTokenHash($tokenHash)
            ->setPaymentId(3)
            ->setPrefId(13)
            ->setAddr01('千代田区丸の内')
            ->setAddr02('丸の内ビル')
            ->setSubtotal(1000)
            ->setDeliveryFeeTotal(0)
            ->setCharge(0)
            ->setTax(100)
            ->setTotal(1100)
            ->setExpiresAt($expiresAt)
            ->setStatus($status)
            ->setCreateDate($now)
            ->setUpdateDate($now);
    }

    /** @dataProvider provideDatabases */
    public function testFindByTokenHashForCustomerDoesNotCrossMembers(string $label, array $params): void
    {
        [$repository, $em] = $this->repositoryFor($params);

        $mine = $this->draft(10, self::HASH_A, new DateTimeImmutable('+10 minutes'));
        $other = $this->draft(20, self::HASH_B, new DateTimeImmutable('+10 minutes'));
        $em->persist($mine);
        $em->persist($other);
        $em->flush();

        $found = $repository->findByTokenHashForCustomer(self::HASH_A, 10);
        $this->assertNotNull($found, "[$label] own token");
        $this->assertSame((int) $mine->getId(), (int) $found->getId(), "[$label] id");

        $this->assertNull($repository->findByTokenHashForCustomer(self::HASH_A, 20), "[$label] other member");
        $this->assertNull($repository->findByTokenHashForCustomer(self::HASH_B, 10), "[$label] other token");
        $this->assertNull($repository->findByTokenHashForCustomer(self::HASH_C, 10), "[$label] unknown token");

        $itemA = (new OrderDraftItem())
            ->setDraft($mine)
            ->setProductClassId(1)
            ->setQuantity(2)
            ->setUnitPrice(1000);
        $itemB = (new OrderDraftItem())
            ->setDraft($mine)
            ->setProductClassId(2)
            ->setQuantity(1)
            ->setUnitPrice(500);
        $em->persist($itemA);
        $em->persist($itemB);
        $em->flush();
        $em->clear();

        $items = $repository->findItems((int) $mine->getId());
        $this->assertCount(2, $items, "[$label] items");
        $this->assertSame([1, 2], array_map(static fn (OrderDraftItem $i): int => $i->getProductClassId(), $items), "[$label] order");
        $this->assertSame((int) $mine->getId(), $items[0]->getDraftId(), "[$label] draft id");
    }

    /** @dataProvider provideDatabases */
    public function testClaimForPlacementIsExclusiveAndRespectsExpiry(string $label, array $params): void
    {
        [$repository, $em] = $this->repositoryFor($params);
        $now = new DateTimeImmutable();

        $fresh = $this->draft(10, self::HASH_A, $now->modify('+10 minutes'));
        $expired = $this->draft(10, self::HASH_B, $now->modify('-1 minute'));
        $em->persist($fresh);
        $em->persist($expired);
        $em->flush();
        $freshId = (int) $fresh->getId();
        $expiredId = (int) $expired->getId();
        $em->clear();

        $this->assertTrue($repository->claimForPlacement($freshId, $now), "[$label] first claim");
        $this->assertFalse($repository->claimForPlacement($freshId, $now), "[$label] second claim is false");
        $this->assertFalse($repository->claimForPlacement($expiredId, $now), "[$label] expired is false");

        $repository->release($freshId);
        $em->clear();
        $released = $repository->findByTokenHashForCustomer(self::HASH_A, 10);
        $this->assertNotNull($released, "[$label] released draft");
        $this->assertSame(OrderDraft::STATUS_PREPARED, $released->getStatus(), "[$label] release sets prepared");
        $this->assertTrue($repository->claimForPlacement($freshId, $now), "[$label] claim after release");

        $repository->markPlaced($freshId, $now, '1000-1', OrderDraft::CHANNEL_MCP_DIRECT);
        $em->clear();
        $placed = $repository->findByTokenHashForCustomer(self::HASH_A, 10);
        $this->assertSame(OrderDraft::STATUS_PLACED, $placed->getStatus(), "[$label] markPlaced");
        $this->assertSame('1000-1', $placed->getOrderNo(), "[$label] order_no");
        $this->assertSame(OrderDraft::CHANNEL_MCP_DIRECT, $placed->getChannel(), "[$label] channel");
        $this->assertFalse($repository->claimForPlacement($freshId, $now), "[$label] placed cannot be claimed");

        // release() は placing の行だけを戻す（placed は倒さない）
        $repository->release($freshId);
        $em->clear();
        $this->assertSame(
            OrderDraft::STATUS_PLACED,
            $repository->findByTokenHashForCustomer(self::HASH_A, 10)->getStatus(),
            "[$label] release does not revert placed"
        );
    }

    /** @dataProvider provideDatabases */
    public function testExpirePreparedForCustomerOnlyTouchesThatMember(string $label, array $params): void
    {
        [$repository, $em] = $this->repositoryFor($params);
        $expires = new DateTimeImmutable('+10 minutes');

        $em->persist($this->draft(10, self::HASH_A, $expires));
        $em->persist($this->draft(10, self::HASH_B, $expires));
        $em->persist($this->draft(20, self::HASH_C, $expires));
        $em->flush();
        $em->clear();

        $this->assertSame(2, $repository->expirePreparedForCustomer(10), "[$label] expired count");
        $em->clear();

        $this->assertSame(
            OrderDraft::STATUS_EXPIRED,
            $repository->findByTokenHashForCustomer(self::HASH_A, 10)->getStatus(),
            "[$label] A expired"
        );
        $this->assertSame(
            OrderDraft::STATUS_EXPIRED,
            $repository->findByTokenHashForCustomer(self::HASH_B, 10)->getStatus(),
            "[$label] B expired"
        );
        $this->assertSame(
            OrderDraft::STATUS_PREPARED,
            $repository->findByTokenHashForCustomer(self::HASH_C, 20)->getStatus(),
            "[$label] other member untouched"
        );
    }
}

/**
 * テスト用の ORM メタデータ。マイグレーションの列・索引・照合と揃える。
 */
final class OrderDraftMappingDriver implements MappingDriver
{
    public function loadMetadataForClass($className, PersistenceClassMetadata $metadata)
    {
        if (!$metadata instanceof OrmClassMetadata) {
            return;
        }

        if ($className === OrderDraft::class) {
            $builder = new ClassMetadataBuilder($metadata);
            $builder->setTable('plg_ai_chat_assistant_order_draft');
            $builder->addUniqueConstraint(['token_hash'], 'uniq_order_draft_token');
            $builder->addIndex(['customer_id'], 'idx_order_draft_customer');
            $builder->addIndex(['order_no'], 'idx_order_draft_order_no');
            $builder->createField('id', 'integer')
                ->makePrimaryKey()
                ->generatedValue('IDENTITY')
                ->option('unsigned', true)
                ->build();
            $builder->createField('customer_id', 'integer')->option('unsigned', true)->build();
            // 照合順序はマイグレーション（MySQL のみ utf8mb4_bin）側で指定する。
            // Entity に collation を宣言すると SQLite / PostgreSQL の schema 同期が
            // 存在しない照合順序を出力して失敗する。
            $builder->createField('token_hash', 'string')->length(64)->build();
            $builder->createField('payment_id', 'integer')->option('unsigned', true)->build();
            $builder->createField('pref_id', 'integer')->option('unsigned', true)->build();
            $builder->createField('addr01', 'string')->length(255)->build();
            $builder->createField('addr02', 'string')->length(255)->nullable()->build();
            foreach (['subtotal', 'delivery_fee_total', 'charge', 'tax', 'total'] as $field) {
                $builder->createField($field, 'decimal')
                    ->precision(12)
                    ->scale(2)
                    ->option('default', 0)
                    ->build();
            }
            $builder->createField('expires_at', 'datetimetz')->build();
            $builder->createField('status', 'smallint')->option('default', 1)->build();
            $builder->createField('order_no', 'string')->length(255)->nullable()->build();
            $builder->createField('channel', 'string')->length(16)->nullable()->build();
            $builder->createField('create_date', 'datetimetz')->build();
            $builder->createField('update_date', 'datetimetz')->build();

            return;
        }

        if ($className === OrderDraftItem::class) {
            $builder = new ClassMetadataBuilder($metadata);
            $builder->setTable('plg_ai_chat_assistant_order_draft_item');
            $builder->addIndex(['draft_id'], 'idx_order_draft_item_draft');
            $builder->createField('id', 'integer')
                ->makePrimaryKey()
                ->generatedValue('IDENTITY')
                ->option('unsigned', true)
                ->build();
            $builder->createManyToOne('draft', OrderDraft::class)
                ->addJoinColumn('draft_id', 'id', false)
                ->build();
            $builder->createField('product_class_id', 'integer')->option('unsigned', true)->build();
            $builder->createField('quantity', 'decimal')
                ->precision(12)
                ->scale(2)
                ->option('default', 0)
                ->build();
            $builder->createField('unit_price', 'decimal')
                ->precision(12)
                ->scale(2)
                ->option('default', 0)
                ->build();
        }
    }

    public function getAllClassNames()
    {
        return [OrderDraft::class, OrderDraftItem::class];
    }

    public function isTransient($className)
    {
        return !in_array($className, $this->getAllClassNames(), true);
    }
}
