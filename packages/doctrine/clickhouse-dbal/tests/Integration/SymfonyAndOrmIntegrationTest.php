<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Integration;

use ClickHouse\DBAL\ClickHouseConnection;
use ClickHouse\DBAL\Tests\Fixtures\Symfony\Entity\Event;
use ClickHouse\DBAL\Tests\Fixtures\Symfony\Entity\GeoRecord;
use ClickHouse\DBAL\Tests\Fixtures\Symfony\Service\EventAnalytics;
use ClickHouse\DBAL\Tests\Fixtures\Symfony\TestKernel;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Filesystem\Filesystem;

final class SymfonyAndOrmIntegrationTest extends IntegrationTestCase
{
    private ?TestKernel $kernel = null;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        $params = $this->connectionParams();
        $envMap = [
            'CLICKHOUSE_HOST' => (string) $params['host'],
            'CLICKHOUSE_PORT' => (string) $params['port'],
            'CLICKHOUSE_DATABASE' => (string) $params['dbname'],
            'CLICKHOUSE_USERNAME' => (string) $params['user'],
            'CLICKHOUSE_PASSWORD' => (string) $params['password'],
        ];

        foreach ($envMap as $key => $value) {
            $this->savedEnv[$key] = getenv($key);
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        $this->kernel = new TestKernel('test', false);
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        if ($this->kernel !== null) {
            $tempDir = $this->kernel->getTempDir();
            $this->kernel->shutdown();
            (new Filesystem)->remove($tempDir);
            $this->kernel = null;
        }

        foreach ($this->savedEnv as $key => $previous) {
            if ($previous === false) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("{$key}={$previous}");
                $_ENV[$key] = $previous;
                $_SERVER[$key] = $previous;
            }
        }

