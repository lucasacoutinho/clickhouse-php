# ClickHouse Doctrine DBAL benchmarks

**1.6.4** · PHP 8.5.14 · Doctrine DBAL 4.6.0 · ClickHouse 26.8.81.5

[DBAL comparison](#dbal-comparison) · [Streaming memory](#streaming-memory) · [Run locally](#run-the-benchmarks)

Both DBAL drivers ran in Docker on WSL2 with an AMD Ryzen 9 9900X. PHP used
one logical CPU (`BENCHMARK_CLIENT_CPUS=12`), and ClickHouse used four others
on separate cores (`BENCHMARK_SERVER_CPUS=4,6,8,10`).

Times are in **milliseconds**. Each time is the median of the four round
medians. The timer covers the query, network transfer, and PHP result
conversion. It excludes setup, warmups, and validation.

## DBAL comparison

The [DBAL benchmark](benchmark.php) alternated which stack ran first across
four rounds. The native stack uses `lucasacoutinho/clickhouse-dbal` over
native TCP through `ext-pdo_clickhouse` 1.6.4. The HTTP stack uses
`friendsofdoctrine/dbal-clickhouse` 3.0.2 with `smi2/phpclickhouse`
1.26.1230.

The [dataset](setup.sql) has one million rows ordered by `id`. The two fetch
workloads return the same 64-byte string in every row. The native extension
reuses the PHP string for equal values in consecutive rows of a block;
distinct strings require separate allocations. Both stacks run synchronous
inserts into a `Null()` sink table. The runner verified 2,058,400 inserted
rows in `system.query_log`, including warmups.

| Workload | Native TCP (ms) | FriendsOfDoctrine HTTP (ms) | Speedup |
| --- | ---: | ---: | ---: |
| Connect and run `SELECT 1` | 2.67 | 3.39 | 1.27x |
| Reuse a connection for `SELECT 1` | 1.12 | 3.59 | 3.19x |
| Indexed point lookup (`QueryBuilder`) | 2.51 | 5.48 | 2.18x |
| Group 1 million rows | 11.48 | 14.51 | 1.26x |
| Fetch 1,000 rows | 4.53 | 8.87 | 1.96x |
| Fetch 100,000 rows | 30.87 | 184.86 | 5.99x |
| Insert 100 rows | 1.61 | 3.24 | 2.02x |
| Insert 10,000 rows (SQL batch) | 13.37 | 17.36 | 1.30x |
| Insert 10,000 rows (`insertNativeBlock()`) | 8.27 | — | 2.10x vs HTTP SQL |
| Peak PHP process RSS (MiB) | 87.2 | 159.7 | 1.83x less RSS |

The native SQL batch test calls `ClickHouseConnection::insertBatch()`. The
HTTP stack sends an equivalent multi-row SQL `VALUES` statement through
`executeStatement()`. `insertNativeBlock()` sends typed binary blocks over
the active native TCP session and has no HTTP equivalent in
`friendsofdoctrine/dbal-clickhouse`.

Spread (`(max - min) / median` across the four rounds) stayed between 5.4%
and 42.7% on sub-5 ms workloads, and 5.4% to 30.3% on the 10,000-row insert
and 100,000-row fetch workloads.

## Streaming memory

The [memory test](streaming.php) reads one million rows with a block size of
4,096 (`SELECT number AS id, repeat('x', 128) AS payload FROM
numbers(1000000)`). Each run validates every row, discards it, and records
the process high-water mark (`VmHWM`) in a fresh PHP process over four rounds.
The buffered native test raises `max_buffered_bytes` to 256 MiB.

| Read method | Peak RSS (MiB) | Spread |
| --- | ---: | ---: |
| `ClickHouseConnection::streamAssociative()` | 29.2 | 0.5% |
| Native buffered `fetchAllAssociative()` | 707.5 | 0.0% |
| FriendsOfDoctrine HTTP `fetchAllAssociative()` | 1325.1 | 0.0% |

## Run the benchmarks

From the root of [clickhouse-php](https://github.com/lucasacoutinho/clickhouse-php),
use Docker with Compose and Bash. The runner builds the benchmark container,
starts an isolated ClickHouse server, verifies written rows, and removes all
containers on exit.

```bash
cd packages/doctrine/clickhouse-dbal
BENCHMARK_RESULTS_DIR="$PWD/benchmark-results" ./benchmarks/run.sh all
```

Pass `dbal` or `streaming` instead of `all` to run a single suite.

To repeat the CPU placement, export `BENCHMARK_CLIENT_CPUS=12` and
`BENCHMARK_SERVER_CPUS=4,6,8,10` before running the command. Set
`BENCHMARK_ROUNDS` to change the round count, or set `BENCHMARK_BASE_IMAGE`
to reuse a prebuilt image such as
`ghcr.io/lucasacoutinho/ext-clickhouse-pdo:php8.5-v1.6.4`. Without
`BENCHMARK_RESULTS_DIR`, the runner deletes the temporary JSON files after
printing the tables.
