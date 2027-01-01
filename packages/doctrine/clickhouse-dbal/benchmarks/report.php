<?php

declare(strict_types=1);

/**
 * @return array<string, mixed>
 */
function loadResult(string $path): array
{
    if (! is_file($path)) {
        throw new RuntimeException("Benchmark result [{$path}] does not exist.");
    }

    $contents = file_get_contents($path);

    if ($contents === false) {
        throw new RuntimeException("Unable to read benchmark result [{$path}].");
    }

    $result = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($result)) {
        throw new RuntimeException("Invalid benchmark result [{$path}].");
    }

    return $result;
}

function textValue(array $values, string $key): string
{
    $value = $values[$key] ?? null;

    if (! is_string($value) && ! is_numeric($value)) {
        throw new RuntimeException("Benchmark field [{$key}] is missing.");
    }

    return (string) $value;
}

/**
 * @param  list<float>  $values
 */
function median(array $values): float
{
    if ($values === []) {
        throw new RuntimeException('Cannot take the median of an empty set.');
    }

    sort($values, SORT_NUMERIC);
    $count = count($values);

    if ($count % 2 === 0) {
        return ($values[intdiv($count, 2) - 1] + $values[intdiv($count, 2)]) / 2.0;
    }

    return $values[intdiv($count, 2)];
}

/**
 * @param  list<float>  $values
 */
function spreadPercent(array $values): float
{
    $median = median($values);

    if ($median <= 0) {
        throw new RuntimeException('Cannot compute a spread around a non-positive median.');
    }

    return ((max($values) - min($values)) / $median) * 100.0;
}

function resultPeakRss(array $result): int
{
    $peakRssKb = $result['peak_rss_kb'] ?? null;

    if (! is_int($peakRssKb) || $peakRssKb <= 0) {
        throw new RuntimeException('Benchmark peak RSS is missing.');
    }

    return $peakRssKb;
}

/**
 * @param  list<array<string, mixed>>  $results
 * @return array<string, list<array<string, mixed>>>
 */
function groupResults(array $results, string $key): array
{
    $groups = [];

    foreach ($results as $result) {
        $value = $result[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw new RuntimeException("Benchmark field [{$key}] is missing.");
        }

        $groups[$value][] = $result;
    }

    return $groups;
}

/**
 * @param  list<array<string, mixed>>  $results
 * @return array<string, mixed>
 */
function runtimeMetadata(array $result): array
{
    $runtime = $result['runtime'] ?? null;

    if (! is_array($runtime)) {
        throw new RuntimeException('Benchmark runtime metadata is missing.');
    }

    return $runtime;
}

/**
 * @param  list<array<string, mixed>>  $results
 */
function requireSharedDataset(array $results): int
{
    $rows = $results[0]['dataset_rows'] ?? null;

    if (! is_int($rows) || $rows <= 0) {
        throw new RuntimeException('Benchmark dataset row count is missing.');
    }

    foreach ($results as $result) {
        if (($result['dataset_rows'] ?? null) !== $rows) {
            throw new RuntimeException('Benchmark results used different datasets.');
        }
    }

    return $rows;
}

/**
 * @param  list<array<string, mixed>>  $results
 * @return list<float>
 */
function workloadMedians(array $results, string $key, bool $required): array
{
    $medians = [];

    foreach ($results as $result) {
        $workloads = $result['workloads'] ?? null;

        if (! is_array($workloads)) {
            throw new RuntimeException('Benchmark workload results are missing.');
        }

        if (! array_key_exists($key, $workloads) || $workloads[$key] === null) {
            continue;
        }

        $metric = $workloads[$key];

        if (! is_array($metric)) {
            throw new RuntimeException("Workload [{$key}] has invalid data.");
        }

        $median = $metric['median_ms'] ?? null;

        if (! is_numeric($median) || (float) $median <= 0.0) {
            throw new RuntimeException("Workload [{$key}] has invalid timing data.");
        }

        $medians[] = (float) $median;
    }

    if ($required && count($medians) !== count($results)) {
        throw new RuntimeException("Workload [{$key}] is missing from at least one round.");
    }

    if (! $required && $medians !== [] && count($medians) !== count($results)) {
        throw new RuntimeException("Workload [{$key}] is only present in some rounds.");
    }

    return $medians;
}

