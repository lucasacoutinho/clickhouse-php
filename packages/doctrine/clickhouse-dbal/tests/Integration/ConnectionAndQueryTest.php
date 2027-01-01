<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Integration;

use ClickHouse\DBAL\Driver\Result as ClickHouseDriverResult;
use ClickHouse\DBAL\Exception\TransactionsNotSupportedException;
use ClickHouse\DBAL\Query\ClickHouseQueryBuilder;
use ClickHouse\DBAL\Support\ClickHouseValue;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\SyntaxErrorException;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Generator;

final class ConnectionAndQueryTest extends IntegrationTestCase
{
    public function test_plain_dbal_connection_queries_and_parameters_work(): void
    {
        $conn = $this->plainConnection([
            'driverOptions' => [
                'compression' => 'lz4',
                'settings' => [
                    'max_threads' => 2,
                ],
            ],
        ]);

        try {
            self::assertSame('default', $conn->getDatabase());
            self::assertNotSame('', $conn->getServerVersion());
            self::assertSame('2', (string) $conn->fetchOne("SELECT getSetting('max_threads')"));

            $row = $conn->fetchAssociative(
                'SELECT ? AS i, ? AS b, ? AS n, ? AS s',
                [42, true, null, "it's ok"],
                [ParameterType::INTEGER, ParameterType::BOOLEAN, ParameterType::NULL, ParameterType::STRING],
            );

            self::assertSame([
                'i' => 42,
                'b' => 1,
                'n' => null,
                's' => "it's ok",
            ], $row);

            $named = $conn->fetchAllAssociative(
                'SELECT number FROM numbers(10) WHERE number IN (:ids) ORDER BY number',
                ['ids' => [2, 5, 7]],
                ['ids' => ArrayParameterType::INTEGER],
            );
            self::assertSame([['number' => 2], ['number' => 5], ['number' => 7]], $named);
        } finally {
            $conn->close();
        }
    }

    public function test_query_builder_insert_update_and_delete_work(): void
    {
        $conn = $this->connection();
        $table = $this->uniqueTableName('events');

        $conn->executeStatement(
            "CREATE TABLE `{$table}` (id UInt64, name String, active Bool, note Nullable(String)) ENGINE = MergeTree() ORDER BY id"
        );

        $conn->insert("`{$table}`", ['id' => 1, 'name' => 'alpha', 'active' => true, 'note' => null], [
            'id' => ParameterType::INTEGER,
            'name' => ParameterType::STRING,
            'active' => ParameterType::BOOLEAN,
            'note' => ParameterType::NULL,
        ]);
        $conn->insert("`{$table}`", ['id' => 2, 'name' => 'beta', 'active' => false, 'note' => 'second'], [
            'id' => ParameterType::INTEGER,
            'name' => ParameterType::STRING,
            'active' => ParameterType::BOOLEAN,
            'note' => ParameterType::STRING,
        ]);

        $qb = $conn->createQueryBuilder();
        $rows = $qb
            ->select('id', 'name', 'active', 'note')
            ->from("`{$table}`")
            ->where('id >= :minId')
            ->setParameter('minId', 1, ParameterType::INTEGER)
            ->orderBy('id', 'ASC')
            ->setMaxResults(10)
            ->fetchAllAssociative();

        self::assertCount(2, $rows);
        self::assertSame('alpha', $rows[0]['name']);
        self::assertTrue($rows[0]['active']);
        self::assertNull($rows[0]['note']);

        // Synchronous mutation update
        $conn->updateMutation(
            "`{$table}`",
            ['name' => 'alpha-updated'],
            ['id' => 1],
            ['name' => ParameterType::STRING, 'id' => ParameterType::INTEGER],
            sync: true,
        );
        self::assertSame(
            'alpha-updated',
            $conn->fetchOne("SELECT name FROM `{$table}` WHERE id = ?", [1], [ParameterType::INTEGER]),
        );

        // Lightweight delete
        $conn->delete("`{$table}`", ['id' => 2], ['id' => ParameterType::INTEGER]);
        self::assertSame(1, (int) $conn->fetchOne("SELECT count() FROM `{$table}`"));

        // Classic mutation delete
        $conn->deleteMutation("`{$table}`", ['id' => 1], ['id' => ParameterType::INTEGER], sync: true);
        self::assertSame(0, (int) $conn->fetchOne("SELECT count() FROM `{$table}`"));
    }

