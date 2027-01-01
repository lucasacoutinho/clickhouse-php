<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Support;

/** @internal */
final class ClickHouseTypeParser
{
    public static function parse(string $nativeType): ParsedClickHouseType
    {
        $rawType = trim($nativeType);
        $current = $rawType;
        $nullable = false;
        $lowCardinality = false;

        while (true) {
            $unwrapped = self::unwrap($current, 'LowCardinality');
            if ($unwrapped !== null) {
                $lowCardinality = true;
                $current = $unwrapped;

                continue;
            }

            $unwrapped = self::unwrap($current, 'Nullable');
            if ($unwrapped !== null) {
                $nullable = true;
                $current = $unwrapped;

                continue;
            }

            break;
        }

        [$typeName, $argsString] = self::splitHead($current);
        $baseType = strtolower($typeName);
        $args = $argsString !== null ? self::splitTopLevelArgs($argsString) : [];

        $unsigned = in_array($baseType, ['uint8', 'uint16', 'uint32', 'uint64', 'uint128', 'uint256'], true);
        $fixed = $baseType === 'fixedstring';
        $length = null;
        $precision = null;
        $scale = null;
        $timezone = null;
        $enumValues = [];
        $elementType = null;
        $keyType = null;
        $valueType = null;
        $tupleElements = [];

        switch ($baseType) {
            case 'fixedstring':
                if (isset($args[0]) && self::isDigits($args[0])) {
                    $length = (int) $args[0];
                }
                break;

            case 'decimal':
                if (isset($args[0]) && self::isDigits($args[0])) {
                    $precision = (int) $args[0];
                }
                if (isset($args[1]) && self::isDigits($args[1])) {
                    $scale = (int) $args[1];
                }
                break;

            case 'decimal32':
                $precision = 9;
                if (isset($args[0]) && self::isDigits($args[0])) {
                    $scale = (int) $args[0];
                }
                break;

            case 'decimal64':
                $precision = 18;
                if (isset($args[0]) && self::isDigits($args[0])) {
                    $scale = (int) $args[0];
                }
                break;

            case 'decimal128':
                $precision = 38;
                if (isset($args[0]) && self::isDigits($args[0])) {
                    $scale = (int) $args[0];
                }
                break;

            case 'decimal256':
                $precision = 76;
                if (isset($args[0]) && self::isDigits($args[0])) {
                    $scale = (int) $args[0];
                }
                break;

            case 'datetime':
                if (isset($args[0])) {
                    $timezone = self::unquoteString($args[0]);
                }
                break;

            case 'datetime64':
                if (isset($args[0]) && self::isDigits($args[0])) {
                    $precision = (int) $args[0];
                }
                if (isset($args[1])) {
                    $timezone = self::unquoteString($args[1]);
                }
                break;

            case 'time64':
                if (isset($args[0]) && self::isDigits($args[0])) {
                    $precision = (int) $args[0];
                }
                break;

            case 'enum8':
            case 'enum16':
                foreach ($args as $entry) {
                    $label = self::parseEnumLabel($entry);
                    if ($label !== null) {
                        $enumValues[] = $label;
                    }
                }
                break;

            case 'array':
                $elementType = $args[0] ?? null;
                break;

            case 'map':
                $keyType = $args[0] ?? null;
                $valueType = $args[1] ?? null;
                break;

            case 'tuple':
                $tupleElements = $args;
                break;
        }

        return new ParsedClickHouseType(
            rawType: $rawType,
            baseType: $baseType,
            innerType: $current,
            nullable: $nullable,
            lowCardinality: $lowCardinality,
            unsigned: $unsigned,
            fixed: $fixed,
            length: $length,
            precision: $precision,
            scale: $scale,
            timezone: $timezone,
            enumValues: $enumValues,
            elementType: $elementType,
            keyType: $keyType,
            valueType: $valueType,
            tupleElements: $tupleElements,
        );
    }

    /**
     * Split top-level comma-separated arguments respecting nested parentheses and quoted strings.
     *
     * @return list<string>
     */
    public static function splitTopLevelArgs(string $input): array
    {
        $result = [];
        $current = '';
        $depth = 0;
        $inQuote = false;
        $length = strlen($input);

        for ($i = 0; $i < $length; $i++) {
            $ch = $input[$i];

            if ($inQuote) {
                $current .= $ch;
                if ($ch === '\\' && $i + 1 < $length) {
                    $current .= $input[++$i];

                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $length && $input[$i + 1] === "'") {
                        $current .= $input[++$i];
                    } else {
                        $inQuote = false;
                    }
                }

                continue;
            }

            if ($ch === "'") {
                $inQuote = true;
                $current .= $ch;
            } elseif ($ch === '(') {
                $depth++;
                $current .= $ch;
            } elseif ($ch === ')') {
                $depth = max(0, $depth - 1);
                $current .= $ch;
            } elseif ($ch === ',' && $depth === 0) {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $result[] = $trimmed;
                }
                $current = '';
            } else {
                $current .= $ch;
            }
        }

        $trimmed = trim($current);
        if ($trimmed !== '') {
            $result[] = $trimmed;
        }

        return $result;
    }

    public static function isCompositeType(string $typeDeclaration): bool
    {
        $parsed = self::parse($typeDeclaration);

        return in_array(
            $parsed->baseType,
            ['array', 'map', 'tuple', 'nested', 'json', 'dynamic', 'variant', 'point', 'ring', 'polygon', 'multipolygon'],
            true,
        );
    }

    private static function unwrap(string $type, string $wrapper): ?string
    {
        $prefix = $wrapper.'(';
        if (strncasecmp($type, $prefix, strlen($prefix)) !== 0 || ! str_ends_with($type, ')')) {
            return null;
        }

        $inner = substr($type, strlen($prefix), -1);

        // Verify the opening paren matches the final closing paren.
        $depth = 0;
        $inQuote = false;
        $length = strlen($inner);
        for ($i = 0; $i < $length; $i++) {
            $ch = $inner[$i];
            if ($inQuote) {
                if ($ch === '\\' && $i + 1 < $length) {
                    $i++;
                } elseif ($ch === "'") {
                    $inQuote = false;
                }

                continue;
            }
            if ($ch === "'") {
                $inQuote = true;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                if ($depth === 0) {
                    return null;
                }
                $depth--;
            }
        }

        return $depth === 0 ? trim($inner) : null;
    }

    /** @return array{0: string, 1: ?string} */
    private static function splitHead(string $type): array
    {
        $open = strpos($type, '(');
        if ($open === false || ! str_ends_with($type, ')')) {
            return [trim($type), null];
        }

        return [
            trim(substr($type, 0, $open)),
            substr($type, $open + 1, -1),
        ];
    }

    private static function unquoteString(string $value): string
    {
        $value = trim($value);
        if (strlen($value) >= 2 && str_starts_with($value, "'") && str_ends_with($value, "'")) {
            $inner = substr($value, 1, -1);

            return str_replace(["\\'", "''", '\\\\'], ["'", "'", '\\'], $inner);
        }

        return $value;
    }

    private static function isDigits(string $value): bool
    {
        return preg_match('/\A\d+\z/', $value) === 1;
    }

    private static function parseEnumLabel(string $entry): ?string
    {
        if (preg_match("/\A'((?:\\\\.|''|[^'\\\\])*)'\s*=/", trim($entry), $matches) === 1) {
            return str_replace(["\\'", "''", '\\\\'], ["'", "'", '\\'], $matches[1]);
        }

        return null;
    }
}
