# Contribute to ClickHouse for PHP

Open issues and pull requests in [clickhouse-php](https://github.com/lucasacoutinho/clickhouse-php).
Include the PHP, extension, and ClickHouse versions when reporting a bug.
A query that reproduces the problem against `numbers()` or a temporary
table makes a good regression test.

## Build and test the drivers

Install the [build dependencies](INSTALL.md#build-the-extensions). Use
disposable ClickHouse servers for tests. The driver suites need one server,
and the Laravel cluster tests need a second.

`phpize` regenerates files under `native/ext-clickhouse/build`. To keep
your working tree clean, build a separate clone of the committed code.
Run these commands from the repository root.

```bash
work=$(mktemp -d)
git clone --recurse-submodules . "$work/clickhouse-php"
cd "$work/clickhouse-php"
export CLICKHOUSE_HOST=127.0.0.1 CLICKHOUSE_PORT=9000 CLICKHOUSE_PORT_2=9001
bash tools/test-drivers.sh
```

The script compiles both modules, runs the PHPT suites, and writes
`native/modules.d/clickhouse.ini`. Load the modules in the current shell
to test the PHP API without installing them system-wide.

```bash
export PHP_INI_SCAN_DIR=":$PWD/native/modules.d"
php --ri clickhouse
php --ri pdo_clickhouse
```

## Test Laravel

Run these commands in the same shell, starting at the root of the build clone.

```bash
cd packages/laravel/laravel-clickhouse
composer install
composer test:unit
composer test:integration
```

The [Laravel contributor guide](packages/laravel/laravel-clickhouse/CONTRIBUTING.md)
covers formatting, static analysis, and connection settings.

## Test Doctrine DBAL

Run these commands in the same shell, starting at the root of the build clone.

```bash
cd packages/doctrine/clickhouse-dbal
composer install
composer check
composer test:integration
```

The [Doctrine DBAL contributor guide](packages/doctrine/clickhouse-dbal/CONTRIBUTING.md)
covers formatting, static analysis, and connection settings.

## Look up a change before the repository merge

Use `git log --follow` to trace a file across its directory move. The original
tags and branch snapshots use a `history/<repository>/` prefix to keep
identical version names distinct.

```bash
git log --follow -- packages/laravel/laravel-clickhouse/src/ClickHouseConnection.php
git tag --list 'history/*'
git branch --all --list '*history/*'
```

## Check package exports

From a full clone, run the following commands with Python 3. The test
uses temporary Git repositories and allows only local file transport.

```bash
python3 tools/distribute.py
python3 tools/test-distribution.py
```

See [Releasing](RELEASING.md) for the distribution workflow.