    public function test_platform_sql_expressions_execute_on_live_click_house(): void
    {
        $conn = $this->connection();
        $platform = $conn->getDatabasePlatform();

        self::assertSame(4, (int) $conn->fetchOne('SELECT '.$platform->getLengthExpression("'café'")));
        self::assertSame(4, (int) $conn->fetchOne('SELECT '.$platform->getLocateExpression("'abcdef'", "'def'")));
        self::assertSame(5, (int) $conn->fetchOne('SELECT '.$platform->getLocateExpression("'ababa'", "'a'", '4')));
        self::assertSame(0, (int) $conn->fetchOne('SELECT '.$platform->getLocateExpression("'ababa'", "'z'", '2')));
        self::assertSame('bcd', $conn->fetchOne('SELECT '.$platform->getSubstringExpression("'abcdef'", '2', '3')));
        self::assertSame('hello world', $conn->fetchOne('SELECT '.$platform->getConcatExpression("'hello'", "' '", "'world'")));
        self::assertSame(5, (int) $conn->fetchOne('SELECT '.$platform->getDateDiffExpression("toDate('2026-01-10')", "toDate('2026-01-05')")));
        self::assertSame('2026-01-12', $conn->fetchOne('SELECT '.$platform->getDateAddDaysExpression("toDate('2026-01-05')", '7')));
        self::assertSame('2026-01-02', $conn->fetchOne('SELECT '.$platform->getDateSubDaysExpression("toDate('2026-01-05')", '3')));
        self::assertSame(2, (int) $conn->fetchOne('SELECT '.$platform->getBitAndComparisonExpression('6', '3')));
        self::assertSame(7, (int) $conn->fetchOne('SELECT '.$platform->getBitOrComparisonExpression('6', '3')));
        self::assertSame(1, (int) $conn->fetchOne('SELECT '.$platform->getModExpression('10', '3')));

        $unionSql = 'SELECT 1 AS n '.$platform->getUnionDistinctSQL().' SELECT 1 AS n '.$platform->getUnionDistinctSQL().' SELECT 2 AS n ORDER BY n';
        self::assertSame([1, 2], $conn->fetchFirstColumn($unionSql));
    }

    public function test_streaming_cursor_bypasses_buffered_limit_and_handles_early_break(): void
    {
        $conn = $this->connection([
            'driverOptions' => [
                'max_buffered_rows' => 50,
            ],
        ]);

        try {
            $count = 0;
            foreach ($conn->streamAssociative('SELECT number FROM numbers(:n)', ['n' => 500], ['n' => ParameterType::INTEGER], 'stream-full') as $row) {
                $count++;
                if ($count === 1) {
                    self::assertSame(0, $row['number']);
                }
            }
            self::assertSame(500, $count);
            self::assertSame('stream-full', $conn->lastQueryStats()['query_id']);

            // Early break must cancel/close cursor so connection remains reusable
            $seen = [];
            foreach ($conn->streamNumeric('SELECT number FROM numbers(10000)') as $row) {
                $seen[] = $row[0];
                if (count($seen) === 5) {
                    break;
                }
            }
            self::assertSame([0, 1, 2, 3, 4], $seen);
            self::assertSame(1, (int) $conn->fetchOne('SELECT 1'));
        } finally {
            $conn->close();
        }
    }

    public function test_query_id_scoping_and_query_stats(): void
    {
        $conn = $this->connection();

        $outerSeen = $conn->withQueryId('outer-query-id', function ($c): string {
            $outer = (string) $c->fetchOne('SELECT queryID()');
            $inner = $c->withQueryId('inner-query-id', fn ($nested): string => (string) $nested->fetchOne('SELECT queryID()'));
            self::assertSame('inner-query-id', $inner);
            self::assertSame('outer-query-id', $c->getQueryId());

            return $outer;
        });

        self::assertSame('outer-query-id', $outerSeen);
        self::assertSame('', $conn->getQueryId());

        $stats = $conn->lastQueryStats();
        self::assertArrayHasKey('query_id', $stats);
        self::assertArrayHasKey('rows', $stats);
        self::assertArrayHasKey('bytes', $stats);
    }

