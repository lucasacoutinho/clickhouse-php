<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Integration;

use ClickHouse\DBAL\ClickHouseConnection;
use ClickHouse\DBAL\Driver;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

abstract class IntegrationTestCase extends TestCase
{
    /** @var list<string> */
    private array $createdTables = [];

    /** @var list<string> */
    private array $createdViews = [];

    private ?ClickHouseConnection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('clickhouse') || ! extension_loaded('pdo_clickhouse')) {
            self::markTestSkipped('ext-clickhouse and ext-pdo_clickhouse are required for integration tests.');
        }
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            foreach (array_reverse($this->createdViews) as $view) {
                $this->connection->executeStatement('DROP VIEW IF EXISTS `'.$view.'`');
            }
            foreach (array_reverse($this->createdTables) as $table) {
                $this->connection->executeStatement('DROP TABLE IF EXISTS `'.$table.'`');
            }
            $this->connection->close();
            $this->connection = null;
        }

        $this->createdTables = [];
        $this->createdViews = [];

        parent::tearDown();
    }

    /** @param array<string, mixed> $overrides */
    protected function connection(array $overrides = [], ?Configuration $configuration = null): ClickHouseConnection
    {
        if ($overrides === [] && $configuration === null && $this->connection !== null) {
            return $this->connection;
        }

        /** @var array<string, mixed> $params */
        $params = array_merge($this->connectionParams(), [
            'wrapperClass' => ClickHouseConnection::class,
        ], $overrides);

        /** @var ClickHouseConnection $conn */
        $conn = DriverManager::getConnection($params, $configuration);

        if ($overrides === [] && $configuration === null) {
            $this->connection = $conn;
        }

        return $conn;
    }

    /** @param array<string, mixed> $overrides */
    protected function plainConnection(array $overrides = [], ?Configuration $configuration = null): Connection
    {
        /** @var array<string, mixed> $params */
        $params = array_merge($this->connectionParams(), $overrides);

        return DriverManager::getConnection($params, $configuration);
    }

    /** @return array<string, mixed> */
    protected function connectionParams(): array
    {
        return [
            'driverClass' => Driver::class,
            'host' => getenv('CLICKHOUSE_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('CLICKHOUSE_PORT') ?: 9000),
            'dbname' => getenv('CLICKHOUSE_DATABASE') ?: 'default',
            'user' => getenv('CLICKHOUSE_USERNAME') ?: 'default',
            'password' => getenv('CLICKHOUSE_PASSWORD') !== false ? (string) getenv('CLICKHOUSE_PASSWORD') : '',
        ];
    }

    protected function uniqueTableName(string $prefix = 'dbal_test'): string
    {
        $name = sprintf('%s_%s', $prefix, bin2hex(random_bytes(6)));
        $this->createdTables[] = $name;

        return $name;
    }

    protected function uniqueViewName(string $prefix = 'dbal_view'): string
    {
        $name = sprintf('%s_%s', $prefix, bin2hex(random_bytes(6)));
        $this->createdViews[] = $name;

        return $name;
    }
}
