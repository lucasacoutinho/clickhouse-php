# ClickHouse for PHP

[![CI](https://github.com/lucasacoutinho/clickhouse-php/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/lucasacoutinho/clickhouse-php/actions/workflows/ci.yml)

The `clickhouse` extension wraps [clickhouse-cpp](https://github.com/ClickHouse/clickhouse-cpp),
ClickHouse's native TCP client. The PDO driver, Doctrine DBAL driver, and
Laravel connection use the same extension.

[Install](INSTALL.md) · [Native client](native/ext-clickhouse/README.md) · [PDO](native/ext-clickhouse-pdo/README.md) · [Doctrine DBAL](packages/doctrine/clickhouse-dbal/README.md) · [Laravel](packages/laravel/laravel-clickhouse/README.md)

The examples connect to `127.0.0.1:9000` and need no sample tables.

## Native client

Compute three percentiles in one pass over the numbers 0 through 999.
ClickHouse returns an `Array(UInt64)` column, which the driver decodes
as a PHP array.

```php
use ClickHouse\Driver\Client;
use ClickHouse\Driver\ClientOptions;

$client = new Client(new ClientOptions('127.0.0.1'));

[$row] = $client->select(
	'SELECT quantilesExact(0.50, 0.95, 0.99)(number) AS percentiles FROM numbers(1000)'
);

echo implode(', ', $row['percentiles']); // 500, 950, 990
```

For large results, [read one block at a time](native/ext-clickhouse/README.md#working-with-data)
with `selectByBlock()`.

## PDO

Bind the sample size as an integer and read the 95th percentile with
`fetchColumn()`.

```php
$pdo = new PDO('clickhouse:host=127.0.0.1;port=9000', 'default', '');

$stmt = $pdo->prepare('SELECT quantileExact(0.95)(number) FROM numbers(:rows)');
$stmt->bindValue(':rows', 1000, PDO::PARAM_INT);
$stmt->execute();

echo $stmt->fetchColumn(); // 950
```

See the [PDO guide](native/ext-clickhouse-pdo/README.md) for connection
options, result limits, and TLS.

## Doctrine DBAL

Install both extensions, then add the Doctrine DBAL 4 driver to a standalone
PHP 8.2+ project or a Symfony application with `doctrine/doctrine-bundle`.

```bash
composer require lucasacoutinho/clickhouse-dbal
```

Query the system catalog with the DBAL query builder and a bound parameter.

```php
use ClickHouse\DBAL\Driver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;

$connection = DriverManager::getConnection([
	'driverClass' => Driver::class,
	'host' => '127.0.0.1',
	'port' => 9000,
	'dbname' => 'default',
	'user' => 'default',
	'password' => '',
]);

$functions = $connection->createQueryBuilder()
	->select('name')
	->from('system.functions')
	->where('is_aggregate = :aggregate')
	->andWhere('name LIKE :prefix')
	->setParameter('aggregate', 1, ParameterType::INTEGER)
	->setParameter('prefix', 'quantile%')
	->orderBy('name')
	->fetchFirstColumn();
```

The [Doctrine DBAL guide](packages/doctrine/clickhouse-dbal/README.md) covers
Symfony DBAL and ORM configuration, `ClickHouseQueryBuilder`, schema
management, all 39 ClickHouse types, streaming cursors, native block inserts,
and cluster failover.

## Laravel

Install both extensions, then add the driver to a Laravel 12 or 13 application.

```bash
composer require lucasacoutinho/clickhouse-laravel
```

Laravel registers the `clickhouse` connection automatically. Use the system
catalog to find the quantile functions available on your server.

```php
use Illuminate\Support\Facades\DB;

$functions = DB::connection('clickhouse')
	->table('system.functions')
	->where('is_aggregate', 1)
	->where('name', 'like', 'quantile%')
	->orderBy('name')
	->pluck('name');
```

The [Laravel guide](packages/laravel/laravel-clickhouse/README.md) covers
`PREWHERE`, `FINAL`, migrations, and Eloquent models.

---

[Build and test locally](CONTRIBUTING.md) · [DBAL benchmarks](packages/doctrine/clickhouse-dbal/benchmarks/README.md) · [Laravel benchmarks](packages/laravel/laravel-clickhouse/benchmarks/README.md) · [Releases](RELEASING.md) · [MIT license](LICENSE)