    public function test_native_block_insert_and_composite_literals(): void
    {
        $conn = $this->connection();
        $table = $this->uniqueTableName('blocks');

        $conn->executeStatement(
            "CREATE TABLE `{$table}` (id UInt64, amount Decimal(12, 2), tags Array(String), attrs Map(String, String), label Nullable(String)) ENGINE = MergeTree() ORDER BY id"
        );

        $written = $conn->insertNativeBlock(
            $table,
            [
                'id' => 'UInt64',
                'amount' => 'Decimal(12, 2)',
                'tags' => 'Array(String)',
                'attrs' => 'Map(String, String)',
                'label' => 'Nullable(String)',
            ],
            [
                ['id' => 1, 'amount' => '123.45', 'tags' => ['web', 'paid'], 'attrs' => ['env' => 'prod'], 'label' => 'first'],
                ['id' => 2, 'amount' => '0.50', 'tags' => [], 'attrs' => [], 'label' => null],
                ['id' => 3, 'amount' => '99.00', 'tags' => ['cli'], 'attrs' => ['region' => 'sa'], 'label' => 'third'],
            ],
            chunkSize: 2,
            settings: ['max_threads' => 1],
        );

        self::assertSame(3, $written);

        // Also test SQL literal helper
        $conn->executeStatement(sprintf(
            "INSERT INTO `%s` (id, amount, tags, attrs, label) VALUES (4, 10.00, %s, %s, 'fourth')",
            $table,
            ClickHouseValue::array(['sql', 'literal']),
            ClickHouseValue::map(['src' => 'sql']),
        ));

        $rows = $conn->fetchAllAssociative("SELECT id, amount, tags, attrs, label FROM `{$table}` ORDER BY id");
        self::assertCount(4, $rows);
        self::assertSame('123.45', $rows[0]['amount']);
        self::assertSame(['web', 'paid'], $rows[0]['tags']);
        self::assertSame(['env' => 'prod'], $rows[0]['attrs']);
        self::assertNull($rows[1]['label']);
        self::assertSame(['sql', 'literal'], $rows[3]['tags']);
    }

    public function test_driver_result_column_metadata(): void
    {
        $conn = $this->connection();
        $driverConn = $conn->getDriver()->connect($this->connectionParams());
        $result = $driverConn->query("SELECT toUInt64(1) AS id, toNullable('hi') AS note");

        self::assertInstanceOf(ClickHouseDriverResult::class, $result);
        self::assertSame(2, $result->columnCount());
        self::assertSame('id', $result->getColumnName(0));
        self::assertSame('UInt64', $result->getColumnNativeType(0));
        self::assertSame('note', $result->getColumnName(1));
        self::assertSame('Nullable(String)', $result->getColumnNativeType(1));
        $result->free();
    }

    public function test_transactions_throw_cleanly(): void
    {
        $conn = $this->connection();

        try {
            $conn->beginTransaction();
            self::fail('Expected TransactionsNotSupportedException');
        } catch (TransactionsNotSupportedException) {
            self::assertSame(0, $conn->getTransactionNestingLevel());
            self::assertFalse($conn->isTransactionActive());
        }

        $this->expectException(TransactionsNotSupportedException::class);
        $conn->transactional(static fn () => 'never');
    }

    public function test_transaction_passthrough_supports_orm_flush_pattern(): void
    {
        $table = $this->uniqueTableName('tx_passthrough');
        $conn = $this->connection([
            'driverOptions' => [
                'transactions' => 'passthrough',
            ],
        ]);

        try {
            $conn->executeStatement("CREATE TABLE `{$table}` (id UInt64, name String) ENGINE = MergeTree() ORDER BY id");

            $result = $conn->transactional(static function ($c) use ($table): int {
                $c->beginTransaction();
                $c->insert("`{$table}`", ['id' => 1, 'name' => 'alice'], ['id' => ParameterType::INTEGER]);
                $c->commit();

                return 1;
            });

            self::assertSame(1, $result);
            self::assertFalse($conn->isTransactionActive());
            self::assertSame('alice', $conn->fetchOne("SELECT name FROM `{$table}` WHERE id = 1"));

            // Plain DBAL Connection with driver-level passthrough
            $plain = $this->plainConnection([
                'driverOptions' => [
                    'transactions' => 'passthrough',
                ],
            ]);
            try {
                $plain->beginTransaction();
                $plain->insert("`{$table}`", ['id' => 2, 'name' => 'bob'], ['id' => ParameterType::INTEGER]);
                $plain->commit();
                self::assertSame(2, (int) $plain->fetchOne("SELECT count() FROM `{$table}`"));
            } finally {
                $plain->close();
            }
        } finally {
            $conn->executeStatement("DROP TABLE IF EXISTS `{$table}`");
            $conn->close();
        }
    }

