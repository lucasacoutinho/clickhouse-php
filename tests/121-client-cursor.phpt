--TEST--
Client pull cursor skips empty blocks, rejects overlapping calls and drains on cancellation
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

use ClickHouse\Driver\Block;
use ClickHouse\Driver\Exception\{ServerException, ValidationException};

function expectBusy(callable $operation): void {
    try {
        $operation();
    } catch (ValidationException $e) {
        return;
    }
    throw new RuntimeException('Expected ValidationException');
}

$client = clickhouse_test_client();
$client->cancel();
var_dump($client->isSelecting());
expectBusy(fn() => $client->nextBlock());

$client->beginSelect('SELECT 1 WHERE 0');
var_dump($client->isSelecting(), $client->nextBlock(), $client->isSelecting());

$settings = ['max_block_size' => 512, 'max_threads' => 1];
$client->beginSelect('SELECT number + {base:UInt64} AS `7` FROM numbers(50000)',
    ['base' => 10], $settings, 'pull-cursor');
$overlapping = [
    fn() => $client->__construct(clickhouse_test_options()),
    fn() => $client->execute('SELECT 2'),
    fn() => $client->select('SELECT 2'),
    fn() => $client->selectWithExternalData('SELECT 2', []),
    fn() => $client->selectByBlock('SELECT 2', function () {}),
    fn() => $client->beginSelect('SELECT 2'),
    fn() => $client->insert('_unused', new Block()),
    fn() => $client->ping(),
    fn() => $client->resetConnection(),
    fn() => $client->resetConnectionEndpoint(),
];
foreach ($overlapping as $operation) {
    expectBusy($operation);
}
var_dump($client->getLastQueryStats()['query_id']);

$count = 0;
$blocks = 0;
while (($block = $client->nextBlock()) !== null) {
    if (!$block instanceof Block || $block->getRowCount() === 0) {
        throw new RuntimeException('Expected a non-empty block');
    }
    if ($blocks++ === 0) {
        $first = $block;
    }
    $count += $block->getRowCount();
}
var_dump($blocks > 1, $count, $client->isSelecting());
var_dump($client->getLastQueryStats()['rows'] >= $count);
expectBusy(fn() => $client->nextBlock());

$client->beginSelect('SELECT number FROM numbers(100000)', null, $settings);
$client->nextBlock();
$client->cancel();
$client->cancel();
var_dump($client->isSelecting());
expectBusy(fn() => $client->nextBlock());
$client->ping();
var_dump($first->toArray()[0] === [7 => 10]);

$client->selectByBlock('SELECT number FROM numbers(1000)', function () use ($client, $overlapping) {
    foreach ($overlapping as $operation) {
        expectBusy($operation);
    }
    expectBusy(fn() => $client->nextBlock());
    expectBusy(fn() => $client->cancel());
    echo "reentry rejected\n";
    return false;
}, null, $settings);

try {
    $client->beginSelect('SELECT invalid_column FROM numbers(1)');
    $client->nextBlock();
} catch (ServerException $e) {
    echo "server error\n";
}
var_dump($client->isSelecting(), $client->select('SELECT 42 AS n')[0]['n']);
?>
--EXPECT--
bool(false)
bool(true)
NULL
bool(false)
string(11) "pull-cursor"
bool(true)
int(50000)
bool(false)
bool(true)
bool(false)
bool(true)
reentry rejected
server error
bool(false)
int(42)
