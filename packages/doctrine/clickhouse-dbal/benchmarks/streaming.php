<?php

declare(strict_types=1);

use ClickHouse\DBAL\ClickHouseConnection;
use ClickHouse\DBAL\Driver as NativeDriver;
use Doctrine\DBAL\DriverManager;
use FOD\DBALClickHouse\Connection as FodConnection;
use FOD\DBALClickHouse\Driver as FodDriver;

require __DIR__.'/support.php';

$mode = $argv[1] ?? '';
$output = $argv[2] ?? '';

if (! in_array($mode, ['stream', 'buffered', 'fod'], true) || $output === '') {
    fwrite(STDERR, "Usage: php streaming.php <stream|buffered|fod> <output.json>\n");
    exit(2);
}

require $mode === 'fod'
    ? '/opt/fod/vendor/autoload.php'
    : '/opt/native/vendor/autoload.php';

$host = environment('BENCHMARK_CLICKHOUSE_HOST', '127.0.0.1');
$database = environment('BENCHMARK_DATABASE', 'default');
$sql = "SELECT number AS id, repeat('x', 128) AS payload FROM numbers(1000000)
        SETTINGS max_block_size = 4096, max_threads = 1";

if ($mode === 'fod') {
    $connection = DriverManager::getConnection([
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

    $rows = $connection->fetchAllAssociative($sql);
} else {
    /** @var array<string, mixed> $params */
    $params = [
        'driverClass' => NativeDriver::class,
        'wrapperClass' => ClickHouseConnection::class,
        'host' => $host,
        'port' => (int) environment('BENCHMARK_CLICKHOUSE_NATIVE_PORT', '9000'),
        'dbname' => $database,
        'user' => 'default',
        'password' => '',
    ];

    if ($mode === 'buffered') {
        $params['max_buffered_bytes'] = 256 * 1024 * 1024;
    }

    $connection = DriverManager::getConnection($params);

    if (! $connection instanceof ClickHouseConnection) {
        throw new RuntimeException('Native streaming benchmark did not use ClickHouseConnection.');
    }

    $rows = $mode === 'stream'
        ? $connection->streamAssociative($sql)
        : $connection->fetchAllAssociative($sql);
}

$count = 0;
$payload = str_repeat('x', 128);

foreach ($rows as $row) {
    if ((int) field($row, 'id') !== $count || field($row, 'payload') !== $payload) {
        throw new RuntimeException("Incorrect {$mode} result at row {$count}.");
    }

    $count++;
}

if ($count !== 1_000_000) {
    throw new RuntimeException("Expected one million rows, received {$count}.");
}

$connection->close();

$result = [
    'mode' => $mode,
    'rows' => $count,
    'peak_rss_kb' => peakRssKilobytes(),
];

$json = json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;

if (file_put_contents($output, $json) === false) {
    throw new RuntimeException("Could not write {$output}.");
}

printf("%s: %.1f MiB peak RSS\n", $mode, $result['peak_rss_kb'] / 1024);
