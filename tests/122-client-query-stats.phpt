--TEST--
Client query stats follow the current query and selectByBlock stops every callback after false or throw
--EXTENSIONS--
clickhouse
--SKIPIF--
<?php
require __DIR__ . '/clickhouse_test.inc';
clickhouse_test_skip();
?>
--FILE--
<?php
require __DIR__ . '/clickhouse_test.inc';

use ClickHouse\Driver\{Block, Column};

$client = clickhouse_test_client();
$empty = [
    'query_id' => '', 'rows' => 0, 'bytes' => 0, 'total_rows' => 0,
    'written_rows' => 0, 'written_bytes' => 0,
];
var_dump($client->getLastQueryStats() === $empty);

$client->execute('SELECT number FROM numbers(1024)', null, null, 'execute-stats');
$stats = $client->getLastQueryStats();
var_dump($stats['query_id'] === 'execute-stats' && $stats['rows'] >= 1024);

$client->execute('CREATE TEMPORARY TABLE _stats_input (id UInt64) ENGINE = Memory');
$block = new Block();
$block->appendColumn('id', Column::create('UInt64', [1, 3, 5]));
$client->insert('_stats_input', $block, 'insert-stats');
var_dump($client->getLastQueryStats() === array_replace($empty, [
    'query_id' => 'insert-stats', 'written_rows' => 3,
]));

$client->select('SELECT id FROM _stats_input');
$stats = $client->getLastQueryStats();
var_dump($stats['query_id'] === '' && $stats['written_rows'] === 0 && $stats['rows'] >= 3);

$rows = $client->selectWithExternalData(
    'SELECT id AS `7`, id, id FROM _ext_ids ORDER BY id',
    [['name' => '_ext_ids', 'data' => $block]],
    null, null, 'external-stats'
);
var_dump($rows === [[7 => 1, 'id' => 1], [7 => 3, 'id' => 3], [7 => 5, 'id' => 5]]);
$stats = $client->getLastQueryStats();
var_dump($stats['query_id'] === 'external-stats' && $stats['rows'] >= 3);

$sql = 'SELECT number FROM numbers(50000)';
$settings = ['max_block_size' => 512, 'max_threads' => 1];
$progress = ['rows' => 0, 'bytes' => 0];
$client->selectByBlock($sql, function () {}, null, $settings, 'callback-stats',
    function (array $delta) use (&$progress) {
        $progress['rows'] += $delta['rows'];
        $progress['bytes'] += $delta['bytes'];
    }
);
$stats = $client->getLastQueryStats();
var_dump($stats['query_id'] === 'callback-stats' && $stats['rows'] >= 50000);
var_dump($stats['rows'] === $progress['rows'] && $stats['bytes'] === $progress['bytes']);

foreach (['block', 'progress', 'profile'] as $target) {
    foreach ([false, true] as $throw) {
        $stopped = false;
        $late = false;
        $caught = null;
        $error = new RuntimeException($target);
        $callback = function ($kind) use ($target, $throw, $error, &$stopped, &$late) {
            return function ($value) use ($kind, $target, $throw, $error, &$stopped, &$late) {
                if ($stopped) {
                    $late = true;
                }
                if ($kind === $target) {
                    $stopped = true;
                    if ($throw) {
                        throw $error;
                    }
                    return false;
                }
            };
        };
        try {
            $client->selectByBlock($sql, $callback('block'), null, $settings, $target,
                $callback('progress'), $callback('profile'));
        } catch (Throwable $e) {
            $caught = $e;
        }
        if (!$stopped || $late || $caught !== ($throw ? $error : null) || $client->isSelecting()) {
            throw new RuntimeException("Failed to stop at $target", 0, $caught);
        }
        $client->ping();
    }
    echo "$target stopped\n";
}
var_dump($client->select('SELECT 42 AS n')[0]['n']);
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
block stopped
progress stopped
profile stopped
int(42)