    public function test_converts_live_click_house_server_exceptions(): void
    {
        $conn = $this->connection();
        $table = $this->uniqueTableName('err_test');
        $conn->executeStatement("CREATE TABLE `{$table}` (id UInt64, name String) ENGINE = MergeTree() ORDER BY id");

        try {
            $conn->executeQuery('SELECT * FROM nonexistent_table_xyz_987654');
            self::fail('Expected TableNotFoundException');
        } catch (TableNotFoundException $exception) {
            self::assertSame(60, $exception->getCode());
        }

        try {
            $conn->executeStatement("CREATE TABLE `{$table}` (id UInt64) ENGINE = Memory");
            self::fail('Expected TableExistsException');
        } catch (TableExistsException $exception) {
            self::assertSame(57, $exception->getCode());
        }

        try {
            $conn->executeQuery('SELEC INVALID SYNTAX');
            self::fail('Expected SyntaxErrorException');
        } catch (SyntaxErrorException $exception) {
            self::assertSame(62, $exception->getCode());
        }

        try {
            $conn->executeQuery("SELECT no_such_col FROM `{$table}`");
            self::fail('Expected InvalidFieldNameException');
        } catch (InvalidFieldNameException $exception) {
            self::assertSame(47, $exception->getCode());
        }

        try {
            $conn->executeStatement(
                "INSERT INTO `{$table}` (id, name) SETTINGS input_format_null_as_default = 0 VALUES (1, NULL)"
            );
            self::fail('Expected NotNullConstraintViolationException');
        } catch (NotNullConstraintViolationException $exception) {
            self::assertContains($exception->getCode(), [53, 349]);
        }

        $badConn = $this->plainConnection(['password' => 'definitely_wrong_password']);
        try {
            $badConn->fetchOne('SELECT 1');
            self::fail('Expected ConnectionException');
        } catch (ConnectionException $exception) {
            self::assertSame('08001', $exception->getSQLState());
        } finally {
            $badConn->close();
        }
    }

    public function test_click_house_query_builder_executes_advanced_clauses_and_streams(): void
    {
        $conn = $this->connection();
        $eventsTable = $this->uniqueTableName('qb_events');
        $usersTable = $this->uniqueTableName('qb_users');

        $table = new Table($eventsTable);
        $table->addColumn('id', Types::BIGINT, ['unsigned' => true]);
        $table->addColumn('user_id', Types::BIGINT, ['unsigned' => true]);
        $table->addColumn('score', Types::INTEGER);
        $table->addColumn('tags', Types::STRING, ['columnDefinition' => 'Array(String)']);
        $table->addColumn('ver', Types::INTEGER);
        $table->setPrimaryKey(['id']);
        $table->addOption('engine', 'ReplacingMergeTree(ver)');
        $table->addOption('projections', [
            'by_user' => 'SELECT user_id, sum(score) GROUP BY user_id',
        ]);
        $table->addOption('settings', [
            'deduplicate_merge_projection_mode' => 'rebuild',
        ]);
        $conn->createSchemaManager()->createTable($table);

        $conn->executeStatement("CREATE TABLE `{$usersTable}` (user_id UInt64, team String) ENGINE = MergeTree() ORDER BY user_id");
        $conn->insertBatch("`{$usersTable}`", [
            ['user_id' => 10, 'team' => 'core'],
            ['user_id' => 20, 'team' => 'growth'],
        ]);

        $conn->insertBatch("`{$eventsTable}`", [
            ['id' => 1, 'user_id' => 10, 'score' => 50, 'tags' => ['php', 'dbal'], 'ver' => 1],
            ['id' => 1, 'user_id' => 10, 'score' => 90, 'tags' => ['php', 'clickhouse'], 'ver' => 2],
            ['id' => 2, 'user_id' => 10, 'score' => 70, 'tags' => ['dbal'], 'ver' => 1],
            ['id' => 3, 'user_id' => 20, 'score' => 30, 'tags' => ['symfony'], 'ver' => 1],
        ]);

        $qb = $conn->createQueryBuilder();
        self::assertInstanceOf(ClickHouseQueryBuilder::class, $qb);

        $rows = $qb
            ->withScalar('min_score', '60')
            ->select('e.id', 'u.team', 'tag', 'e.score')
            ->from("`{$eventsTable}`", 'e')
            ->final()
            ->anyLeftJoin('e', "`{$usersTable}`", 'u', using: 'user_id')
            ->arrayJoin('e.tags', 'tag')
            ->preWhere('e.score >= min_score')
            ->where('u.team = :team')
            ->setParameter('team', 'core')
            ->orderBy('e.score', 'DESC')
            ->addOrderBy('tag', 'ASC')
            ->limitBy(1, ['e.id'])
            ->setting('max_threads', 2)
            ->queryId('qb-advanced-1')
            ->fetchAllAssociative();

        self::assertSame([
            ['id' => 1, 'team' => 'core', 'tag' => 'clickhouse', 'score' => 90],
            ['id' => 2, 'team' => 'core', 'tag' => 'dbal', 'score' => 70],
        ], $rows);
        self::assertSame('qb-advanced-1', $conn->lastQueryStats()['query_id']);

        // WITH FILL + INTERPOLATE + streaming directly from ClickHouseQueryBuilder
        $filled = iterator_to_array(
            $conn->createQueryBuilder()
                ->select('number * 2 AS bucket', 'toUInt64(10) AS hits')
                ->from('numbers(3)')
                ->orderBy('bucket', 'ASC')
                ->withFill(from: '0', to: '6', step: '1', interpolate: ['hits' => '0'])
                ->streamAssociative('qb-stream-fill'),
        );

        self::assertSame([
            ['bucket' => 0, 'hits' => 10],
            ['bucket' => 1, 'hits' => 0],
            ['bucket' => 2, 'hits' => 10],
            ['bucket' => 3, 'hits' => 0],
            ['bucket' => 4, 'hits' => 10],
            ['bucket' => 5, 'hits' => 0],
        ], $filled);
        self::assertSame('qb-stream-fill', $conn->lastQueryStats()['query_id']);
    }