/**
 * @param  list<array<string, mixed>>  $results
 */
function printDbalReport(array $results): void
{
    $groups = groupResults($results, 'stack');

    if (! isset($groups['native'], $groups['fod'])) {
        throw new RuntimeException('Expected native and FOD benchmark results.');
    }

    $native = $groups['native'];
    $fod = $groups['fod'];

    if (count($native) !== count($fod)) {
        throw new RuntimeException('Native and FOD benchmark results have different round counts.');
    }

    $datasetRows = requireSharedDataset($results);
    $nativeRuntime = runtimeMetadata($native[0]);
    $fodRuntime = runtimeMetadata($fod[0]);
    $rounds = count($native);

    $nativePeak = array_map(
        static fn (array $result): float => resultPeakRss($result) / 1024.0,
        $native,
    );
    $fodPeak = array_map(
        static fn (array $result): float => resultPeakRss($result) / 1024.0,
        $fod,
    );

    echo "# ClickHouse DBAL benchmark\n\n";
    printf(
        "- Native: `%s` on Doctrine DBAL `%s` (source `%s`)\n",
        textValue($nativeRuntime, 'package'),
        textValue($nativeRuntime, 'doctrine_dbal'),
        textValue($native[0], 'source'),
    );
    printf(
        "- FriendsOfDoctrine: `%s` on Doctrine DBAL `%s` via `smi2/phpclickhouse %s` (source `%s`)\n",
        textValue($fodRuntime, 'package'),
        textValue($fodRuntime, 'doctrine_dbal'),
        textValue($fodRuntime, 'clickhouse_client'),
        textValue($fod[0], 'source'),
    );
    printf("- PHP: `%s`\n", textValue($nativeRuntime, 'php'));
    printf("- ClickHouse: `%s`\n", textValue($nativeRuntime, 'server'));
    printf("- Dataset: `%s` rows\n", number_format($datasetRows));
    printf("- Rounds: `%d` per stack\n", $rounds);
    printf(
        "- Peak RSS (median of rounds): native `%.1f MiB` (spread %.1f%%), FriendsOfDoctrine `%.1f MiB` (spread %.1f%%)\n\n",
        median($nativePeak),
        spreadPercent($nativePeak),
        median($fodPeak),
        spreadPercent($fodPeak),
    );

    $labels = [
        'cold_connect_select_1' => 'Cold connect + SELECT 1',
        'reused_select_1' => 'Reused connection SELECT 1',
        'point_lookup' => 'Indexed point lookup (QueryBuilder)',
        'aggregate_1m_rows' => 'Aggregate 1M rows',
        'fetch_1000_rows' => 'Fetch 1,000 rows',
        'fetch_100k_rows' => 'Fetch 100,000 rows',
        'insert_100_rows' => 'Insert 100 rows',
        'insert_10k_rows_batch' => 'Insert 10,000 rows (SQL batch)',
        'insert_10k_rows_native_block' => 'Insert 10,000 rows (native block)',
    ];

    echo "| Workload | Native median ms (spread) | FOD median ms (spread) | Speedup (FOD ÷ native) |\n";
    echo "|---|---:|---:|---:|\n";

    foreach ($labels as $key => $label) {
        $nativeMedians = workloadMedians($native, $key, true);
        $fodMedians = workloadMedians($fod, $key, $key !== 'insert_10k_rows_native_block');
        $nativeMedian = median($nativeMedians);
        $nativeSpread = spreadPercent($nativeMedians);

        if ($fodMedians === []) {
            printf(
                "| %s | %.3f ms (spread %.1f%%) | — | — |\n",
                $label,
                $nativeMedian,
                $nativeSpread,
            );

            continue;
        }

        $fodMedian = median($fodMedians);
        $fodSpread = spreadPercent($fodMedians);
        $fodToNativeRatio = $fodMedian / $nativeMedian;

        printf(
            "| %s | %.3f ms (spread %.1f%%) | %.3f ms (spread %.1f%%) | %.2f× |\n",
            $label,
            $nativeMedian,
            $nativeSpread,
            $fodMedian,
            $fodSpread,
            $fodToNativeRatio,
        );
    }

    echo "\n";
    echo 'Medians are the median of per-round medians, excluding warmups. ';
    echo 'Spread is `(max − min) ÷ median` across rounds. ';
    echo "A speedup above 1 means native was faster; below 1 means FriendsOfDoctrine was faster.\n";
}

