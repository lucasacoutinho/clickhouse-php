--TEST--
PDO ClickHouse streams one block at a time and drains each cursor before reuse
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

function busy(callable $operation): void {
    try {
        $operation();
    } catch (PDOException $e) {
        if ($e->errorInfo[0] === 'HY000' && strpos($e->getMessage(), 'closeCursor') !== false) {
            return;
        }
        throw $e;
    }
    throw new RuntimeException('Overlapping query accepted');
}

$stream = [PDO::CLICKHOUSE_ATTR_STREAMING => true];
foreach (['none', 'lz4', 'zstd'] as $compression) {
    $pdo = new PDO(pdo_clickhouse_test_dsn()
        . ';max_buffered_rows=2;max_buffered_bytes=48;compression=' . $compression,
        getenv('CLICKHOUSE_USER') ?: 'default', getenv('CLICKHOUSE_PASS') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $sql = 'SELECT number AS n, number + 10 AS plus_ten FROM numbers(toUInt64(?)) '
        . 'SETTINGS max_block_size=2, max_threads=1';
    $stmt = $pdo->prepare($sql, $stream);
    $other = $pdo->prepare('SELECT 42');
    $stmt->execute([7]);
    $meta = $stmt->getColumnMeta(1);
    if (!$stmt->getAttribute(PDO::CLICKHOUSE_ATTR_STREAMING)
        || $other->getAttribute(PDO::CLICKHOUSE_ATTR_STREAMING)
        || $stmt->columnCount() !== 2 || $meta['name'] !== 'plus_ten'
        || $meta['native_type'] !== 'UInt64' || $stmt->rowCount() !== 0) {
        throw new RuntimeException('Incorrect initial cursor metadata');
    }
    busy(fn() => $pdo->exec('SELECT 1'));
    busy(fn() => $pdo->query('SELECT 1'));
    busy(fn() => $other->execute());
    busy(fn() => $pdo->prepare('SELECT 1', $stream)->execute());

    $count = 0;
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if ((int) $row['n'] !== $count || (int) $row['plus_ten'] !== $count + 10
            || $stmt->rowCount() !== 0) {
            throw new RuntimeException('Row order or row count changed while fetching');
        }
        ++$count;
    }
    if ($count !== 7 || $stmt->rowCount() !== 7 || $stmt->fetch() !== false) {
        throw new RuntimeException('Cursor did not finish at EOF');
    }
    $other->execute();
    if ($other->rowCount() !== 1 || (int) $other->fetchColumn() !== 42) {
        throw new RuntimeException('Connection unusable after EOF');
    }

    $stmt->execute([0]);
    busy(fn() => $pdo->exec('SELECT 1'));
    if ($stmt->columnCount() !== 2 || $stmt->getColumnMeta(0)['name'] !== 'n'
        || $stmt->fetch() !== false || $stmt->rowCount() !== 0) {
        throw new RuntimeException('Missing empty result schema');
    }
    $stmt->execute([5000]);
    $stmt->fetchColumn();
    if (!$stmt->closeCursor() || $stmt->rowCount() !== 1) {
        throw new RuntimeException('Early close failed');
    }
    $stmt->execute([5000]);
    $stmt->fetchColumn();
    $stmt->execute([3]);
    if (array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) !== [0, 1, 2]) {
        throw new RuntimeException('Re-execution returned old rows');
    }
    $stmt->execute([5000]);
    unset($stmt);
    echo $compression, ' ', $pdo->query('SELECT 43')->fetchColumn(), "\n";
}

$pdo = pdo_clickhouse_test_pdo();
$pdo->exec('CREATE TEMPORARY TABLE _pdo_meta (value UInt8) ENGINE = Memory');
foreach ([0, 1] as $mode) {
    $stmt = $pdo->prepare('/* metadata */ DESC TABLE _pdo_meta',
        [PDO::CLICKHOUSE_ATTR_STREAMING => $mode]);
    $stmt->execute();
    echo $stmt->fetch(PDO::FETCH_ASSOC)['name'], "\n";
    $stmt->closeCursor();
}
?>
--EXPECT--
none 43
lz4 43
zstd 43
value
value
