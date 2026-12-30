#!/usr/bin/env bash
# Run in a disposable checkout. phpize updates tracked native build files.
set -euo pipefail
cd "$(dirname "$0")/../native"
native_dir="$PWD/ext-clickhouse"
pdo_dir="$PWD/ext-clickhouse-pdo"
export TEST_PHP_EXECUTABLE
TEST_PHP_EXECUTABLE=$(command -v php)
export REPORT_EXIT_STATUS=1

build() {
    phpize
    ./configure "$1"
    make -j"${JOBS:-$(nproc)}"
}

cd "$native_dir"
build --enable-clickhouse
modules=(-d "extension=$native_dir/modules/clickhouse.so")
php -n "${modules[@]}" "$pdo_dir/tools/verify-native-runtime.php"
php -n run-tests.php -n "${modules[@]}" --show-diff -q tests/*.phpt

cd "$pdo_dir"
build --enable-pdo-clickhouse
if ! php -n -r 'exit(extension_loaded("pdo") ? 0 : 1);'; then
    modules+=(-d extension=pdo)
fi
modules+=(-d "extension=$pdo_dir/modules/pdo_clickhouse.so")
php -n "${modules[@]}" -r '
    exit(phpversion("clickhouse") === phpversion("pdo_clickhouse")
        && in_array("clickhouse", PDO::getAvailableDrivers(), true)
        && function_exists("pdo_clickhouse_insert_block") ? 0 : 1);
'
php -n run-tests.php -n "${modules[@]}" --show-diff -q tests/*.phpt

# The PHP CLI can load this pair alongside its usual extensions without sudo.
mkdir -p ../modules.d
printf 'extension="%s"\n' "$native_dir/modules/clickhouse.so" \
    "$pdo_dir/modules/pdo_clickhouse.so" > ../modules.d/clickhouse.ini