/**
 * @param  list<array<string, mixed>>  $results
 */
function printStreamingReport(array $results): void
{
    $groups = groupResults($results, 'mode');
    $labels = [
        'stream' => 'Streaming cursor (`ClickHouseConnection::streamAssociative`)',
        'buffered' => 'Buffered (`max_buffered_bytes = 256 MiB`)',
        'fod' => 'FriendsOfDoctrine HTTP (`fetchAllAssociative`)',
    ];

    foreach (array_keys($groups) as $mode) {
        if (! isset($labels[$mode])) {
            throw new RuntimeException("Unknown streaming benchmark mode [{$mode}].");
        }
    }

    foreach (array_keys($labels) as $mode) {
        if (! isset($groups[$mode])) {
            throw new RuntimeException("Streaming benchmark mode [{$mode}] is missing.");
        }
    }

    $roundCounts = array_map('count', $groups);

    if (count(array_unique($roundCounts)) !== 1) {
        throw new RuntimeException('Streaming benchmark modes have different round counts.');
    }

    $rows = $results[0]['rows'] ?? null;

    if (! is_int($rows) || $rows <= 0) {
        throw new RuntimeException('Streaming benchmark row count is missing.');
    }

    foreach ($results as $result) {
        if (($result['rows'] ?? null) !== $rows) {
            throw new RuntimeException('Streaming benchmark results read different row counts.');
        }
    }

    $rounds = count($groups['stream']);

    printf("# ClickHouse DBAL streaming benchmark\n\n");
    printf("- Rows read: `%s`\n", number_format($rows));
    printf("- Rounds: `%d` per mode\n", $rounds);
    echo "- SQL: `SELECT number AS id, repeat('x', 128) AS payload FROM numbers(1000000) SETTINGS max_block_size = 4096, max_threads = 1`\n\n";
    echo "| Mode | Peak RSS median (MiB) | Spread | Rounds |\n";
    echo "|---|---:|---:|---:|\n";

    foreach ($labels as $mode => $label) {
        $peakValues = array_map(
            static fn (array $result): float => resultPeakRss($result) / 1024.0,
            $groups[$mode],
        );

        printf(
            "| %s | %.1f MiB | %.1f%% | %d |\n",
            $label,
            median($peakValues),
            spreadPercent($peakValues),
            count($peakValues),
        );
    }

    echo "\n";
    echo 'Peak RSS is the process high-water mark from `/proc/self/status` in a fresh PHP process. ';
    echo "Spread is `(max − min) ÷ median` across rounds.\n";
}

$mode = $argv[1] ?? '';
$paths = array_slice($argv, 2);

if (! in_array($mode, ['dbal', 'streaming'], true) || $paths === []) {
    fwrite(STDERR, "Usage: php report.php <dbal|streaming> <result.json>...\n");
    exit(2);
}

$results = array_map(loadResult(...), $paths);

if ($mode === 'dbal') {
    printDbalReport($results);
} else {
    printStreamingReport($results);
}
