--TEST--
Client reconnects after rejecting a Decimal256 result with an unread packet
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

use ClickHouse\Driver\Exception\ValidationException;

$client = clickhouse_test_client();
$sql = "SELECT toDecimal256('1.23', 2) AS v";
$readers = [
    'execute' => fn() => $client->execute($sql),
    'select' => fn() => $client->select($sql),
    'selectWithExternalData' => fn() => $client->selectWithExternalData($sql, []),
    'selectByBlock' => fn() => $client->selectByBlock($sql, function () {
        throw new RuntimeException('Unsupported data reached the callback');
    }),
    'nextBlock' => function () use ($client, $sql) {
        $client->beginSelect($sql);
        $client->nextBlock();
    },
];
foreach ($readers as $method => $read) {
    try {
        $read();
        throw new RuntimeException("Expected Decimal256 rejection in $method");
    } catch (ValidationException $e) {
        echo "$method rejected Decimal256\n";
    }

    if ($client->isSelecting() || $client->select('SELECT 1 AS n') !== [['n' => 1]]) {
        throw new RuntimeException("Cannot reuse client after $method");
    }
}
?>
--EXPECT--
execute rejected Decimal256
select rejected Decimal256
selectWithExternalData rejected Decimal256
selectByBlock rejected Decimal256
nextBlock rejected Decimal256
