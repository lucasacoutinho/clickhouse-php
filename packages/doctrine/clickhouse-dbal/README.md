# ClickHouse for Doctrine DBAL

Use Doctrine DBAL 4 with ClickHouse over native TCP. The driver wraps
`pdo_clickhouse` and provides `ClickHouseQueryBuilder`, modern MergeTree DDL,
`system.*` schema introspection, server error mapping, all 39 ClickHouse data
types, single-block streaming cursors, native binary block inserts, and cluster
failover.

[Run your first query](#run-your-first-query) · [Symfony](#symfony) · [Doctrine ORM in Symfony](#doctrine-orm-in-symfony) · [Query builder](#query-builder) · [Configuration](#configuration) · [Streaming and inserts](#streaming-and-inserts) · [Schema management](#schema-management) · [Custom types](#custom-types) · [Packagist](https://packagist.org/packages/lucasacoutinho/clickhouse-dbal)

## Run your first query

[Install both PHP extensions](https://github.com/lucasacoutinho/clickhouse-php/blob/main/INSTALL.md),
then install the package with Composer.

```bash
composer require lucasacoutinho/clickhouse-dbal
```

Connect through `DriverManager::getConnection()`. This query works on an empty
server on `127.0.0.1:9000`.

```php
use ClickHouse\DBAL\ClickHouseConnection;
use ClickHouse\DBAL\Driver;
use Doctrine\DBAL\DriverManager;

$connection = DriverManager::getConnection([
	'driverClass' => Driver::class,
	'wrapperClass' => ClickHouseConnection::class,
	'host' => '127.0.0.1',
	'port' => 9000,
	'dbname' => 'default',
	'user' => 'default',
	'password' => '',
]);

$tables = $connection->createQueryBuilder()
	->select('name')
	->from('system.tables')
	->where('database = :database')
	->setParameter('database', 'system')
	->orderBy('name')
	->fetchFirstColumn();
```

Standard DBAL queries, schema management, error conversion, and custom types
work with the default `Doctrine\DBAL\Connection`. Set
`'wrapperClass' => ClickHouseConnection::class` to enable
`ClickHouseQueryBuilder`, streaming cursors, query IDs, query stats, native
block inserts, batch inserts, read retries, and ClickHouse mutation helpers.

## Requirements

| Component | Supported version |
| --- | --- |
| PHP | 8.2 or newer |
| Doctrine DBAL | 4.0 or newer |
| `ext-clickhouse` | 1.6.4 or newer within 1.6.x |
| `ext-pdo_clickhouse` | 1.6.4 or newer within 1.6.x |
| ClickHouse | 26.3 or newer recommended |

Install matching versions of `ext-clickhouse` and `ext-pdo_clickhouse` because
both extensions share compiled C++ types. The default native TCP port is
`9000`, and TLS endpoints such as ClickHouse Cloud usually use `9440`.

## Symfony

Most Symfony applications keep a relational database as the `default`
connection and add ClickHouse as a second named connection in
`doctrine/doctrine-bundle`.

Add the connection parameters to `.env`:

```dotenv
CLICKHOUSE_HOST=127.0.0.1
CLICKHOUSE_PORT=9000
CLICKHOUSE_DATABASE=default
CLICKHOUSE_USERNAME=default
CLICKHOUSE_PASSWORD=
```

Configure the `clickhouse` connection in `config/packages/doctrine.yaml`.
DoctrineBundle passes the YAML `options` block to DBAL as `driverOptions`.

```yaml
doctrine:
    dbal:
        default_connection: default
        types:
            clickhouse_uint64: ClickHouse\DBAL\Types\UInt64Type
            clickhouse_datetime64: ClickHouse\DBAL\Types\DateTime64Type
            clickhouse_uuid: ClickHouse\DBAL\Types\UuidType
        connections:
            default:
                url: '%env(resolve:DATABASE_URL)%'
            clickhouse:
                driver_class: ClickHouse\DBAL\Driver
                wrapper_class: ClickHouse\DBAL\ClickHouseConnection
                host: '%env(CLICKHOUSE_HOST)%'
                port: '%env(int:CLICKHOUSE_PORT)%'
                dbname: '%env(CLICKHOUSE_DATABASE)%'
                user: '%env(CLICKHOUSE_USERNAME)%'
                password: '%env(CLICKHOUSE_PASSWORD)%'
                options:
                    compression: lz4
                    timeout: 5
                    settings:
                        max_threads: 4
```

Alias `ClickHouseConnection` to the named container service in
`config/services.yaml` so Symfony autowires it by type:

```yaml
services:
    ClickHouse\DBAL\ClickHouseConnection: '@doctrine.dbal.clickhouse_connection'
```

Inject `ClickHouseConnection` into a service or controller:

```php
use ClickHouse\DBAL\ClickHouseConnection;
use Doctrine\DBAL\ParameterType;

final readonly class EventAnalytics
{
	public function __construct(
		private ClickHouseConnection $clickhouse,
	) {}

	/** @return list<array<string, mixed>> */
	public function topPaths(int $siteId, int $limit = 20): array
	{
		return $this->clickhouse->createQueryBuilder()
			->select('path', 'count() AS views')
			->from('events')
			->preWhere('site_id = :siteId')
			->setParameter('siteId', $siteId, ParameterType::INTEGER)
			->groupBy('path')
			->orderBy('views', 'DESC')
			->setMaxResults($limit)
			->fetchAllAssociative();
	}

	/** @param iterable<array<string, mixed>> $rows */
	public function ingest(iterable $rows): int
	{
		return $this->clickhouse->insertNativeBlock(
			'events',
			[
				'site_id' => 'UInt64',
				'path' => 'String',
				'occurred_at' => 'DateTime64(3)',
			],
			$rows,
			chunkSize: 10_000,
		);
	}
}
```

If you prefer attributes over a service alias, inject the named connection
directly with `#[Autowire(service: 'doctrine.dbal.clickhouse_connection')]`.

## Doctrine ORM in Symfony

You can pair the `clickhouse` connection with a dedicated Doctrine ORM entity
manager for read models, repositories, DQL queries, and append-only inserts.

Doctrine ORM wraps every `EntityManager::flush()` call in a transaction.
Enable `transactions: passthrough` on the `clickhouse` connection if you call
`persist()` and `flush()`, and set `async_insert: 1` when flushing single
rows into `MergeTree` tables.

```yaml
doctrine:
    dbal:
        default_connection: default
        types:
            clickhouse_uint64: ClickHouse\DBAL\Types\UInt64Type
            clickhouse_datetime64: ClickHouse\DBAL\Types\DateTime64Type
            clickhouse_uuid: ClickHouse\DBAL\Types\UuidType
            datetime_immutable: ClickHouse\DBAL\Types\ClickHouseDateTimeImmutableType
        connections:
            default:
                url: '%env(resolve:DATABASE_URL)%'
            clickhouse:
                driver_class: ClickHouse\DBAL\Driver
                wrapper_class: ClickHouse\DBAL\ClickHouseConnection
                host: '%env(CLICKHOUSE_HOST)%'
                port: '%env(int:CLICKHOUSE_PORT)%'
                dbname: '%env(CLICKHOUSE_DATABASE)%'
                user: '%env(CLICKHOUSE_USERNAME)%'
                password: '%env(CLICKHOUSE_PASSWORD)%'
                options:
                    compression: lz4
                    transactions: passthrough
                    settings:
                        async_insert: 1
                        wait_for_async_insert: 1
    orm:
        default_entity_manager: default
        entity_managers:
            default:
                connection: default
                mappings:
                    App:
                        type: attribute
                        dir: '%kernel.project_dir%/src/Entity'
                        prefix: 'App\Entity'
            clickhouse:
                connection: clickhouse
                mappings:
                    ClickHouse:
                        type: attribute
                        dir: '%kernel.project_dir%/src/ClickHouse/Entity'
                        prefix: 'App\ClickHouse\Entity'
```

ClickHouse has no auto-increment sequences, so assign primary keys in PHP and
omit `#[ORM\GeneratedValue]`. Store foreign identifiers as plain scalar
columns instead of foreign-key associations.

```php
namespace App\ClickHouse\Entity;

use ClickHouse\DBAL\Types\ClickHouseTypes;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'events', options: [
	'engine' => 'MergeTree()',
	'partition_by' => 'toYYYYMM(occurred_at)',
	'order_by' => ['site_id', 'occurred_at', 'id'],
])]
class Event
{
	#[ORM\Id]
	#[ORM\Column(type: ClickHouseTypes::UUID)]
	public string $id;

	#[ORM\Column(name: 'site_id', type: ClickHouseTypes::UINT64)]
	public int|string $siteId;

	#[ORM\Column(type: 'string')]
	public string $path;

	#[ORM\Column(name: 'occurred_at', type: ClickHouseTypes::DATETIME64, precision: 3)]
	public DateTimeImmutable $occurredAt;
}
```

Inject the `clickhouse` entity manager through
`ManagerRegistry::getManager('clickhouse')`, or alias
`@doctrine.orm.clickhouse_entity_manager` in `config/services.yaml`.

Keep these ClickHouse constraints in mind when using Doctrine ORM:

- **Passthrough transactions are not atomic.** `transactions: passthrough` lets `flush()` proceed without throwing, but ClickHouse writes execute immediately and cannot roll back.
- **Entity updates fail on `MergeTree`.** Doctrine ORM emits `UPDATE table SET ...`, which ClickHouse rejects. Treat ClickHouse entities as append-only, or run rare mutations through `ClickHouseConnection::updateMutation()`.
- **No foreign keys, unique constraints, or row locks.** Foreign-key DDL, unique constraints, `autoincrement`, and `FOR UPDATE` throw `NotSupported`.
- **Use native block inserts for high-volume writes.** For bulk ingestion, call `ClickHouseConnection::insertNativeBlock()` instead of flushing thousands of ORM entities in a loop.

## Query builder

`$connection->createQueryBuilder()` on `ClickHouseConnection` returns
`ClickHouse\DBAL\Query\ClickHouseQueryBuilder`, a subclass of Doctrine DBAL's
`QueryBuilder`. Standard DBAL methods work unchanged, and ClickHouse clauses
compile in ClickHouse's native SQL order:

```php
$rows = $connection->createQueryBuilder()
	->withScalar('min_score', '100')
	->select('e.user_id', 'u.team', 'tag', 'count() AS views')
	->from('events', 'e')
	->final()
	->sample(0.1, 0.5)
	->anyLeftJoin('e', 'users', 'u', using: 'user_id')
	->leftArrayJoin('e.tags', 'tag')
	->preWhere('e.occurred_on >= :start')
	->andPreWhere('e.score >= min_score')
	->where('u.active = 1')
	->setParameter('start', '2026-01-01')
	->groupBy('e.user_id', 'u.team', 'tag')
	->orderBy('views', 'DESC')
	->limitBy(3, ['e.user_id'])
	->setMaxResults(100)
	->settings(['max_threads' => 8])
	->queryId('dashboard-top-tags')
	->fetchAllAssociative();
```

Supported ClickHouse builder extensions:

- `final()` and `sample($factor, $offset)`
- `preWhere()`, `andPreWhere()`, `orPreWhere()`, and `resetPreWhere()`
- `arrayJoin()` and `leftArrayJoin()`
- `anyInnerJoin()`, `anyLeftJoin()`, `globalInnerJoin()`, `globalLeftJoin()`, `asofJoin()`, `asofLeftJoin()`, and `joinWithModifier()` with `ON` or `USING`
- `withScalar()` and `withRecursive()` alongside standard DBAL `with()` CTEs
- `withFill(from:, to:, step:, interpolate:)` for time-series gap filling
- `limitBy($limit, $columns, $offset)`
- `format($name)` and `setting()` or `settings()`
- `queryId($id)`, `streamAssociative()`, and `streamNumeric()`

Gap-fill and stream a time series directly from the query builder:

```php
$cursor = $connection->createQueryBuilder()
	->select('toStartOfHour(occurred_at) AS bucket', 'count() AS hits')
	->from('events')
	->groupBy('bucket')
	->orderBy('bucket', 'ASC')
	->withFill(
		from: "toDateTime('2026-07-01 00:00:00')",
		to: "toDateTime('2026-07-02 00:00:00')",
		step: 'INTERVAL 1 HOUR',
		interpolate: ['hits' => '0'],
	)
	->streamAssociative('hourly-export');

foreach ($cursor as $row) {
	echo $row['bucket'], ': ', $row['hits'], "\n";
}
```

## Configuration

Pass ClickHouse options at the top level of `$params` or inside
`driverOptions`. In Symfony `doctrine.yaml`, place those same options under
`options`. Numeric PDO attributes inside `driverOptions` are forwarded to `PDO`,
and exception mode is always enabled.

| Option | Default | Description |
| --- | --- | --- |
| `host` | `127.0.0.1` | Native TCP host |
| `port` | `9000` | Native TCP port, or `9440` for TLS |
| `dbname` | `default` | Default database name |
| `user` | `default` | ClickHouse user name |
| `password` | `''` | ClickHouse password |
| `compression` | `null` | Wire compression: `none`, `lz4`, or `zstd` |
| `persistent` | `false` | Reuse a persistent PDO native TCP handle |
| `timeout` | `5` | Connection timeout in seconds (`PDO::ATTR_TIMEOUT`) |
| `recv_timeout_ms` | `0` | Socket receive timeout in milliseconds; `0` disables the timeout |
| `send_timeout_ms` | `0` | Socket send timeout in milliseconds; `0` disables the timeout |
| `max_buffered_rows` | `1000000` | Maximum rows for a buffered result |
| `max_buffered_bytes` | `67108864` | Maximum serialized column bytes for a buffered result |
| `ssl` | `false` | Enable TLS |
| `skip_verify` | `false` | Skip TLS certificate verification in local development |
| `ca_file`, `ssl_ca` | `null` | CA certificate file path |
| `ca_path`, `ssl_capath` | `null` | CA certificate directory |
| `client_cert`, `ssl_cert` | `null` | Mutual TLS client certificate path |
| `client_key`, `ssl_key` | `null` | Mutual TLS client private key path |
| `settings` | `[]` | Session settings applied via `SET` after connecting |
| `query_id` | `null` | Default ClickHouse query ID on the PDO handle |
| `transactions` | `'throw'` | Transaction handling mode: `'throw'` or `'passthrough'` |
| `cluster` | `null` | List of node configs (`[['host' => ..., 'port' => ...]]`) for sequential failover |
| `retries` | `0` | Retry count on `ConnectionLost` (`0` through `100`) |
| `retry_backoff_ms` | `100` | Initial exponential backoff in milliseconds (`0` through `5000`) |
| `retry_writes` | `false` | Allow retrying non-read statements after a lost connection |

### TLS and mutual TLS

```php
use ClickHouse\DBAL\Driver;
use Doctrine\DBAL\DriverManager;

$connection = DriverManager::getConnection([
	'driverClass' => Driver::class,
	'host' => 'host.example.com',
	'port' => 9440,
	'dbname' => 'default',
	'user' => 'default',
	'password' => 'secret',
	'driverOptions' => [
		'compression' => 'lz4',
		'ssl' => true,
		'ca_file' => '/run/secrets/clickhouse-ca.pem',
		'client_cert' => '/run/secrets/client.crt',
		'client_key' => '/run/secrets/client.key',
	],
]);
```

Setting a CA path, a CA file, client credentials, or `skip_verify` enables TLS
automatically. Configure `client_cert` and `client_key` together, and avoid
`skip_verify` outside local development.

### Cluster failover and retries

Provide a `cluster` list to fail over sequentially when a node is unreachable
or drops a connection mid-query:

```php
'driverOptions' => [
	'cluster' => [
		['host' => 'clickhouse-01.internal', 'port' => 9000],
		['host' => 'clickhouse-02.internal', 'port' => 9000],
	],
	'retries' => 2,
	'retry_backoff_ms' => 100,
	'retry_writes' => false,
],
```

Only read-only queries (`SELECT`, `SHOW`, `DESCRIBE`, `EXPLAIN`, `EXISTS`)
retry automatically after `ConnectionLost`. Writes are not replayed unless you
explicitly set `retry_writes` to `true` for idempotent workloads.

### Session settings and result limits

Supply `settings` inside `driverOptions` to apply session settings once when
the connection opens, or scope temporary session settings with
`withSettings()`:

```php
$rows = $connection->withSettings(
	['max_threads' => 2, 'max_memory_usage' => 4_000_000_000],
	fn (ClickHouseConnection $conn): array => $conn->fetchAllAssociative('SELECT count() FROM events'),
);
```

Ordinary `SELECT` queries buffer results in memory up to `max_buffered_rows`
and `max_buffered_bytes`. When a query exceeds either limit, `pdo_clickhouse`
cancels the query, throws an exception, and leaves the connection usable. Use
a streaming cursor for unbounded result sets.

## Queries, mutations, and transactions

Positional parameters, named parameters, and `ArrayParameterType` work as in
standard DBAL:

```php
use Doctrine\DBAL\ArrayParameterType;

$rows = $connection->fetchAllAssociative(
	'SELECT number FROM numbers(10) WHERE number IN (:ids) ORDER BY number',
	['ids' => [2, 5, 7]],
	['ids' => ArrayParameterType::INTEGER],
);
```

### Mutations and table maintenance

ClickHouse `UPDATE` and classic `DELETE` mutations run asynchronously by
default. On `ClickHouseConnection`:

- `update()` and `updateMutation(..., sync: true)` run `ALTER TABLE ... UPDATE ... WHERE ...`.
- `delete()` runs a lightweight `DELETE FROM ... WHERE ...`.
- `deleteMutation(..., sync: true)` runs `ALTER TABLE ... DELETE ... WHERE ...`.
- `optimizeTable($table, final: true, deduplicate: false, partition: null)` runs `OPTIMIZE TABLE`.
- `dropPartition($table, $partition)` runs `ALTER TABLE ... DROP PARTITION`.
- `ping()` checks server liveness and closes a broken connection handle on failure.

Pass `sync: true` when the next query must observe the updated data immediately.

```php
$connection->updateMutation(
	'events',
	['status' => 'archived'],
	['id' => 42],
	sync: true,
);

$connection->delete('events', ['id' => 42]);
$connection->dropPartition('events', '202501');
```

### Transactions

ClickHouse does not support SQL transactions. By default, `beginTransaction()`,
`commit()`, `rollBack()`, `transactional()`, and `setAutoCommit(false)` throw
`ClickHouse\DBAL\Exception\TransactionsNotSupportedException`.

For shared frameworks such as Doctrine ORM that wrap writes in a transaction,
opt into passthrough mode:

```php
'driverOptions' => [
	'transactions' => 'passthrough',
],
```

Passthrough mode treats `beginTransaction()`, `commit()`, and `rollBack()` as
no-ops and executes `transactional()` callbacks immediately. It does not add
atomicity or rollback.

### Error conversion

`ClickHouse\DBAL\Driver\ExceptionConverter` translates `pdo_clickhouse`
SQLSTATEs and ClickHouse server error numbers into standard DBAL exceptions:

- Lost sockets and socket timeouts (`08S01`) throw `ConnectionLost`, which closes the broken handle so the next query reconnects cleanly.
- Connection and authentication failures (`08001`, `192`, `193`, `516`) throw `ConnectionException`.
- Schema and query errors map to `TableNotFoundException`, `TableExistsException`, `DatabaseDoesNotExist`, `InvalidFieldNameException`, `NonUniqueFieldNameException`, `SyntaxErrorException`, `NotNullConstraintViolationException`, `ReadOnlyException`, and `LockWaitTimeoutException`.

## Streaming and inserts

### Stream large results

`streamAssociative()` and `streamNumeric()` on `ClickHouseConnection` and
`ClickHouseQueryBuilder` enable `PDO::CLICKHOUSE_ATTR_STREAMING` so the driver
keeps one native data block in memory at a time and bypasses buffered limits.

```php
foreach ($connection->streamAssociative(
	'SELECT number FROM numbers(1000000)',
	queryId: 'export-42',
) as $row) {
	echo $row['number'], "\n";
}

$stats = $connection->lastQueryStats();
```

If you break out of the loop early, the generator closes and drains the server
cursor so the connection stays usable for the next query.

### Scope query IDs

Use `withQueryId()` to attach a ClickHouse query ID to every query inside a
callback and restore the previous ID when the callback exits:

```php
$connection->withQueryId('report-99', function (ClickHouseConnection $conn): void {
	$conn->fetchAllAssociative('SELECT count() FROM events');
});

$stats = $connection->lastQueryStats();
```

### Native block inserts

`insertNativeBlock()` sends typed binary blocks over the active PDO session
through `pdo_clickhouse_insert_block()`. Pass the column type map and either an
array of rows or a generator.

```php
$written = $connection->insertNativeBlock(
	'events',
	[
		'id' => 'UInt64',
		'amount' => 'Decimal(12, 2)',
		'tags' => 'Array(String)',
	],
	[
		['id' => 1, 'amount' => '123.45', 'tags' => ['web', 'paid']],
		['id' => 2, 'amount' => '0.50', 'tags' => []],
	],
	chunkSize: 10_000,
	settings: ['max_threads' => 1],
);
```

### Batch and async SQL inserts

When you do not want to supply an explicit native type map, use
`insertBatch()` to send chunked multi-row SQL `VALUES` batches from an array or
generator, with optional ClickHouse `async_insert`:

```php
$written = $connection->insertBatch(
	'events',
	$rows,
	chunkSize: 10_000,
	async: true,
	waitForAsync: true,
);
```

For manual SQL `INSERT` statements with composite columns, encode values with
`ClickHouse\DBAL\Support\ClickHouseValue`:

```php
use ClickHouse\DBAL\Support\ClickHouseValue;

$connection->executeStatement(sprintf(
	'INSERT INTO events (id, tags, attrs, coords) VALUES (1, %s, %s, %s)',
	ClickHouseValue::array(['web', 'paid']),
	ClickHouseValue::map(['country' => 'BR']),
	ClickHouseValue::tuple(-23.55, -46.63),
));
```

## Schema management

`ClickHousePlatform` quotes identifiers with backticks and wraps nullable
scalar columns in `Nullable(...)` or `LowCardinality(Nullable(...))`. New
tables default to `ENGINE = MergeTree()`, with `ORDER BY` taken from the
primary key or `ORDER BY tuple()` when no primary key is set.

```php
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

$table = new Table('events');
$table->addColumn('tenant_id', Types::INTEGER, ['unsigned' => true]);
$table->addColumn('id', Types::BIGINT, ['unsigned' => true]);
$table->addColumn('note', Types::STRING, ['notnull' => false, 'comment' => 'Optional note']);
$table->addColumn('occurred_at', Types::DATETIME_IMMUTABLE);
$table->setPrimaryKey(['tenant_id', 'id']);
$table->addIndex(['note'], 'idx_note', [], ['type' => 'bloom_filter(0.01)', 'granularity' => 2]);
$table->addOption('engine', 'ReplacingMergeTree()');
$table->addOption('partition_by', 'toYYYYMM(occurred_at)');
$table->addOption('order_by', ['tenant_id', 'id', 'occurred_at']);
$table->addOption('projections', [
	'events_by_tenant' => 'SELECT tenant_id, count() GROUP BY tenant_id',
]);
$table->addOption('settings', [
	'index_granularity' => 8192,
	'deduplicate_merge_projection_mode' => 'rebuild',
]);

$schemaManager = $connection->createSchemaManager();
$schemaManager->createTable($table);
```

Supported table options are `engine`, `partition_by`, `primary_key`,
`order_by`, `sample_by`, `ttl`, `projections`, `settings`, `on_cluster`, and
`comment`. Supported column platform options are `low_cardinality`, `codec`,
`ttl`, `materialized`, `alias`, and `ephemeral`.

`ClickHouseSchemaManager` and `ClickHouseMetadataProvider` inspect
`system.databases`, `system.tables`, `system.columns`, and
`system.data_skipping_indices`. You can introspect tables and views with
`introspectTableByUnquotedName()`, `introspectTables()`, and
`introspectViews()`, then apply schema changes through `Comparator` and
`alterTable()`. Foreign key constraints, unique constraints, auto-increment
columns, and pessimistic row locks throw `NotSupported`.

## Custom types

For standalone DBAL, register all 39 ClickHouse types and the DBAL temporal
overrides on a `Configuration` object:

```php
use ClickHouse\DBAL\Driver;
use ClickHouse\DBAL\Types\ClickHouseTypes;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;

$config = new Configuration();
ClickHouseTypes::register($config);

$connection = DriverManager::getConnection([
	'driverClass' => Driver::class,
	'host' => '127.0.0.1',
], $config);
```

In Symfony, list the types you need under `doctrine.dbal.types` in
`config/packages/doctrine.yaml`, as shown in [Symfony](#symfony).

| DBAL type name | ClickHouse SQL type | Notes |
| --- | --- | --- |
| `clickhouse_int8` through `clickhouse_int64` | `Int8` through `Int64` | Range-checked signed integers |
| `clickhouse_int128` | `Int128` | Arbitrary-range 128-bit signed integer as decimal string |
| `clickhouse_uint8` through `clickhouse_uint32` | `UInt8` through `UInt32` | Range-checked unsigned integers |
| `clickhouse_uint64` | `UInt64` | Preserves values above `PHP_INT_MAX` as decimal strings |
| `clickhouse_uint128` | `UInt128` | Arbitrary-range 128-bit unsigned integer as decimal string |
| `clickhouse_float32`, `clickhouse_float64` | `Float32`, `Float64` | Finite floating-point values |
| `clickhouse_bool` | `Bool` | Native ClickHouse boolean |
| `clickhouse_decimal` | `Decimal(P, S)` | Precision 1 through 38 and scale 0 through P |
| `clickhouse_decimal32`, `clickhouse_decimal64`, `clickhouse_decimal128` | `Decimal32(S)`, `Decimal64(S)`, `Decimal128(S)` | Fixed-width decimals with scale up to 9, 18, and 38 |
| `clickhouse_date`, `clickhouse_date32` | `Date`, `Date32` | Calendar dates as `DateTimeImmutable` |
| `clickhouse_datetime` | `DateTime[(TZ)]` | Optional `timezone`; decodes Unix integers and strings |
| `clickhouse_datetime64` | `DateTime64(P[, TZ])` | Sub-second precision 0 through 9, with optional `timezone` |
| `clickhouse_time`, `clickhouse_time64` | `Time`, `Time64(P)` | Time of day and sub-second `Time64` ticks |
| `clickhouse_enum8`, `clickhouse_enum16` | `Enum8(...)`, `Enum16(...)` | Accepts a label list or an explicit `label => id` map in `values` |
| `clickhouse_uuid` | `UUID` | Validated 36-character UUID strings |
| `clickhouse_ipv4`, `clickhouse_ipv6` | `IPv4`, `IPv6` | Validated IP addresses |
| `clickhouse_string` | `String` | Arbitrary-length raw ClickHouse `String` |
| `clickhouse_fixed_string` | `FixedString(N)` | Requires positive `length` |
| `clickhouse_low_cardinality` | `LowCardinality(T)` | Uses `subtype`, defaulting to `String` |
| `clickhouse_json` | `JSON` | Native ClickHouse `JSON`; uses `toJSONString()` in SQL conversion |
| `clickhouse_array` | `Array(T)` | Uses `subtype`, defaulting to `String` |
| `clickhouse_map` | `Map(K, V)` | Uses `key_type` and `value_type` |
| `clickhouse_tuple` | `Tuple(T1, ...)` | Requires a non-empty `elements` list |
| `clickhouse_point`, `clickhouse_ring`, `clickhouse_polygon`, `clickhouse_multipolygon` | `Point`, `Ring`, `Polygon`, `MultiPolygon` | Nested coordinate arrays; uses `JSONExtract()` on SQL inserts |

`ClickHouseTypes::register()` also overrides `datetime`, `datetime_immutable`,
`datetimetz`, `datetimetz_immutable`, `time`, and `time_immutable` so
`pdo_clickhouse`'s integer `DateTime` timestamps and integer `Time` seconds
decode into `DateTime` or `DateTimeImmutable` automatically.

## Performance

The [benchmark guide](benchmarks/README.md) compares
`lucasacoutinho/clickhouse-dbal` over native TCP against
`friendsofdoctrine/dbal-clickhouse` over HTTP across point lookups,
aggregations, 100,000-row fetches, 10,000-row batch and native block inserts,
and 1,000,000-row streaming memory use.

## Development

Run `composer check` to verify Pint formatting, PHPStan (level max), Psalm 7
(level 1), and the unit tests. Run `composer test:integration` against a live
ClickHouse server on port `9000`. See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

[MIT](LICENSE)
