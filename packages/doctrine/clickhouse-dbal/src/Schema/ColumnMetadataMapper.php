<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Schema;

use ClickHouse\DBAL\Platforms\ClickHousePlatform;
use ClickHouse\DBAL\Support\ClickHouseTypeParser;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentDate;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\TypeProvider;

/** @internal */
final class ColumnMetadataMapper
{
    /**
     * Convert a ClickHouse `system.columns` row into a DBAL Column instance.
     *
     * @param  array{
     *     name: non-empty-string,
     *     type: string,
     *     default_kind: string,
     *     default_expression: string,
     *     comment: string,
     * }  $row
     */
    public static function mapColumn(
        array $row,
        ClickHousePlatform $platform,
        ?TypeProvider $typeProvider = null,
        bool $quotedName = false,
    ): Column {
        $parsed = ClickHouseTypeParser::parse($row['type']);
        $doctrineType = $platform->hasDoctrineTypeMappingFor($parsed->baseType)
            ? $platform->getDoctrineTypeMapping($parsed->baseType)
            : $platform->getDoctrineTypeMapping('string');

        $editor = Column::editor();
        if ($quotedName || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $row['name']) !== 1) {
            $editor->setQuotedName($row['name']);
        } else {
            $editor->setUnquotedName($row['name']);
        }

        $editor
            ->setTypeName($doctrineType)
            ->setNotNull(! $parsed->nullable)
            ->setUnsigned($parsed->unsigned)
            ->setFixed($parsed->fixed)
            ->setComment($row['comment']);

        if ($parsed->length !== null && $parsed->length > 0) {
            $editor->setLength($parsed->length);
        }

        if ($parsed->precision !== null) {
            $editor->setPrecision($parsed->precision);
        }

        if ($parsed->scale !== null) {
            $editor->setScale($parsed->scale);
        }

        if ($parsed->enumValues !== []) {
            $editor->setValues($parsed->enumValues);
        }

        if ($row['default_kind'] === 'DEFAULT' && $row['default_expression'] !== '') {
            $editor->setDefaultValue(self::parseDefaultValue($row['default_expression'], $parsed->baseType));
        }

        $column = $editor->create();

        if ($typeProvider !== null) {
            /** @psalm-suppress InternalMethod Matches DBAL's own schema managers for Column::getType() compatibility. */
            $column->setTypeProvider($typeProvider);
        }

        return $column;
    }

    /**
     * Extract ordered plain column names from a ClickHouse `primary_key` expression string.
     *
     * @param  array<string, true>  $validColumns
     * @return list<non-empty-string>
     */
    public static function parseKeyColumnNames(string $keyExpression, array $validColumns): array
    {
        $keyExpression = trim($keyExpression);
        if ($keyExpression === '' || strcasecmp($keyExpression, 'tuple()') === 0) {
            return [];
        }

        $columns = [];
        foreach (ClickHouseTypeParser::splitTopLevelArgs($keyExpression) as $part) {
            $candidate = trim($part);
            if (str_starts_with($candidate, '`') && str_ends_with($candidate, '`') && strlen($candidate) >= 2) {
                $candidate = str_replace('``', '`', substr($candidate, 1, -1));
            } elseif (str_starts_with($candidate, '"') && str_ends_with($candidate, '"') && strlen($candidate) >= 2) {
                $candidate = str_replace('""', '"', substr($candidate, 1, -1));
            }

            if ($candidate !== '' && isset($validColumns[$candidate])) {
                $columns[] = $candidate;
            }
        }

        return $columns;
    }

    private static function parseDefaultValue(string $expression, string $baseType): mixed
    {
        $trimmed = trim($expression);

        if (strcasecmp($trimmed, 'NULL') === 0) {
            return null;
        }

        if (
            in_array($baseType, ['datetime', 'datetime64'], true)
            && in_array(strtolower($trimmed), ['now()', 'current_timestamp', 'current_timestamp()'], true)
        ) {
            return new CurrentTimestamp;
        }

        if (
            in_array($baseType, ['date', 'date32'], true)
            && in_array(strtolower($trimmed), ['today()', 'current_date', 'current_date()'], true)
        ) {
            return new CurrentDate;
        }

        if (strlen($trimmed) >= 2 && str_starts_with($trimmed, "'") && str_ends_with($trimmed, "'")) {
            return str_replace(["\\'", "''", '\\\\'], ["'", "'", '\\'], substr($trimmed, 1, -1));
        }

        if ($baseType === 'bool') {
            if (strcasecmp($trimmed, 'true') === 0 || $trimmed === '1') {
                return true;
            }
            if (strcasecmp($trimmed, 'false') === 0 || $trimmed === '0') {
                return false;
            }
        }

        if (preg_match('/\A[+-]?\d+\z/', $trimmed) === 1) {
            return (int) $trimmed;
        }

        if (preg_match('/\A[+-]?\d+\.\d+\z/', $trimmed) === 1) {
            return (float) $trimmed;
        }

        return $trimmed;
    }
}
