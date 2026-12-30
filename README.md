# ClickHouse PHP

Develop the native TCP client, the PDO driver and the Laravel integration in
this repository. Each package keeps its own manifest, release artifacts and
installation name.

| Package | Source and API documentation | Install |
| --- | --- | --- |
| Native | [native/ext-clickhouse](native/ext-clickhouse/README.md) | `pie install lucasacoutinho/ext-clickhouse` |
| PDO | [native/ext-clickhouse-pdo](native/ext-clickhouse-pdo/README.md) | `pie install lucasacoutinho/ext-clickhouse-pdo` |
| Laravel | [packages/laravel/laravel-clickhouse](packages/laravel/laravel-clickhouse/README.md) | `composer require lucasacoutinho/clickhouse-laravel` |

Install the native extension first. PDO uses its C++ headers and runtime.
Laravel requires both PHP extensions. The commands above install published
versions. The next coordinated version is **1.6.4**, with Laravel moving
directly from 1.4.3.

## Develop locally

Use a full clone and initialize the pinned C++ client.

```bash
git submodule update --init --recursive
```

The driver tests need the PHP CLI and development tools (including
`phpize`), a C++17 compiler, Make, pkg-config, OpenSSL development headers
and a disposable ClickHouse server. Laravel also needs Composer 2 and a
second ClickHouse server for cluster tests.

The following commands use an isolated copy of committed source because
`phpize` regenerates some tracked native build files. Run them from the
repository root. Adjust the ports to match your test servers.

```bash
work=$(mktemp -d)
git clone --recurse-submodules . "$work/clickhouse-php"
cd "$work/clickhouse-php"
export CLICKHOUSE_HOST=127.0.0.1 CLICKHOUSE_PORT=9000 CLICKHOUSE_PORT_2=9001
bash tools/test-drivers.sh

export PHP_INI_SCAN_DIR=":$PWD/native/modules.d"
cd packages/laravel/laravel-clickhouse
composer install
composer test:unit
composer test:integration
```

The test script compiles both extensions and writes a local PHP configuration.
Use the same `PHP_INI_SCAN_DIR` in the test shell to load the pair without
installing them system-wide. See the [Laravel contributor guide](packages/laravel/laravel-clickhouse/CONTRIBUTING.md)
for static checks and test configuration.

## Distribution

All development and pull requests belong here. The three original GitHub
repositories serve as distribution mirrors. The [publishing workflow](.github/workflows/publish.yml)
exports one directory as a repository root. Release tags live in the selected
mirror, so each package keeps its own Composer or PIE version history.
There is no combined root Composer package.

Preview committed package trees and exercise the publisher offline with Git
and Python 3.

```bash
python3 tools/distribute.py
python3 tools/test-distribution.py
```

The test creates disposable local Git repositories and allows only file
transport. See [Releasing](RELEASING.md) for setup, version checks and recovery.

## History

Import commit `1143a1e` joins three directory moves. Each move has the
original project head as its parent. The original commit IDs, authors and
tags remain available. Duplicate tag names are qualified by project, for
example `history/ext-clickhouse/v1.6.3` and
`history/ext-clickhouse-pdo/v1.6.3`. Branch snapshots are under
`history/<original-repository>/`.

```bash
git log --follow -- packages/laravel/laravel-clickhouse/src/ClickHouseConnection.php
git tag --list 'history/*'
git branch --all --list '*history/*'
```

The PHP projects are [MIT licensed](LICENSE). The C++ client remains a
separate Git submodule with its own license.
