<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Driver;

use ClickHouse\DBAL\Exception\InvalidConfigurationException;

final class DsnBuilder
{
    /**
     * Build a validated pdo_clickhouse DSN string from DBAL connection parameters.
     *
     * ClickHouse-specific options may be provided either at the top level of
     * $params or inside $params['driverOptions'].
     *
     * @param  array<string, mixed>  $params
     *
     * @psalm-suppress MixedAssignment DSN options are validated before concatenation.
     */
    public static function build(array $params): string
    {
        $options = self::mergedOptions($params);

        $host = self::dsnValue($options['host'] ?? '127.0.0.1', 'host');
        $port = self::integer($options['port'] ?? 9000, 'port', 1, 65535);
        $database = self::dsnValue($options['dbname'] ?? $options['database'] ?? 'default', 'dbname');

        $dsn = "clickhouse:host={$host};port={$port};dbname={$database}";

        $compressionValue = $options['compression'] ?? null;
        if ($compressionValue !== null && $compressionValue !== '') {
            $compression = strtolower(self::dsnValue($compressionValue, 'compression'));
            if (! in_array($compression, ['none', 'lz4', 'zstd'], true)) {
                throw InvalidConfigurationException::forOption(
                    'ClickHouse compression must be one of: none, lz4, zstd.'
                );
            }

            $dsn .= ';compression='.$compression;
        }

        foreach (['max_buffered_rows', 'max_buffered_bytes'] as $option) {
            if (isset($options[$option]) && $options[$option] !== '') {
                $value = self::integer($options[$option], $option, 1, PHP_INT_MAX);
                $dsn .= ';'.$option.'='.$value;
            }
        }

        foreach (['recv_timeout_ms', 'send_timeout_ms'] as $option) {
            if (isset($options[$option]) && $options[$option] !== '') {
                $value = self::integer($options[$option], $option, 0, 2147483647);
                $dsn .= ';'.$option.'='.$value;
            }
        }

        $tlsOptions = [
            'ca_path' => $options['ca_path'] ?? $options['ssl_ca_path'] ?? $options['ssl_capath'] ?? null,
            'ca_file' => $options['ca_file'] ?? $options['ssl_ca_file'] ?? $options['ssl_ca'] ?? null,
            'client_cert' => $options['client_cert'] ?? $options['ssl_client_cert'] ?? $options['ssl_cert'] ?? null,
            'client_key' => $options['client_key'] ?? $options['ssl_client_key'] ?? $options['ssl_key'] ?? null,
        ];

        $skipVerify = self::boolean(
            $options['skip_verify'] ?? $options['ssl_skip_verify'] ?? false,
            'skip_verify',
        );
        $ssl = self::boolean($options['ssl'] ?? false, 'ssl') || $skipVerify;
        foreach ($tlsOptions as $value) {
            if ($value !== null && $value !== '') {
                $ssl = true;
            }
        }

        $hasClientCert = $tlsOptions['client_cert'] !== null && $tlsOptions['client_cert'] !== '';
        $hasClientKey = $tlsOptions['client_key'] !== null && $tlsOptions['client_key'] !== '';
        if ($hasClientCert !== $hasClientKey) {
            throw InvalidConfigurationException::forOption(
                'ClickHouse TLS client certificate and client key must be configured together.'
            );
        }

        if ($ssl) {
            $dsn .= ';ssl=true';

            if ($skipVerify) {
                $dsn .= ';skip_verify=true';
            }

            foreach ($tlsOptions as $name => $value) {
                if ($value !== null && $value !== '') {
                    $dsn .= ';'.$name.'='.self::dsnValue($value, "TLS {$name}");
                }
            }
        }

        return $dsn;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function mergedOptions(array $params): array
    {
        $driverOptions = $params['driverOptions'] ?? [];
        if (! is_array($driverOptions)) {
            throw InvalidConfigurationException::forOption('ClickHouse driverOptions must be an array.');
        }

        /** @var array<string, mixed> $stringDriverOptions */
        $stringDriverOptions = [];
        /** @psalm-suppress MixedAssignment Driver options are validated individually by callers. */
        foreach ($driverOptions as $key => $value) {
            if (is_string($key)) {
                $stringDriverOptions[$key] = $value;
            }
        }

        return array_merge($params, $stringDriverOptions);
    }

    public static function integer(mixed $value, string $label, int $minimum, int $maximum): int
    {
        $validated = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT)
            : false;

        if ($validated === false || $validated < $minimum || $validated > $maximum) {
            throw InvalidConfigurationException::forOption(
                "ClickHouse {$label} must be an integer between {$minimum} and {$maximum}."
            );
        }

        return $validated;
    }

