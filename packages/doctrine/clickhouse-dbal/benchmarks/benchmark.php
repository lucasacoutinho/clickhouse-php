<?php

declare(strict_types=1);

use ClickHouse\DBAL\ClickHouseConnection;
use ClickHouse\DBAL\Driver as NativeDriver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use FOD\DBALClickHouse\Connection as FodConnection;
use FOD\DBALClickHouse\Driver as FodDriver;

require __DIR__.'/support.php';

const DATASET_ROWS = 1_000_000;

function createConnection(string $stack): Connection
{
    $host = environment('BENCHMARK_CLICKHOUSE_HOST', '127.0.0.1');
    $database = environment('BENCHMARK_DATABASE', 'default');

    if ($stack === 'native') {
        $connection = DriverManager::getConnection([
            'driverClass' => NativeDriver::class,
            'wrapperClass' => ClickHouseConnection::class,
            'host' => $host,
            'port' => (int) environment('BENCHMARK_CLICKHOUSE_NATIVE_PORT', '9000'),
            'dbname' => $database,
            'user' => 'default',
            'password' => '',
        ]);

        if (! $connection instanceof ClickHouseConnection) {
            throw new RuntimeException('Native benchmark connection did not use ClickHouseConnection.');
        }

        return $connection;
    }

    if ($stack === 'fod') {
        return DriverManager::getConnection([
            'driverClass' => FodDriver::class,
            'wrapperClass' => FodConnection::class,
            'host' => $host,
            'port' => (int) environment('BENCHMARK_CLICKHOUSE_HTTP_PORT', '8123'),
            'user' => 'default',
            'password' => '',
            'dbname' => $database,
            'driverOptions' => [
                'extremes' => false,
                'max_execution_time' => 30,
                'enable_http_compression' => 0,
                'https' => false,
            ],
        ]);
    }

    throw new RuntimeException("Unknown benchmark stack [{$stack}].");
}

function requireNativeConnection(Connection $connection): ClickHouseConnection
{
    if (! $connection instanceof ClickHouseConnection) {
        throw new RuntimeException('Expected a native ClickHouseConnection instance.');
    }

    return $connection;
}

function sqlLiteral(mixed $value): string
{
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }

    if (is_string($value)) {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }

    if (is_bool($value)) {
        return $value ? '1' : '0';
    }

    if ($value === null) {
        return 'NULL';
    }

    throw new RuntimeException('Unsupported SQL literal value.');
}

/**
 * @param  list<array<string, mixed>>  $rows
 */
function buildInsertSql(string $table, array $rows): string
{
    if ($rows === []) {
        throw new RuntimeException('Cannot benchmark an empty insert.');
    }

    $columns = array_keys($rows[0]);
    $tuples = [];

    foreach ($rows as $row) {
        $values = [];

        foreach ($columns as $column) {
            $values[] = sqlLiteral($row[$column] ?? null);
        }

        $tuples[] = '('.implode(', ', $values).')';
    }

    return sprintf(
        'INSERT INTO %s (%s) VALUES %s',
        $table,
        implode(', ', $columns),
        implode(', ', $tuples),
    );
}

function assertInsertSucceeded(mixed $result): void
{
    if ($result !== true) {
        throw new RuntimeException('Insert did not report success.');
    }
}

$stack = $argv[1] ?? '';
$output = $argv[2] ?? '';

if (! in_array($stack, ['native', 'fod'], true) || $output === '') {
    fwrite(STDERR, "Usage: php benchmark.php <native|fod> <output.json>\n");
    exit(2);
}

require $stack === 'native'
    ? '/opt/native/vendor/autoload.php'
    : '/opt/fod/vendor/autoload.php';

$probe = createConnection($stack);
$serverVersionRows = $probe->fetchAllAssociative('SELECT version() AS version');
$datasetRows = $probe->fetchAllAssociative('SELECT count() AS total FROM benchmark_events');
$serverVersion = (string) field($serverVersionRows[0] ?? null, 'version');
$rowCount = (int) field($datasetRows[0] ?? null, 'total');
$probe->close();

