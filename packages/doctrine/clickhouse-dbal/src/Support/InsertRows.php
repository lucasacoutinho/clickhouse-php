<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Support;

use Generator;
use InvalidArgumentException;

/** @internal */
final class InsertRows
{
    /**
     * Validate every row of an array before sending even the first chunk.
     *
     * @param  array<array-key, mixed>  $values
     * @param  array<string, string>  $types
     * @return list<array<string, mixed>>
     *
     * @psalm-suppress MixedAssignment Rows are validated below.
     */
    public static function normalize(array $values, array $types): array
    {
        if ($values === []) {
            return [];
        }

        if (! is_array($values[array_key_first($values)]) || self::sameKeys($values, $types)) {
            $values = [$values];
        }

        $normalized = [];
        foreach ($values as $row) {
            self::validate($row, $types);
            $normalized[] = $row;
        }

        return $normalized;
    }

    /**
     * @param  iterable<array-key, mixed>  $values
     * @param  array<string, string>  $types
     * @return Generator<int, list<array<string, mixed>>>
     */
    public static function chunks(iterable $values, int $chunkSize, array $types): Generator
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('ClickHouse insert chunk size must be at least 1.');
        }

        if ($types === []) {
            throw new InvalidArgumentException('ClickHouse native inserts require at least one column type.');
        }

        if (is_array($values)) {
            $chunk = [];
            foreach (self::normalize($values, $types) as $row) {
                $chunk[] = $row;
                if (count($chunk) === $chunkSize) {
                    yield $chunk;
                    $chunk = [];
                }
            }

            if ($chunk !== []) {
                yield $chunk;
            }

            return;
        }

        $chunk = [];
        /** @psalm-suppress MixedAssignment Streamed rows are validated below. */
        foreach ($values as $row) {
            self::validate($row, $types);
            $chunk[] = $row;
            if (count($chunk) === $chunkSize) {
                yield $chunk;
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * Chunk associative rows for SQL VALUES batch inserts without requiring an
     * explicit native type map. Arrays are validated up front; iterables are
     * validated as chunks arrive.
     *
     * @param  iterable<array-key, mixed>  $values
     * @return Generator<int, non-empty-list<array<string, mixed>>>
     */
    public static function batchChunks(iterable $values, int $chunkSize): Generator
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('ClickHouse insert chunk size must be at least 1.');
        }

        if (is_array($values)) {
            if ($values === []) {
                return;
            }

            $firstKey = array_key_first($values);
            if (! is_array($values[$firstKey])) {
                $values = [$values];
            }

            $expectedColumns = null;
            $columnCount = 0;
            $normalized = [];
            /** @psalm-suppress MixedAssignment Rows are validated below. */
            foreach ($values as $row) {
                $normalized[] = self::validateBatchRow($row, $expectedColumns, $columnCount);
            }

            $total = count($normalized);
            if ($total <= $chunkSize) {
                yield $normalized;

                return;
            }

            for ($offset = 0; $offset < $total; $offset += $chunkSize) {
                /** @var non-empty-list<array<string, mixed>> $slice */
                $slice = array_slice($normalized, $offset, $chunkSize);
                yield $slice;
            }

            return;
        }

        $expectedColumns = null;
        $columnCount = 0;
        $chunk = [];
        /** @psalm-suppress MixedAssignment Streamed rows are validated below. */
        foreach ($values as $row) {
            $chunk[] = self::validateBatchRow($row, $expectedColumns, $columnCount);
            if (count($chunk) === $chunkSize) {
                yield $chunk;
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * @param  list<string>|null  $expectedColumns
     *
     * @param-out list<string> $expectedColumns
     *
     * @return array<string, mixed>
     */
    private static function validateBatchRow(mixed $row, ?array &$expectedColumns, int &$columnCount): array
    {
        if (! is_array($row) || $row === []) {
            throw new InvalidArgumentException('ClickHouse batch insert rows must be non-empty associative arrays.');
        }

        if ($expectedColumns === null) {
            $expectedColumns = [];
            foreach (array_keys($row) as $key) {
                if (! is_string($key) || $key === '') {
                    throw new InvalidArgumentException('ClickHouse batch insert columns must be non-empty strings.');
                }
                $expectedColumns[] = $key;
            }
            $columnCount = count($expectedColumns);

            /** @var array<string, mixed> $row */
            return $row;
        }

        if (count($row) !== $columnCount) {
            throw new InvalidArgumentException('All rows in a ClickHouse batch insert must have the same columns.');
        }

        foreach ($expectedColumns as $column) {
            if (! array_key_exists($column, $row)) {
                throw new InvalidArgumentException('All rows in a ClickHouse batch insert must have the same columns.');
            }
        }

        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * @param  array<string, string>  $types
     *
     * @phpstan-assert array<string, mixed> $row
     *
     * @psalm-assert array<string, mixed> $row
     */
    private static function validate(mixed $row, array $types): void
    {
        if (! is_array($row) || $row === []) {
            throw new InvalidArgumentException('ClickHouse insert rows must be non-empty arrays.');
        }

        if (count($row) !== count($types)) {
            throw new InvalidArgumentException('ClickHouse insert rows must have the same column names as the type map.');
        }

        foreach (array_keys($types) as $column) {
            if (! array_key_exists($column, $row)) {
                throw new InvalidArgumentException('ClickHouse insert rows must have the same column names as the type map.');
            }

            /** @psalm-suppress MixedAssignment Each cell is validated before encoding. */
            $value = $row[$column];
            if ($value === null || is_scalar($value)) {
                continue;
            }

            if (is_array($value)) {
                array_walk_recursive($value, self::validateNativeValue(...));
            } else {
                self::validateNativeValue($value);
            }
        }
    }

    private static function validateNativeValue(mixed $value): void
    {
        if ($value !== null && ! is_scalar($value)) {
            throw new InvalidArgumentException(
                'ClickHouse native inserts require scalar, array or null values.'
            );
        }
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @param  array<string, string>  $types
     */
    private static function sameKeys(array $row, array $types): bool
    {
        return count($row) === count($types) && array_diff_key($row, $types) === [];
    }
}
