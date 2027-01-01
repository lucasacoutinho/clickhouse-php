# Contributing

Send pull requests to [clickhouse-php](https://github.com/lucasacoutinho/clickhouse-php).
Run the commands below from `packages/doctrine/clickhouse-dbal`.

## Local requirements

- PHP 8.2 or newer
- Composer 2
- `ext-clickhouse` and `ext-pdo_clickhouse` 1.6.4 or newer within 1.6.x
- A disposable ClickHouse server for integration tests

Install dependencies:

```bash
composer install
```

Run the local quality gate:

```bash
composer validate --strict
composer format:check
composer analyse
composer test:unit
composer test:integration
```

The integration suite uses these defaults:

```dotenv
CLICKHOUSE_HOST=127.0.0.1
CLICKHOUSE_PORT=9000
CLICKHOUSE_DATABASE=default
CLICKHOUSE_USERNAME=default
CLICKHOUSE_PASSWORD=
```

Use `composer format` to apply the Pint formatting rules.
