--TEST--
PDO ClickHouse inserts typed blocks on the same connection and validates schema before sending data
--EXTENSIONS--
pdo_clickhouse
clickhouse
--SKIPIF--
<?php
require __DIR__ . '/pdo_clickhouse_test.inc';
pdo_clickhouse_test_skip();
?>
--FILE--
<?php
require __DIR__ . '/pdo_clickhouse_test.inc';

use ClickHouse\Driver\{Block, Column};

$pdo = pdo_clickhouse_test_pdo();
$pdo->exec('CREATE TEMPORARY TABLE _block_test (id UInt64, `order` String, price Decimal(9,2)) ENGINE = Memory');
$block = new Block();
$block->appendColumn('id', Column::create('UInt64', ['18446744073709551615', 1]));
$block->appendColumn('order', Column::create('String', ["a\0b", 'second']));
$block->appendColumn('price', Column::create('Decimal(9,2)', ['4', '1.25']));
$pdo->setAttribute(PDO::CLICKHOUSE_ATTR_QUERY_ID, 'pdo-block-insert-'.getmypid());
echo pdo_clickhouse_insert_block($pdo, '_block_test', $block, ['max_threads' => 1]), " rows\n";
$stats = $pdo->getAttribute(PDO::CLICKHOUSE_ATTR_QUERY_STATS);
if ($stats['query_id'] !== 'pdo-block-insert-'.getmypid() || $stats['written_rows'] !== 2) {
    throw new RuntimeException('Missing query statistics');
}
$pdo->setAttribute(PDO::CLICKHOUSE_ATTR_QUERY_ID, '');
echo $pdo->query("SELECT concat(toString(max(id)), ' ', hex(anyIf(`order`, id > 1)), ' ', toString(sum(price))) FROM _block_test")->fetchColumn(), "\n";

$wrong = new Block();
$wrong->appendColumn('id', Column::create('UInt8', [1]));
$duplicate = new Block();
$duplicate->appendColumn('id', Column::create('UInt64', [1]));
$duplicate->appendColumn('id', Column::create('UInt64', [2]));
$cursor = $pdo->prepare('SELECT number FROM numbers(10)', [PDO::CLICKHOUSE_ATTR_STREAMING => true]);
$cursor->execute();
foreach ([
    'busy' => [$block, null],
    'empty' => [new Block(), null],
    'columns' => [$duplicate, null],
    'schema' => [$wrong, null],
    'settings' => [$block, [0 => 'value']],
] as $label => [$input, $settings]) {
    try {
        pdo_clickhouse_insert_block($pdo, '_block_test', $input, $settings);
        throw new RuntimeException("Unexpected success for $label");
    } catch (PDOException $e) {
        echo $label, ' ', $e->errorInfo[0], "\n";
    } finally {
        $cursor->closeCursor();
    }
}
echo $pdo->query('SELECT count() FROM _block_test')->fetchColumn(), " stored\n";
try {
    pdo_clickhouse_insert_block($pdo, '_block_missing_'.getmypid(), $block);
} catch (PDOException $e) {
    echo $e->errorInfo[1] > 0 ? "server error\n" : "missing server code\n";
}
echo $pdo->query('SELECT 42')->fetchColumn(), "\n";
?>
--EXPECT--
2 rows
18446744073709551615 610062 5.25
busy HY000
empty HY000
columns HY000
schema HY000
settings HY000
2 stored
server error
42