        parent::tearDown();
    }

    public function test_symfony_doctrine_bundle_wires_connection_and_service_examples(): void
    {
        self::assertNotNull($this->kernel);
        $container = $this->kernel->getContainer();

        $registry = $container->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        $connection = $registry->getConnection('clickhouse');
        self::assertInstanceOf(ClickHouseConnection::class, $connection);
        self::assertSame('4', (string) $connection->fetchOne("SELECT getSetting('max_threads')"));
        self::assertSame('1', (string) $connection->fetchOne("SELECT getSetting('async_insert')"));

        $analytics = $container->get(EventAnalytics::class);
        self::assertInstanceOf(EventAnalytics::class, $analytics);

        $table = $this->uniqueTableName('sf_service_events');

        try {
            $connection->executeStatement(
                "CREATE TABLE `{$table}` (id UUID, site_id UInt64, path String, occurred_at DateTime64(3)) ENGINE = MergeTree() ORDER BY (site_id, occurred_at, id)"
            );

            $written = $analytics->ingest([
                [
                    'id' => '550e8400-e29b-41d4-a716-446655440001',
                    'site_id' => 7,
                    'path' => '/home',
                    'occurred_at' => '2026-07-04 12:00:00.000',
                ],
                [
                    'id' => '550e8400-e29b-41d4-a716-446655440002',
                    'site_id' => 7,
                    'path' => '/home',
                    'occurred_at' => '2026-07-04 12:01:00.000',
                ],
                [
                    'id' => '550e8400-e29b-41d4-a716-446655440003',
                    'site_id' => 7,
                    'path' => '/pricing',
                    'occurred_at' => '2026-07-04 12:02:00.000',
                ],
                [
                    'id' => '550e8400-e29b-41d4-a716-446655440004',
                    'site_id' => 99,
                    'path' => '/other',
                    'occurred_at' => '2026-07-04 12:03:00.000',
                ],
            ], $table);

            self::assertSame(4, $written);

            $top = $analytics->topPaths(7, 10, $table);
            self::assertSame([
                ['path' => '/home', 'views' => 2],
                ['path' => '/pricing', 'views' => 1],
            ], $top);
        } finally {
            $connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    public function test_symfony_doctrine_orm_creates_schema_persists_flushes_and_queries_entities(): void
    {
        self::assertNotNull($this->kernel);
        $registry = $this->kernel->getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        $em = $registry->getManager('clickhouse');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        $connection = $em->getConnection();
        self::assertInstanceOf(ClickHouseConnection::class, $connection);

        $eventMeta = $em->getClassMetadata(Event::class);
        $geoMeta = $em->getClassMetadata(GeoRecord::class);
        $schemaTool = new SchemaTool($em);

        $ddl = $schemaTool->getCreateSchemaSql([$eventMeta, $geoMeta]);
        self::assertCount(2, $ddl);
        self::assertStringContainsString('ENGINE = MergeTree()', $ddl[0]);
        self::assertStringContainsString('PARTITION BY toYYYYMM(occurred_at)', $ddl[0]);
        self::assertStringContainsString('ORDER BY (`site_id`, `occurred_at`, `id`)', $ddl[0]);

        $connection->executeStatement('DROP TABLE IF EXISTS `dbal_test_symfony_events`');
        $connection->executeStatement('DROP TABLE IF EXISTS `dbal_test_symfony_geo_records`');

        try {
            $schemaTool->createSchema([$eventMeta, $geoMeta]);

            $event1 = new Event;
            $event1->id = '11111111-2222-4333-8444-555555555551';
            $event1->siteId = '18446744073709551610';
            $event1->path = '/docs';
            $event1->occurredAt = new DateTimeImmutable('2026-07-04 10:20:30.456', new DateTimeZone('UTC'));

            $event2 = new Event;
            $event2->id = '11111111-2222-4333-8444-555555555552';
            $event2->siteId = 42;
            $event2->path = '/pricing';
            $event2->occurredAt = new DateTimeImmutable('2026-07-04 11:00:00.123', new DateTimeZone('UTC'));

            $geo = new GeoRecord;
            $geo->id = '22222222-3333-4444-8555-666666666661';
            $geo->createdAt = new DateTimeImmutable('2026-07-04 15:00:00', new DateTimeZone('UTC'));
            $geo->payload = ['source' => 'orm', 'nested' => ['ok' => true]];
            $geo->location = [-23.5505, -46.6333];

            $em->persist($event1);
            $em->persist($event2);
            $em->persist($geo);
            $em->flush();
            $em->clear();

            // Primary-key lookup via EntityManager::find()
            $loadedEvent = $em->find(Event::class, $event1->id);
            self::assertInstanceOf(Event::class, $loadedEvent);
            self::assertSame('18446744073709551610', (string) $loadedEvent->siteId);
            self::assertSame('/docs', $loadedEvent->path);
            self::assertSame('2026-07-04 10:20:30.456', substr($loadedEvent->occurredAt->format('Y-m-d H:i:s.u'), 0, 23));

            // DQL query with ordering and parameters
            /** @var list<Event> $events */
            $events = $em->createQuery(
                'SELECT e FROM '.Event::class.' e WHERE e.path IN (:paths) ORDER BY e.occurredAt ASC'
            )
                ->setParameter('paths', ['/docs', '/pricing'])
                ->getResult();

            self::assertCount(2, $events);
            self::assertSame('/docs', $events[0]->path);
            self::assertSame('/pricing', $events[1]->path);

            // ORM hydration of DateTime (int timestamp from pdo_clickhouse), native JSON (toJSONString), and Point (JSONExtract)
            $loadedGeo = $em->find(GeoRecord::class, $geo->id);
            self::assertInstanceOf(GeoRecord::class, $loadedGeo);
            self::assertSame($geo->createdAt->getTimestamp(), $loadedGeo->createdAt->getTimestamp());
            self::assertSame(['nested' => ['ok' => true], 'source' => 'orm'], $loadedGeo->payload);
            self::assertEqualsWithDelta(-23.5505, $loadedGeo->location[0], 0.0001);
            self::assertEqualsWithDelta(-46.6333, $loadedGeo->location[1], 0.0001);
        } finally {
            $connection->executeStatement('DROP TABLE IF EXISTS `dbal_test_symfony_events`');
            $connection->executeStatement('DROP TABLE IF EXISTS `dbal_test_symfony_geo_records`');
        }
    }
}
