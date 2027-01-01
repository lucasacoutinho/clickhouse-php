#!/usr/bin/env bash
set -euo pipefail

suite="${1:-all}"
case "$suite" in
    dbal|streaming|all) ;;
    *) echo "Usage: run.sh [dbal|streaming|all]" >&2; exit 2 ;;
esac

if [[ -n "${BENCHMARK_ROUNDS:-}" && ! "$BENCHMARK_ROUNDS" =~ ^[1-9][0-9]*$ ]]; then
    echo "BENCHMARK_ROUNDS must be a positive integer." >&2
    exit 2
fi

benchmark_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
package_dir="$(cd "$benchmark_dir/.." && pwd)"
project="clickhouse-dbal-bench-$$"
temporary_results=0
if [[ -z "${BENCHMARK_RESULTS_DIR:-}" ]]; then
    BENCHMARK_RESULTS_DIR="$(mktemp -d /tmp/clickhouse-dbal-bench.XXXXXXXX)"
    temporary_results=1
fi
mkdir -p "$BENCHMARK_RESULTS_DIR"
BENCHMARK_RESULTS_DIR="$(cd "$BENCHMARK_RESULTS_DIR" && pwd)"
export BENCHMARK_RESULTS_DIR

compose() {
    docker compose --project-name "$project" --file "$benchmark_dir/compose.yaml" "$@"
}

cleanup() {
    compose down --volumes --remove-orphans >/dev/null 2>&1 || true
    if ((temporary_results)); then
        rm -rf -- "$BENCHMARK_RESULTS_DIR"
    fi
}
trap cleanup EXIT

run_php() {
    compose run --rm --no-TTY --no-deps --user "$(id -u):$(id -g)" benchmark php -d memory_limit=-1 "$@"
}

# In the monorepo the two extensions can be tested before a release image exists.
root="$(git -C "$package_dir" rev-parse --show-toplevel 2>/dev/null || true)"
if [[ -z "${BENCHMARK_BASE_IMAGE:-}" && -n "$root" && -f "$root/tools/benchmark.Dockerfile" ]]; then
    export BENCHMARK_BASE_IMAGE=clickhouse-php-benchmark-base:local
    docker build -f "$root/tools/benchmark.Dockerfile" -t "$BENCHMARK_BASE_IMAGE" "$root/native"
fi
if [[ -n "$root" ]]; then
    NATIVE_SOURCE_REF="$(git -C "$root" rev-parse --short=12 HEAD)"
    if ! git -C "$package_dir" diff --quiet HEAD -- composer.json src; then
        NATIVE_SOURCE_REF="$NATIVE_SOURCE_REF-dirty"
    fi
    export NATIVE_SOURCE_REF
fi

expected_rows=0
run_dbal() {
    local rounds="$1" round stack path
    local -a stacks=(native fod)
    local -a native_results=() fod_results=()

    for ((round = 1; round <= rounds; round++)); do
        for stack in "${stacks[@]}"; do
            path="/results/$stack-$round.json"
            run_php benchmark.php "$stack" "$path"
            if [[ "$stack" == "native" ]]; then
                native_results+=("$path")
            else
                fod_results+=("$path")
            fi
        done
        stacks=("${stacks[1]}" "${stacks[0]}")
    done

    run_php report.php dbal "${native_results[@]}" "${fod_results[@]}"

    # 23 inserts of 100 rows and 17 inserts of 10,000 rows per stack,
    # plus the 17 native-only block inserts of 10,000 rows.
    local rows_per_round=$((2 * (23 * 100 + 17 * 10000) + 17 * 10000))
    expected_rows=$((expected_rows + rounds * rows_per_round))
}

run_streaming() {
    local rounds="$1" round mode path
    local -a modes=(stream buffered fod)
    local -a memory_results=()

    for ((round = 1; round <= rounds; round++)); do
        for mode in "${modes[@]}"; do
            path="/results/memory-$mode-$round.json"
            run_php streaming.php "$mode" "$path"
            memory_results+=("$path")
        done
    done

    run_php report.php streaming "${memory_results[@]}"
}

compose build benchmark
compose up --detach --wait clickhouse
compose exec --no-TTY clickhouse clickhouse-client --multiquery < "$benchmark_dir/setup.sql"
case "$suite" in
    dbal) run_dbal "${BENCHMARK_ROUNDS:-3}" ;;
    streaming) run_streaming "${BENCHMARK_ROUNDS:-3}" ;;
    all)
        run_dbal "${BENCHMARK_ROUNDS:-3}"
        run_streaming "${BENCHMARK_ROUNDS:-3}"
        ;;
esac

if ((expected_rows)); then
    actual_rows="$(compose exec --no-TTY clickhouse clickhouse-client --multiquery --query "
        SYSTEM FLUSH LOGS;
        SELECT sum(written_rows) FROM system.query_log
        WHERE type = 'QueryFinish' AND query_kind = 'Insert' AND has(tables, 'default.benchmark_sink')")"
    if [[ "$actual_rows" != "$expected_rows" ]]; then
        echo "Inserted $actual_rows rows, expected $expected_rows." >&2
        exit 1
    fi
    echo "Verified $actual_rows inserted rows."
fi