if ($rowCount !== DATASET_ROWS) {
    throw new RuntimeException(
        'Expected '.DATASET_ROWS." benchmark rows, found {$rowCount}.",
    );
}

$workloads = [];

$workloads['cold_connect_select_1'] = measure(
    'cold connection + SELECT 1',
    5,
    50,
    static function () use ($stack): array {
        $connection = createConnection($stack);
        $result = $connection->fetchAllAssociative('SELECT 1 AS value');
        $connection->close();

        return $result;
    },
    static function (mixed $result): void {
        if (
            ! is_array($result)
            || count($result) !== 1
            || (int) field($result[0] ?? null, 'value') !== 1
        ) {
            throw new RuntimeException('Cold SELECT 1 returned an unexpected result.');
        }
    },
);

$connection = createConnection($stack);

$workloads['reused_select_1'] = measure(
    'reused connection SELECT 1',
    50,
    500,
    static fn (): array => $connection->fetchAllAssociative('SELECT 1 AS value'),
    static function (mixed $result): void {
        if (
            ! is_array($result)
            || count($result) !== 1
            || (int) field($result[0] ?? null, 'value') !== 1
        ) {
            throw new RuntimeException('SELECT 1 returned an unexpected result.');
        }
    },
);

$workloads['point_lookup'] = measure(
    'indexed point lookup through QueryBuilder',
    20,
    200,
    static function (int $sample) use ($connection): array {
        $id = ($sample * 7919) % DATASET_ROWS;

        return $connection->createQueryBuilder()
            ->select('id', 'category', 'value')
            ->from('benchmark_events')
            ->where('id = :id')
            ->setParameter('id', $id, ParameterType::INTEGER)
            ->fetchAllAssociative();
    },
    static function (mixed $result, int $sample): void {
        $expected = ($sample * 7919) % DATASET_ROWS;

        if (
            ! is_array($result)
            || count($result) !== 1
            || (int) field($result[0] ?? null, 'id') !== $expected
        ) {
            throw new RuntimeException('Point lookup returned an unexpected result.');
        }
    },
);

$workloads['aggregate_1m_rows'] = measure(
    'aggregate 1,000,000 rows',
    5,
    50,
    static fn (): array => $connection->fetchAllAssociative(
        'SELECT category, count() AS total, sum(value) AS value_sum
         FROM benchmark_events
         GROUP BY category
         ORDER BY category',
    ),
    static function (mixed $result): void {
        if (! is_array($result) || count($result) !== 100) {
            throw new RuntimeException('Aggregate query returned an unexpected result.');
        }
    },
);

$workloads['fetch_1000_rows'] = measure(
    'fetch 1,000 rows with a 64-byte payload',
    5,
    50,
    static function (int $sample) use ($connection): array {
        $start = ($sample * 7919) % 999_001;

        return $connection->fetchAllAssociative(
            'SELECT id, category, value, payload
             FROM benchmark_events
             WHERE id >= ?
             ORDER BY id
             LIMIT 1000',
            [$start],
            [ParameterType::INTEGER],
        );
    },
    static function (mixed $result, int $sample): void {
        $expected = ($sample * 7919) % 999_001;

        if (
            ! is_array($result)
            || count($result) !== 1000
            || (int) field($result[0] ?? null, 'id') !== $expected
        ) {
            throw new RuntimeException('Row fetch returned an unexpected result.');
        }
    },
);

$workloads['fetch_100k_rows'] = measure(
    'fetch 100,000 rows with a 64-byte payload',
    2,
    15,
    static function (int $sample) use ($connection): array {
        $start = ($sample * 7919) % 900_001;

        return $connection->fetchAllAssociative(
            'SELECT id, category, value, payload
             FROM benchmark_events
             WHERE id >= ?
             ORDER BY id
             LIMIT 100000',
            [$start],
            [ParameterType::INTEGER],
        );
    },
    static function (mixed $result, int $sample): void {
        $expected = ($sample * 7919) % 900_001;

        if (
            ! is_array($result)
            || count($result) !== 100_000
            || (int) field($result[0] ?? null, 'id') !== $expected
        ) {
            throw new RuntimeException('Large row fetch returned an unexpected result.');
        }
    },
);

