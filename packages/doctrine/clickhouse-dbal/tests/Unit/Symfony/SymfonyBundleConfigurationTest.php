<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Symfony;

use ClickHouse\DBAL\ClickHouseConnection;
use ClickHouse\DBAL\Tests\Fixtures\Symfony\Entity\Event;
use ClickHouse\DBAL\Tests\Fixtures\Symfony\Entity\GeoRecord;
use ClickHouse\DBAL\Tests\Fixtures\Symfony\Service\EventAnalytics;
use ClickHouse\DBAL\Tests\Fixtures\Symfony\TestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SymfonyBundleConfigurationTest extends TestCase
{
    private ?TestKernel $kernel = null;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        $envMap = [
            'CLICKHOUSE_HOST' => '127.0.0.1',
            'CLICKHOUSE_PORT' => '9000',
            'CLICKHOUSE_DATABASE' => 'default',
            'CLICKHOUSE_USERNAME' => 'default',
            'CLICKHOUSE_PASSWORD' => '',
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
    }

    public function test_symfony_container_compiles_doctrine_dbal_orm_and_service_wiring_offline(): void
    {
        self::assertNotNull($this->kernel);
        $container = $this->kernel->getContainer();

        $registry = $container->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        $connection = $registry->getConnection('clickhouse');
        self::assertInstanceOf(ClickHouseConnection::class, $connection);

        $analytics = $container->get(EventAnalytics::class);
        self::assertInstanceOf(EventAnalytics::class, $analytics);

        $em = $registry->getManager('clickhouse');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        $schemaTool = new SchemaTool($em);
        $ddl = $schemaTool->getCreateSchemaSql([
            $em->getClassMetadata(Event::class),
            $em->getClassMetadata(GeoRecord::class),
        ]);

        self::assertSame([
            'CREATE TABLE dbal_test_symfony_events (id UUID, site_id UInt64, path String, occurred_at DateTime64(3))'
            .' ENGINE = MergeTree() PARTITION BY toYYYYMM(occurred_at) ORDER BY (`site_id`, `occurred_at`, `id`)',
            'CREATE TABLE dbal_test_symfony_geo_records (id UUID, createdAt DateTime, payload JSON, location Point)'
            .' ENGINE = MergeTree() PRIMARY KEY (id) ORDER BY (`id`)',
        ], $ddl);
    }
}
