<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Driver;

use ClickHouse\DBAL\Driver\DsnBuilder;
use ClickHouse\DBAL\Exception\InvalidConfigurationException;
use PHPUnit\Framework\TestCase;

final class DsnBuilderTest extends TestCase
{
    public function test_builds_default_dsn(): void
    {
        self::assertSame(
            'clickhouse:host=127.0.0.1;port=9000;dbname=default',
            DsnBuilder::build([]),
        );
    }

    public function test_builds_full_dsn_with_top_level_and_driver_options(): void
    {
        $dsn = DsnBuilder::build([
            'host' => 'ch.internal',
            'port' => 9440,
            'dbname' => 'analytics',
            'driverOptions' => [
                'compression' => 'ZSTD',
                'max_buffered_rows' => 50_000,
                'max_buffered_bytes' => 16_777_216,
                'recv_timeout_ms' => 5000,
                'send_timeout_ms' => 2500,
                'ssl' => true,
                'skip_verify' => false,
                'ca_file' => '/etc/ssl/ch-ca.pem',
                'client_cert' => '/etc/ssl/client.crt',
                'client_key' => '/etc/ssl/client.key',
            ],
        ]);

        self::assertSame(
            'clickhouse:host=ch.internal;port=9440;dbname=analytics'
            .';compression=zstd'
            .';max_buffered_rows=50000'
            .';max_buffered_bytes=16777216'
            .';recv_timeout_ms=5000'
            .';send_timeout_ms=2500'
            .';ssl=true'
            .';ca_file=/etc/ssl/ch-ca.pem'
            .';client_cert=/etc/ssl/client.crt'
            .';client_key=/etc/ssl/client.key',
            $dsn,
        );
    }

    public function test_supports_standard_dbal_tls_aliases_and_implicit_ssl(): void
    {
        $dsn = DsnBuilder::build([
            'host' => 'cloud.clickhouse.tech',
            'port' => 9440,
            'ssl_ca' => '/ca.pem',
            'ssl_capath' => '/certs',
            'ssl_skip_verify' => true,
        ]);

        self::assertStringContainsString(';ssl=true;skip_verify=true;ca_path=/certs;ca_file=/ca.pem', $dsn);
    }

    public function test_rejects_semicolon_in_host(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        DsnBuilder::build(['host' => '127.0.0.1;ssl=false']);
    }

    public function test_rejects_out_of_range_port(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        DsnBuilder::build(['port' => 70000]);
    }

    public function test_rejects_invalid_compression(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        DsnBuilder::build(['compression' => 'gzip']);
    }

    public function test_rejects_client_cert_without_client_key(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        DsnBuilder::build(['client_cert' => '/client.crt']);
    }

    public function test_rejects_zero_max_buffered_rows(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        DsnBuilder::build(['max_buffered_rows' => 0]);
    }

    public function test_rejects_negative_recv_timeout(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        DsnBuilder::build(['recv_timeout_ms' => -1]);
    }

    public function test_validates_transaction_mode(): void
    {
        self::assertSame('throw', DsnBuilder::transactionMode([]));
        self::assertSame('passthrough', DsnBuilder::transactionMode(['transactions' => 'passthrough']));
        self::assertSame('passthrough', DsnBuilder::transactionMode(['driverOptions' => ['transactions' => 'passthrough']]));

        $this->expectException(InvalidConfigurationException::class);
        DsnBuilder::transactionMode(['transactions' => 'invalid']);
    }

    public function test_validates_cluster_nodes_and_retry_config(): void
    {
        self::assertSame([], DsnBuilder::clusterNodes([]));

        $nodes = DsnBuilder::clusterNodes([
            'dbname' => 'analytics',
            'driverOptions' => [
                'compression' => 'lz4',
                'cluster' => [
                    ['host' => 'ch-1', 'port' => 9000],
                    ['host' => 'ch-2', 'port' => 9440, 'ssl' => true],
                ],
            ],
        ]);

        self::assertCount(2, $nodes);
        self::assertSame('ch-1', $nodes[0]['host']);
        self::assertSame('analytics', $nodes[1]['dbname']);
        self::assertTrue($nodes[1]['ssl']);

        self::assertSame(
            ['retries' => 0, 'backoffMs' => 100, 'retryWrites' => false],
            DsnBuilder::retryConfig([]),
        );
        self::assertSame(
            ['retries' => 3, 'backoffMs' => 250, 'retryWrites' => true],
            DsnBuilder::retryConfig([
                'driverOptions' => [
                    'retries' => 3,
                    'retry_backoff_ms' => 250,
                    'retry_writes' => true,
                ],
            ]),
        );

        try {
            DsnBuilder::clusterNodes(['cluster' => []]);
            self::fail('Expected InvalidConfigurationException for empty cluster.');
        } catch (InvalidConfigurationException) {
            self::assertTrue(true);
        }

        try {
            DsnBuilder::clusterNodes(['cluster' => [['port' => 9000]]]);
            self::fail('Expected InvalidConfigurationException for node without host.');
        } catch (InvalidConfigurationException) {
            self::assertTrue(true);
        }

        $this->expectException(InvalidConfigurationException::class);
        DsnBuilder::retryConfig(['retries' => 101]);
    }
}
