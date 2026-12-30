--TEST--
PDO ClickHouse validates timeouts and keeps local and server failures distinct from lost connections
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

foreach (['recv_timeout_ms', 'send_timeout_ms'] as $option) {
    foreach (['', '-1', '+1', ' 1', '1 ', '1x', '1.5', '1e3', '2147483648', str_repeat('9', 100)] as $value) {
        try {
            new PDO('clickhouse:host=127.0.0.1;port=1;' . $option . '=' . $value);
            throw new RuntimeException('Invalid timeout accepted');
        } catch (PDOException $e) {
            if ($e->errorInfo[0] !== '08001' || strpos($e->getMessage(), $option) === false) {
                throw $e;
            }
        }
    }
    echo $option, " validated\n";
}

$pdo = new PDO(pdo_clickhouse_test_dsn() . ';recv_timeout_ms=0;send_timeout_ms=2147483647',
    getenv('CLICKHOUSE_USER') ?: 'default', getenv('CLICKHOUSE_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$stream = [PDO::CLICKHOUSE_ATTR_STREAMING => true];
foreach ([
    fn() => $pdo->setAttribute(PDO::CLICKHOUSE_ATTR_STREAMING, true),
    fn() => $pdo->setAttribute(PDO::CLICKHOUSE_ATTR_QUERY_ID, 123),
    fn() => $pdo->prepare('SELECT 1', [PDO::CLICKHOUSE_ATTR_STREAMING => 'false']),
    fn() => $pdo->prepare('SELECT 1', [PDO::CLICKHOUSE_ATTR_STREAMING => 2]),
    fn() => $pdo->prepare('SELECT 1', [PDO::CLICKHOUSE_ATTR_QUERY_ID => []]),
    fn() => $pdo->exec('SELECT missing FROM numbers(1)'),
    fn() => $pdo->prepare('SELECT missing FROM numbers(1)', $stream)->execute(),
] as $operation) {
    try {
        $operation();
        throw new RuntimeException('Expected driver or server error');
    } catch (PDOException $e) {
        if ($e->errorInfo[0] !== 'HY000') {
            throw $e;
        }
    }
}
echo "driver and server errors HY000\n";

$decimal = "SELECT toDecimal256('1.23', 2)";
foreach ([
    fn() => $pdo->exec($decimal),
    fn() => $pdo->query($decimal),
    fn() => $pdo->prepare($decimal, $stream)->execute(),
] as $operation) {
    try {
        $operation();
        throw new RuntimeException('Unsupported decimal accepted');
    } catch (PDOException $e) {
        if ($e->errorInfo[0] !== 'HY000' || strpos($e->getMessage(), 'precision') === false) {
            throw $e;
        }
    }
    echo 'after Decimal256: ', $pdo->query('SELECT 1')->fetchColumn(), "\n";
}
?>
--EXPECT--
recv_timeout_ms validated
send_timeout_ms validated
driver and server errors HY000
after Decimal256: 1
after Decimal256: 1
after Decimal256: 1
