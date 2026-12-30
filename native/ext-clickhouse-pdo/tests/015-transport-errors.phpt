--TEST--
PDO ClickHouse maps interrupted native responses to 08S01 and preserves server errors during fetch
--EXTENSIONS--
pdo_clickhouse
clickhouse
pcntl
--FILE--
<?php
function serve($server, string $case): void {
    $peer = stream_socket_accept($server, 5);
    stream_set_timeout($peer, 5);
    fread($peer, 8192);
    // ServerHello at revision 50000, which has no optional block fields.
    fwrite($peer, "\x00\x02CH\x01\x01\xd0\x86\x03");
    fread($peer, 8192);
    if ($case === 'timeout') {
        // A delayed EndOfStream would succeed if recv_timeout_ms were ignored.
        usleep(750000);
        @fwrite($peer, "\x05");
    } elseif ($case === 'prepare') {
        // A progress packet cut off in its first varint.
        fwrite($peer, "\x03\x80");
    } elseif ($case === 'fetch' || $case === 'server') {
        // One UInt8 column with one row, followed by a server exception or EOF.
        fwrite($peer, "\x01\x01\x01\x01n\x05UInt8\x2a");
        if ($case === 'server') {
            fwrite($peer, "\x02" . pack('V', 42) . "\x05Error\x07failure\x00\x00");
            fread($peer, 8192);
            fwrite($peer, "\x05");
        }
    }
    stream_socket_shutdown($peer, STREAM_SHUT_WR);
    stream_get_contents($peer);
    fclose($peer);
}

foreach (['exec', 'prepare', 'fetch', 'timeout', 'server'] as $case) {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('Unable to fork the scripted server');
    }
    if ($pid === 0) {
        serve($server, $case);
        exit(0);
    }
    fclose($server);
    try {
        $timeout = $case === 'timeout' ? 200 : 3000;
        $pdo = new PDO("clickhouse:host=127.0.0.1;port=$port;recv_timeout_ms=$timeout;send_timeout_ms=3000",
            null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sql = 'SELECT 42 AS n';
        try {
            if ($case === 'exec' || $case === 'timeout') {
                $pdo->exec($sql);
            } elseif ($case === 'prepare') {
                $pdo->prepare($sql)->execute();
            } else {
                $stmt = $pdo->prepare($sql, [PDO::CLICKHOUSE_ATTR_STREAMING => true]);
                $stmt->execute();
                if ((int) $stmt->fetchColumn() !== 42) {
                    throw new RuntimeException('First row missing');
                }
                $stmt->fetch();
            }
            throw new RuntimeException('Incomplete result accepted');
        } catch (PDOException $e) {
            echo $case, ' ', $e->errorInfo[0], "\n";
            if ($case === 'server') {
                var_dump($e->errorInfo[1] === 42, $pdo->exec($sql) === 0);
            } else {
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
                if ($pdo->exec($sql) !== false || $pdo->errorCode() !== '08S01') {
                    throw new RuntimeException('Broken handle reused');
                }
            }
        }
    } finally {
        unset($stmt, $pdo, $e);
        pcntl_waitpid($pid, $status);
        if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
            throw new RuntimeException('Scripted server failed');
        }
    }
}
?>
--EXPECT--
exec 08S01
prepare 08S01
fetch 08S01
timeout 08S01
server HY000
bool(true)
bool(true)
