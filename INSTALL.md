# Install ClickHouse for PHP

Use the [PHP image](#use-the-php-image) to try the drivers in Docker.
To add them to an existing PHP installation, [build the extensions](#build-the-extensions).
Laravel needs both `clickhouse` and `pdo_clickhouse`.

## Use the PHP image

The PDO image includes the native extension. Check the loaded driver with
the PHP CLI.

```bash
docker run --rm ghcr.io/lucasacoutinho/ext-clickhouse-pdo:php8.5-v1.6.3 php --ri pdo_clickhouse
```

If you already run ClickHouse in a container named `clickhouse`, save the
[native client example](README.md#native-client) as `query.php` with an
opening `<?php` tag. Share the server's network namespace so the example
can connect to `127.0.0.1:9000`.

```bash
docker run --rm -i --network container:clickhouse \
  ghcr.io/lucasacoutinho/ext-clickhouse-pdo:php8.5-v1.6.3 php < query.php
```

## Build the extensions

Use PHP 7.4 through 8.6 with matching PHP development headers, `phpize`,
Autoconf, Make, a C++17 compiler, pkg-config, and OpenSSL development headers.
If you have multiple PHP installations, check that `php-config --version`
matches the PHP version that runs your application.

The v1.6.3 release archives have filenames that PIE cannot resolve. Download
them directly from GitHub. The native archive includes the C++ client.

```bash
curl -fLO https://github.com/lucasacoutinho/ext-clickhouse/releases/download/v1.6.3/php_clickhouse-1.6.3-src.tgz
tar xzf php_clickhouse-1.6.3-src.tgz
cd clickhouse-1.6.3
phpize
./configure --enable-clickhouse
make
make install
cd ..
```

For PDO or Laravel, build the PDO driver next. It uses the headers installed
in the previous step.

```bash
curl -fLO https://github.com/lucasacoutinho/ext-clickhouse-pdo/releases/download/v1.6.3/pdo_clickhouse-1.6.3-src.tgz
tar xzf pdo_clickhouse-1.6.3-src.tgz
cd pdo_clickhouse-1.6.3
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

The examples in the [main README](README.md) work on the published packages.
To try the 1.6.4 streaming and insert APIs, [build both drivers from this checkout](CONTRIBUTING.md#build-and-test-the-drivers).