    public static function boolean(mixed $value, string $label): bool
    {
        $validated = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        if ($validated === null) {
            throw InvalidConfigurationException::forOption(
                "ClickHouse {$label} must be a boolean."
            );
        }

        return $validated;
    }

    /**
     * Validate and return the configured transaction handling mode ("throw" or "passthrough").
     *
     * @param  array<string, mixed>  $params
     * @return 'throw'|'passthrough'
     */
    public static function transactionMode(array $params): string
    {
        $merged = self::mergedOptions($params);
        $mode = $merged['transactions'] ?? 'throw';

        if (! is_string($mode) || ! in_array($mode, ['throw', 'passthrough'], true)) {
            throw InvalidConfigurationException::forOption(
                'ClickHouse transactions must be configured as "throw" or "passthrough".'
            );
        }

        return $mode;
    }

    /**
     * Validate and expand configured cluster node parameter sets, or return an empty list
     * when single-node configuration is used.
     *
     * @param  array<string, mixed>  $params
     * @return list<array<string, mixed>>
     *
     * @psalm-suppress MixedAssignment Cluster node entries are validated before merging.
     */
    public static function clusterNodes(array $params): array
    {
        $merged = self::mergedOptions($params);
        if (! array_key_exists('cluster', $merged) || $merged['cluster'] === null) {
            return [];
        }

        $cluster = $merged['cluster'];
        if (! is_array($cluster) || $cluster === []) {
            throw InvalidConfigurationException::forOption(
                'ClickHouse cluster must be a non-empty list of node configurations.'
            );
        }

        $baseParams = $params;
        unset($baseParams['cluster']);
        if (isset($baseParams['driverOptions']) && is_array($baseParams['driverOptions'])) {
            unset($baseParams['driverOptions']['cluster']);
        }

        $nodes = [];
        foreach ($cluster as $node) {
            if (! is_array($node) || ! isset($node['host']) || ! is_string($node['host']) || trim($node['host']) === '') {
                throw InvalidConfigurationException::forOption(
                    'Each ClickHouse cluster node must define a non-empty string host.'
                );
            }

            /** @var array<string, mixed> $nodeParams */
            $nodeParams = array_merge($baseParams, $node);
            if (isset($node['driverOptions']) && is_array($node['driverOptions']) && isset($baseParams['driverOptions']) && is_array($baseParams['driverOptions'])) {
                $nodeParams['driverOptions'] = array_merge($baseParams['driverOptions'], $node['driverOptions']);
            }

            // Validate each node's DSN eagerly so misconfigured nodes fail fast.
            self::build($nodeParams);
            $nodes[] = $nodeParams;
        }

        return $nodes;
    }

    /**
     * Validate and return retry settings for lost connections.
     *
     * @param  array<string, mixed>  $params
     * @return array{retries: int, backoffMs: int, retryWrites: bool}
     */
    public static function retryConfig(array $params): array
    {
        $merged = self::mergedOptions($params);

        $retries = self::integer($merged['retries'] ?? 0, 'retries', 0, 100);
        $backoffMs = self::integer($merged['retry_backoff_ms'] ?? 100, 'retry_backoff_ms', 0, 5000);
        $retryWrites = self::boolean($merged['retry_writes'] ?? false, 'retry_writes');

        return [
            'retries' => $retries,
            'backoffMs' => $backoffMs,
            'retryWrites' => $retryWrites,
        ];
    }

    private static function dsnValue(mixed $value, string $label): string
    {
        if (! is_string($value) && ! is_int($value)) {
            throw InvalidConfigurationException::forOption("ClickHouse {$label} must be a string.");
        }

        $value = (string) $value;

        if (
            $value === ''
            || str_contains($value, ';')
            || preg_match('/[\x00-\x1F\x7F]/', $value)
        ) {
            throw InvalidConfigurationException::forOption(
                "Invalid ClickHouse {$label}: empty values, semicolons, and control characters are not allowed."
            );
        }

        return $value;
    }
}