$sink100 = array_map(
    static fn (int $id): array => [
        'id' => $id,
        'category' => $id % 100,
        'value' => $id / 2,
        'payload' => str_repeat('x', 64),
    ],
    range(1, 100),
);

$sink10k = array_map(
    static fn (int $id): array => [
        'id' => $id,
        'category' => $id % 100,
        'value' => $id / 2,
        'payload' => str_repeat('x', 64),
    ],
    range(1, 10_000),
);

if ($stack === 'native') {
    $native = requireNativeConnection($connection);

    $workloads['insert_100_rows'] = measure(
        'batch insert of 100 rows',
        3,
        20,
        static fn (): bool => $native->insertBatch('benchmark_sink', $sink100) === 100,
        assertInsertSucceeded(...),
    );

    $workloads['insert_10k_rows_batch'] = measure(
        'batch SQL insert of 10,000 rows',
        2,
        15,
        static fn (): bool => $native->insertBatch('benchmark_sink', $sink10k) === 10_000,
        assertInsertSucceeded(...),
    );

    $workloads['insert_10k_rows_native_block'] = measure(
        'native binary block insert of 10,000 rows',
        2,
        15,
        static fn (): bool => $native->insertNativeBlock(
            'benchmark_sink',
            [
                'id' => 'UInt64',
                'category' => 'UInt16',
                'value' => 'Float64',
                'payload' => 'String',
            ],
            $sink10k,
        ) === 10_000,
        assertInsertSucceeded(...),
    );
} else {
    $workloads['insert_100_rows'] = measure(
        'multi-row SQL insert of 100 rows',
        3,
        20,
        static function () use ($connection, $sink100): bool {
            $connection->executeStatement(buildInsertSql('benchmark_sink', $sink100));

            return true;
        },
        assertInsertSucceeded(...),
    );

    $workloads['insert_10k_rows_batch'] = measure(
        'multi-row SQL insert of 10,000 rows',
        2,
        15,
        static function () use ($connection, $sink10k): bool {
            $connection->executeStatement(buildInsertSql('benchmark_sink', $sink10k));

            return true;
        },
        assertInsertSucceeded(...),
    );

    $workloads['insert_10k_rows_native_block'] = null;
}

$connection->close();

$result = [
    'schema_version' => 1,
    'generated_at' => gmdate(DATE_ATOM),
    'stack' => $stack,
    'transport' => $stack === 'native'
        ? 'ClickHouse native TCP through pdo_clickhouse'
        : 'ClickHouse HTTP through smi2/phpclickhouse',
    'source' => $stack === 'native'
        ? environment('NATIVE_SOURCE_REF', 'working-tree')
        : 'friendsofdoctrine/dbal-clickhouse '.packageVersion('friendsofdoctrine/dbal-clickhouse'),
    'runtime' => [
        'php' => PHP_VERSION,
        'doctrine_dbal' => packageVersion('doctrine/dbal'),
        'package' => $stack === 'native'
            ? packageVersion('lucasacoutinho/clickhouse-dbal')
            : packageVersion('friendsofdoctrine/dbal-clickhouse'),
        'clickhouse_client' => $stack === 'fod'
            ? packageVersion('smi2/phpclickhouse')
            : null,
        'ext_clickhouse' => phpversion('clickhouse') ?: null,
        'ext_pdo_clickhouse' => phpversion('pdo_clickhouse') ?: null,
        'server' => $serverVersion,
    ],
    'dataset_rows' => $rowCount,
    'peak_rss_kb' => peakRssKilobytes(),
    'workloads' => $workloads,
];

$json = json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;

if (file_put_contents($output, $json) === false) {
    throw new RuntimeException("Unable to write benchmark result [{$output}].");
}

fwrite(STDERR, "Wrote {$output}\n");
