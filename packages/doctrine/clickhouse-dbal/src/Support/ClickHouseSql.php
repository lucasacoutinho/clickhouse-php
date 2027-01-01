<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Support;

use InvalidArgumentException;

final class ClickHouseSql
{
    private const ESCAPE_CHARS = "'\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    public static function token(string $value, string $label): string
    {
        if (! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $value)) {
            throw new InvalidArgumentException("Invalid ClickHouse {$label}: {$value}");
        }

        return $value;
    }

    public static function settingName(string $value): string
    {
        return self::token($value, 'setting name');
    }

    /** @return non-empty-string */
    public static function quoteIdentifier(string $value, string $label = 'identifier'): string
    {
        self::nonEmpty($value, $label);

        if (preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException(
                "Invalid ClickHouse {$label}: control characters are not allowed."
            );
        }

        return '`'.str_replace('`', '``', $value).'`';
    }

    /**
     * Escape a ClickHouse SQL string literal.
     *
     * ClickHouse treats backslash as an escape character inside single-quoted
     * strings, so backslashes, single quotes, and control characters must all
     * be escaped.
     */
    public static function quoteString(string $value): string
    {
        if (strcspn($value, self::ESCAPE_CHARS) === strlen($value)) {
            return "'".$value."'";
        }

        $escaped = str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
        $escaped = preg_replace_callback(
            '/[\x00-\x1F\x7F]/',
            static fn (array $match): string => '\\x'.strtoupper(bin2hex($match[0])),
            $escaped,
        );

        if ($escaped === null) {
            throw new InvalidArgumentException('Could not escape a ClickHouse string.');
        }

        return "'".$escaped."'";
    }

    public static function literal(mixed $value, string $label = 'value'): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            is_float($value) && is_finite($value) => self::float($value),
            is_float($value) => throw new InvalidArgumentException(
                "Invalid ClickHouse {$label}: non-finite numbers are not supported."
            ),
            is_string($value) => self::quoteString($value),
            default => throw new InvalidArgumentException(
                "Invalid ClickHouse {$label}: expected null, bool, int, float, or string."
            ),
        };
    }

    public static function safeExpression(string $value, string $label): string
    {
        self::nonEmpty($value, $label);

        if (
            preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
            || str_contains($value, ';')
            || str_contains($value, '--')
            || str_contains($value, '#')
            || str_contains($value, '/*')
            || str_contains($value, '*/')
        ) {
            throw new InvalidArgumentException(
                "Invalid ClickHouse {$label}: multiple statements and SQL comments are not allowed."
            );
        }

        return $value;
    }

    public static function nonEmpty(string $value, string $label): string
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException("ClickHouse {$label} cannot be empty.");
        }

        return $value;
    }

    private static function float(float $value): string
    {
        return var_export($value, true);
    }
}