    public function test_batch_insert_scoped_settings_maintenance_and_cluster_failover(): void
    {
        $conn = $this->connection();
        $table = $this->uniqueTableName('ops_test');

        self::assertTrue($conn->ping());

        $conn->executeStatement(
            "CREATE TABLE `{$table}` (id UInt64, bucket String, name String) ENGINE = MergeTree() PARTITION BY bucket ORDER BY id"
        );

        // Streamed generator batch insert + async insert
        $generator = static function (): Generator {
            yield ['id' => 1, 'bucket' => '2026-01', 'name' => 'first'];
            yield ['id' => 2, 'bucket' => '2026-01', 'name' => 'second'];
            yield ['id' => 3, 'bucket' => '2026-02', 'name' => 'third'];
        };

        self::assertSame(3, $conn->insertBatch("`{$table}`", $generator(), chunkSize: 2));
        self::assertSame(
            1,
            $conn->insertBatch(
                "`{$table}`",
                [['id' => 4, 'bucket' => '2026-02', 'name' => 'async-row']],
                async: true,
                waitForAsync: true,
            ),
        );
        self::assertSame(4, (int) $conn->fetchOne("SELECT count() FROM `{$table}`"));

        // Scoped session settings restore previous value cleanly
        $beforeThreads = (string) $conn->fetchOne("SELECT getSetting('max_threads')");
        $insideThreads = $conn->withSettings(['max_threads' => 2], static fn ($c): string => (string) $c->fetchOne("SELECT getSetting('max_threads')"));
        self::assertSame('2', $insideThreads);
        self::assertSame($beforeThreads, (string) $conn->fetchOne("SELECT getSetting('max_threads')"));

        // Maintenance helpers: OPTIMIZE TABLE and DROP PARTITION
        $conn->optimizeTable("`{$table}`", final: true);
        $conn->dropPartition("`{$table}`", '2026-01');
        self::assertSame(2, (int) $conn->fetchOne("SELECT count() FROM `{$table}`"));

        // Cluster failover: dead node 1 fails over automatically to live node 2
        $liveParams = $this->connectionParams();
        $clusterConn = $this->connection([
            'driverOptions' => [
                'timeout' => 1,
                'cluster' => [
                    ['host' => '127.0.0.1', 'port' => 1],
                    ['host' => $liveParams['host'], 'port' => $liveParams['port']],
                ],
                'retries' => 1,
                'retry_backoff_ms' => 10,
            ],
        ]);

        try {
            self::assertTrue($clusterConn->ping());
            self::assertSame(2, (int) $clusterConn->fetchOne("SELECT count() FROM `{$table}`"));
        } finally {
            $clusterConn->close();
        }
    }
}
