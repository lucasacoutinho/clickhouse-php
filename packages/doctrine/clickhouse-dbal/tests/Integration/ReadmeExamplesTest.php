<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Integration;

use ClickHouse\DBAL\Support\ClickHouseValue;
use ClickHouse\DBAL\Types\ClickHouseTypes;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * Executes the standalone DBAL examples from the root and package READMEs
 * verbatim against a live ClickHouse server.
 */
final class ReadmeExamplesTest extends IntegrationTestCase
{
    public function test_root_and_package_readme_first_query_examples(): void
    {
        $conn = $this->connection();

        // Package README: Run your first query
        $tables = $conn->createQueryBuilder()
            ->select('name')
            ->from('system.tables')
            ->where('database = :database')
            ->setParameter('database', 'system')
            ->orderBy('name')
            ->fetchFirstColumn();

        self::assertContains('tables', $tables);

        // Root README: Doctrine DBAL example
        $functions = $conn->createQueryBuilder()
            ->select('name')
            ->from('system.functions')
            ->where('is_aggregate = :aggregate')
            ->andWhere('name LIKE :prefix')
            ->setParameter('aggregate', 1, ParameterType::INTEGER)
            ->setParameter('prefix', 'quantile%')
            ->orderBy('name')
            ->fetchFirstColumn();

        self::assertContains('quantileExact', $functions);

        // Package README: ArrayParameterType example
        $rows = $conn->fetchAllAssociative(
            'SELECT number FROM numbers(10) WHERE number IN (:ids) ORDER BY number',
            ['ids' => [2, 5, 7]],
            ['ids' => ArrayParameterType::INTEGER],
        );

        self::assertSame([['number' => 2], ['number' => 5], ['number' => 7]], $rows);
    }

    public function test_package_readme_schema_query_builder_and_insert_examples(): void
    {
        $config = new Configuration;
        ClickHouseTypes::register($config);

        $conn = $this->connection([], $config);
        $tableName = $this->uniqueTableName('readme_events');

        try {
            // Package README: Schema management example
            $table = new Table($tableName);
            $table->addColumn('tenant_id', Types::INTEGER, ['unsigned' => true]);
            $table->addColumn('id', Types::BIGINT, ['unsigned' => true]);
            $table->addColumn('note', Types::STRING, ['notnull' => false, 'comment' => 'Optional note']);
            $table->addColumn('occurred_at', Types::DATETIME_IMMUTABLE);
            $table->setPrimaryKey(['tenant_id', 'id']);
            $table->addIndex(['note'], 'idx_note', [], ['type' => 'bloom_filter(0.01)', 'granularity' => 2]);
            $table->addOption('engine', 'ReplacingMergeTree()');
            $table->addOption('partition_by', 'toYYYYMM(occurred_at)');
            $table->addOption('order_by', ['tenant_id', 'id', 'occurred_at']);
            $table->addOption('projections', [
                'events_by_tenant' => 'SELECT tenant_id, count() GROUP BY tenant_id',
            ]);
            $table->addOption('settings', [
                'index_granularity' => 8192,
                'deduplicate_merge_projection_mode' => 'rebuild',
            ]);

            $conn->createSchemaManager()->createTable($table);

            // Package README: insertBatch with async_insert + withFill time-series streaming
            $written = $conn->insertBatch(
                "`{$tableName}`",
                [
                    ['tenant_id' => 1, 'id' => 1, 'note' => 'first', 'occurred_at' => '2026-07-01 00:15:00'],
                    ['tenant_id' => 1, 'id' => 2, 'note' => 'second', 'occurred_at' => '2026-07-01 00:45:00'],
                    ['tenant_id' => 1, 'id' => 3, 'note' => null, 'occurred_at' => '2026-07-01 02:10:00'],
                ],
                chunkSize: 10_000,
                async: true,
                waitForAsync: true,
            );
            self::assertSame(3, $written);

            $hourly = iterator_to_array(
                $conn->createQueryBuilder()
                    ->select('toStartOfHour(occurred_at) AS bucket', 'count() AS hits')
                    ->from("`{$tableName}`")
                    ->groupBy('bucket')
                    ->orderBy('bucket', 'ASC')
                    ->withFill(
                        from: "toDateTime('2026-07-01 00:00:00')",
                        to: "toDateTime('2026-07-01 03:00:00')",
                        step: 'INTERVAL 1 HOUR',
                        interpolate: ['hits' => '0'],
                    )
                    ->streamAssociative('hourly-export'),
            );

            self::assertCount(3, $hourly);
            self::assertSame(2, (int) $hourly[0]['hits']);
            self::assertSame(0, (int) $hourly[1]['hits']);
            self::assertSame(1, (int) $hourly[2]['hits']);
            self::assertSame('hourly-export', $conn->lastQueryStats()['query_id']);

            // Package README: ClickHouseValue composite literals example
            $compositeTable = $this->uniqueTableName('readme_composite');
            try {
                $conn->executeStatement(
                    "CREATE TABLE `{$compositeTable}` (id UInt64, tags Array(String), attrs Map(String, String), coords Tuple(Float64, Float64)) ENGINE = MergeTree() ORDER BY id"
                );
                $conn->executeStatement(sprintf(
                    'INSERT INTO `%s` (id, tags, attrs, coords) VALUES (1, %s, %s, %s)',
                    $compositeTable,
                    ClickHouseValue::array(['web', 'paid']),
                    ClickHouseValue::map(['country' => 'BR']),
                    ClickHouseValue::tuple(-23.55, -46.63),
                ));

                $row = $conn->fetchAssociative("SELECT tags, attrs, coords FROM `{$compositeTable}` WHERE id = 1");
                self::assertSame([
                    'tags' => ['web', 'paid'],
                    'attrs' => ['country' => 'BR'],
                    'coords' => [-23.55, -46.63],
                ], $row);
            } finally {
                $conn->executeStatement("DROP TABLE IF EXISTS `{$compositeTable}`");
            }
        } finally {
            $conn->executeStatement("DROP TABLE IF EXISTS `{$tableName}`");
            $conn->close();
        }
    }
}
