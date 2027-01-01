# Install ClickHouse for PHP

Use the [PHP image](#use-the-php-image) to try the drivers in Docker.
For an existing PHP installation, use [PIE](#install-with-pie) or
[build the extensions](#build-the-extensions).
Doctrine DBAL and Laravel need both `clickhouse` and `pdo_clickhouse`.

## Install with PIE

Install the native extension first. Run the second command for PDO, Doctrine DBAL, or Laravel.

```bash
pie install lucasacoutinho/ext-clickhouse:1.6.4
pie install lucasacoutinho/ext-clickhouse-pdo:1.6.4
```

Check the loaded modules with `php --ri clickhouse` and `php --ri pdo_clickhouse`.

## Use the PHP image

The PDO image includes the native extension. Check the loaded driver with
the PHP CLI.

```bash
docker run --rm ghcr.io/lucasacoutinho/ext-clickhouse-pdo:php8.5-v1.6.4 php --ri pdo_clickhouse
```

If you already run ClickHouse in a container named `clickhouse`, save the
[native client example](README.md#native-client) as `query.php` with an
opening `<?php` tag. Share the server's network namespace so the example
can connect to `127.0.0.1:9000`.

```bash
docker run --rm -i --network container:clickhouse \
  ghcr.io/lucasacoutinho/ext-clickhouse-pdo:php8.5-v1.6.4 php < query.php
```

## Build the extensions

Use PHP 7.4 through 8.6 with matching PHP development headers, `phpize`,
Autoconf, Make, a C++17 compiler, pkg-config, and OpenSSL development headers.
If you have multiple PHP installations, check that `php-config --version`
matches the PHP version that runs your application.

The native archive includes the C++ client.

```bash
curl -fLO https://github.com/lucasacoutinho/ext-clickhouse/releases/download/v1.6.4/php_clickhouse-v1.6.4-src.tgz
tar xzf php_clickhouse-v1.6.4-src.tgz
cd clickhouse-1.6.4
phpize
./configure --enable-clickhouse
make
make install
cd ..
```

For PDO, Doctrine DBAL, or Laravel, build the PDO driver next. It uses the headers installed
in the previous step.

```bash
curl -fLO https://github.com/lucasacoutinho/ext-clickhouse-pdo/releases/download/v1.6.4/php_pdo_clickhouse-v1.6.4-src.tgz
tar xzf php_pdo_clickhouse-v1.6.4-src.tgz
cd pdo_clickhouse-1.6.4
phpize
./configure --enable-pdo-clickhouse
make
make install
cd ..
```

Run `php --ini` to find the configuration files. Load the native extension
first. Include the second line only if you built the PDO driver.

```ini
extension=clickhouse
extension=pdo_clickhouse
```

Check each module with `php --ri clickhouse` or `php --ri pdo_clickhouse`.
Restart any long-running PHP workers that need the new modules.

## Add Doctrine DBAL

In a PHP 8.2 or newer project, install the Doctrine DBAL 4 driver with Composer.

```bash
composer require lucasacoutinho/clickhouse-dbal
```

See the [Doctrine DBAL configuration guide](packages/doctrine/clickhouse-dbal/README.md#configuration)
for standalone connections, Symfony DoctrineBundle setup, and Doctrine ORM.

## Add Laravel

In a Laravel 12 or 13 application, run the following command with PHP 8.2
or later.

```bash
composer require lucasacoutinho/clickhouse-laravel
```

The default connection uses `127.0.0.1:9000`, database `default`, and user
`default` with an empty password. For a remote server, set the
[connection variables](packages/laravel/laravel-clickhouse/README.md#configuration)
in the application's environment.

## Build the development version

Follow the [build and test instructions](CONTRIBUTING.md#build-and-test-the-drivers)
to run both drivers from this checkout.
