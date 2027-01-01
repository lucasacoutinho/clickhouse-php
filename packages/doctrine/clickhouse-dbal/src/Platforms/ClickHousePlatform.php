<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Platforms;

use ClickHouse\DBAL\Platforms\Keywords\ClickHouseKeywords;
use ClickHouse\DBAL\Schema\ClickHouseMetadataProvider;
use ClickHouse\DBAL\Schema\ClickHouseSchemaManager;
use ClickHouse\DBAL\Support\ClickHouseSql;
use ClickHouse\DBAL\Support\ClickHouseTypeParser;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\InvalidArgumentException;
use Doctrine\DBAL\Exception\InvalidColumnDeclaration;
use Doctrine\DBAL\Exception\InvalidColumnType\ColumnLengthRequired;
use Doctrine\DBAL\Exception\InvalidColumnType\ColumnPrecisionRequired;
use Doctrine\DBAL\Exception\InvalidColumnType\ColumnScaleRequired;
use Doctrine\DBAL\Exception\InvalidColumnType\ColumnValuesRequired;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\DateIntervalUnit;
use Doctrine\DBAL\Platforms\Exception\NotSupported;
use Doctrine\DBAL\Platforms\Keywords\KeywordList;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\DefaultExpression;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Metadata\MetadataProvider;
use Doctrine\DBAL\Schema\Name\UnquotedIdentifierFolding;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Schema\UniqueConstraint;
use Doctrine\DBAL\SQL\Builder\DefaultSelectSQLBuilder;
use Doctrine\DBAL\SQL\Builder\SelectSQLBuilder;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException as PhpInvalidArgumentException;

/**
 * Doctrine DBAL 4 platform for ClickHouse.
 *
 * @api
 *
 * @phpstan-import-type ColumnProperties from Column
 * @phpstan-import-type CreateTableParameters from AbstractPlatform
 */
class ClickHousePlatform extends AbstractPlatform
{
    public function __construct()
    {
        parent::__construct(UnquotedIdentifierFolding::NONE);
    }

    /** @return non-empty-string */
    public function quoteSingleIdentifier(string $str): string
    {
        return '`'.str_replace('`', '``', $str).'`';
    }

    public function quoteStringLiteral(string $str): string
    {
        return ClickHouseSql::quoteString($str);
    }

    /** @param array<string, mixed> $column */
    public function getBooleanTypeDeclarationSQL(array $column): string
    {
        return 'Bool';
    }

    /** @param array<string, mixed> $column */
    public function getIntegerTypeDeclarationSQL(array $column): string
    {
        $this->rejectAutoIncrement($column);

        return ! empty($column['unsigned']) ? 'UInt32' : 'Int32';
    }

    /** @param array<string, mixed> $column */
    public function getBigIntTypeDeclarationSQL(array $column): string
    {
        $this->rejectAutoIncrement($column);

        return ! empty($column['unsigned']) ? 'UInt64' : 'Int64';
    }

    /** @param array<string, mixed> $column */
    public function getSmallIntTypeDeclarationSQL(array $column): string
    {
        $this->rejectAutoIncrement($column);

        return ! empty($column['unsigned']) ? 'UInt16' : 'Int16';
    }

    /** @param array<string, mixed> $column */
    protected function _getCommonIntegerTypeDeclarationSQL(array $column): string
    {
        $this->rejectAutoIncrement($column);

        return '';
    }

    /** @param array<string, mixed> $column */
    private function rejectAutoIncrement(array $column): void
    {
        if (! empty($column['autoincrement'])) {
            throw NotSupported::new('ClickHouse does not support auto-increment columns.');
        }
    }

    /** @param array<string, mixed> $column */
    public function getFloatDeclarationSQL(array $column): string
    {
        return 'Float64';
    }

    /** @param array<string, mixed> $column */
    public function getSmallFloatDeclarationSQL(array $column): string
    {
        return 'Float32';
    }

    /** @param array<string, mixed> $column */
    public function getDecimalTypeDeclarationSQL(array $column): string
    {
        if (! isset($column['precision'])) {
            $name = isset($column['name']) && is_string($column['name']) ? $column['name'] : '';

            /** @psalm-suppress InternalClass, InternalMethod Mirror AbstractPlatform::getDecimalTypeDeclarationSQL(). */
            throw InvalidColumnDeclaration::fromInvalidColumnType($name, ColumnPrecisionRequired::new());
        }

        if (! isset($column['scale'])) {
            $name = isset($column['name']) && is_string($column['name']) ? $column['name'] : '';

            /** @psalm-suppress InternalClass, InternalMethod Mirror AbstractPlatform::getDecimalTypeDeclarationSQL(). */
            throw InvalidColumnDeclaration::fromInvalidColumnType($name, ColumnScaleRequired::new());
        }

        $precision = is_int($column['precision']) ? $column['precision'] : (int) (is_numeric($column['precision']) ? $column['precision'] : 0);
        $scale = is_int($column['scale']) ? $column['scale'] : (int) (is_numeric($column['scale']) ? $column['scale'] : -1);

        if ($precision < 1 || $precision > 38 || $scale < 0 || $scale > $precision) {
            throw new InvalidArgumentException(
                'ClickHouse Decimal requires precision between 1 and 38 and scale between 0 and precision.'
            );
        }

        return sprintf('Decimal(%d, %d)', $precision, $scale);
    }

    /** @param array<string, mixed> $column */
    public function getStringTypeDeclarationSQL(array $column): string
    {
        if (! empty($column['fixed'])) {
            $length = $column['length'] ?? null;
            if (! is_int($length) || $length < 1) {
                $name = isset($column['name']) && is_string($column['name']) ? $column['name'] : '';

                /** @psalm-suppress InternalClass, InternalMethod Mirror AbstractPlatform::getStringTypeDeclarationSQL(). */
                throw InvalidColumnDeclaration::fromInvalidColumnType(
                    $name,
                    ColumnLengthRequired::new($this, 'FixedString'),
                );
            }

            return sprintf('FixedString(%d)', $length);
        }

        return 'String';
    }

    /** @param array<string, mixed> $column */
    public function getBinaryTypeDeclarationSQL(array $column): string
    {
        return $this->getStringTypeDeclarationSQL($column);
    }

    /** @param array<string, mixed> $column */
    public function getClobTypeDeclarationSQL(array $column): string
    {
        return 'String';
    }

    /** @param array<string, mixed> $column */
    public function getBlobTypeDeclarationSQL(array $column): string
    {
        return 'String';
    }

    /** @param array<string, mixed> $column */
    public function getGuidTypeDeclarationSQL(array $column): string
    {
        return 'UUID';
    }

    /** @param array<string, mixed> $column */
    public function getJsonTypeDeclarationSQL(array $column): string
    {
        return 'String';
    }

    /** @param array<string, mixed> $column */
    public function getEnumDeclarationSQL(array $column): string
    {
        if (! isset($column['values']) || ! is_array($column['values']) || $column['values'] === []) {
            throw ColumnValuesRequired::new($this, 'Enum8');
        }

        /** @var list<string> $values */
        $values = [];
        /** @psalm-suppress MixedAssignment Enum values are validated below. */
        foreach ($column['values'] as $value) {
            if (! is_string($value) && ! is_int($value)) {
                throw new InvalidArgumentException('ClickHouse Enum values must be strings or integers.');
            }

            $values[] = (string) $value;
        }

        if (count(array_unique($values)) !== count($values)) {
            throw new InvalidArgumentException('ClickHouse Enum values must be unique.');
        }

        $count = count($values);
        if ($count > 32767) {
            throw new InvalidArgumentException('ClickHouse Enum16 supports at most 32767 positive values.');
        }

        $enumType = $count <= 127 ? 'Enum8' : 'Enum16';
        $entries = [];
        foreach ($values as $index => $label) {
            $entries[] = sprintf('%s = %d', $this->quoteStringLiteral($label), $index + 1);
        }

        return sprintf('%s(%s)', $enumType, implode(', ', $entries));
    }

    /** @param array<string, mixed> $column */
    public function getDateTypeDeclarationSQL(array $column): string
    {
        return ! empty($column['date32']) ? 'Date32' : 'Date';
    }

    /** @param array<string, mixed> $column */
    public function getDateTimeTypeDeclarationSQL(array $column): string
    {
        $precision = isset($column['precision']) && is_int($column['precision']) ? $column['precision'] : null;
        $timezone = isset($column['timezone']) && is_string($column['timezone']) && $column['timezone'] !== ''
            ? $column['timezone']
            : null;

        if ($precision !== null) {
            if ($precision < 0 || $precision > 9) {
                throw new InvalidArgumentException(
                    'ClickHouse DateTime64 precision must be between 0 and 9.'
                );
            }

            return $timezone !== null
                ? sprintf('DateTime64(%d, %s)', $precision, $this->quoteStringLiteral($timezone))
                : sprintf('DateTime64(%d)', $precision);
        }

        return $timezone !== null
            ? sprintf('DateTime(%s)', $this->quoteStringLiteral($timezone))
            : 'DateTime';
    }

    /** @param array<string, mixed> $column */
    public function getDateTimeTzTypeDeclarationSQL(array $column): string
    {
        if (! isset($column['timezone']) || ! is_string($column['timezone']) || $column['timezone'] === '') {
            $column['timezone'] = 'UTC';
        }

        return $this->getDateTimeTypeDeclarationSQL($column);
    }

    /** @param array<string, mixed> $column */
    public function getTimeTypeDeclarationSQL(array $column): string
    {
        $precision = isset($column['precision']) && is_int($column['precision']) ? $column['precision'] : null;

        if ($precision !== null && $precision > 0) {
            if ($precision > 9) {
                throw new InvalidArgumentException(
                    'ClickHouse Time64 precision must be between 0 and 9.'
                );
            }

            return sprintf('Time64(%d)', $precision);
        }

        return 'Time';
    }

    /**
     * Build a ClickHouse column declaration, wrapping nullable types in
     * Nullable(...) / LowCardinality(Nullable(...)) instead of ANSI NULL/NOT NULL.
     *
     * @param  array<string, mixed>  $column
     */
    public function getColumnDeclarationSQL(string $name, array $column): string
    {
        if (isset($column['columnDefinition']) && is_string($column['columnDefinition'])) {
            return trim($name.' '.$column['columnDefinition']);
        }

        $typeDecl = $this->getColumnType($column)->getSQLDeclaration($column, $this);
        $nullable = array_key_exists('notnull', $column) ? empty($column['notnull']) : false;
        $lowCardinality = ! empty($column['low_cardinality']);

        $typeDecl = $this->applyClickHouseTypeWrappers($typeDecl, $nullable, $lowCardinality);

        $clauses = [];
        $expressionClauses = [];

        /** @psalm-suppress MixedAssignment Column expressions are validated below. */
        foreach (['materialized' => 'MATERIALIZED', 'alias' => 'ALIAS', 'ephemeral' => 'EPHEMERAL'] as $key => $keyword) {
            if (array_key_exists($key, $column) && $column[$key] !== null) {
                $expressionClauses[$keyword] = $column[$key];
            }
        }

        $hasDefault = array_key_exists('default', $column) && $column['default'] !== null;
        if ($hasDefault && $expressionClauses !== []) {
            throw new InvalidArgumentException(
                'A ClickHouse column may define only one of DEFAULT, MATERIALIZED, ALIAS, or EPHEMERAL.'
            );
        }

        if (count($expressionClauses) > 1) {
            throw new InvalidArgumentException(
                'A ClickHouse column may define only one of DEFAULT, MATERIALIZED, ALIAS, or EPHEMERAL.'
            );
        }

        if ($hasDefault) {
            $defaultSql = trim($this->getDefaultValueDeclarationSQL($column));
            if ($defaultSql !== '') {
                $clauses[] = $defaultSql;
            }
        } elseif ($expressionClauses !== []) {
            foreach ($expressionClauses as $keyword => $expr) {
                if ($keyword === 'EPHEMERAL' && $expr === true) {
                    $clauses[] = 'EPHEMERAL';

                    continue;
                }

                if ($expr instanceof DefaultExpression) {
                    $clauses[] = $keyword.' '.$expr->toSQL($this);

                    continue;
                }

                if (! is_string($expr)) {
                    throw new InvalidArgumentException(
                        sprintf('ClickHouse column %s must be a SQL expression string.', $keyword)
                    );
                }

                $clauses[] = $keyword.' '.$this->safeExpression($expr, 'column '.$keyword);
            }
        }

        if (isset($column['codec']) && is_string($column['codec']) && $column['codec'] !== '') {
            $clauses[] = 'CODEC('.$this->safeExpression($column['codec'], 'column codec').')';
        }

        if (isset($column['ttl']) && is_string($column['ttl']) && $column['ttl'] !== '') {
            $clauses[] = 'TTL '.$this->safeExpression($column['ttl'], 'column TTL');
        }

        if (isset($column['comment']) && is_string($column['comment']) && $column['comment'] !== '') {
            /** @psalm-suppress InternalMethod Inherited AbstractPlatform helper for platform subclasses. */
            $clauses[] = $this->getInlineColumnCommentSQL($column['comment']);
        }

        $declaration = trim($typeDecl.($clauses !== [] ? ' '.implode(' ', $clauses) : ''));

        return $name !== '' ? $name.' '.$declaration : $declaration;
    }

    /** @param array<string, mixed> $column */
    public function getDefaultValueDeclarationSQL(array $column): string
    {
        if (! array_key_exists('default', $column) || $column['default'] === null) {
            return '';
        }

        /** @psalm-suppress InternalMethod Inherited AbstractPlatform helper for platform subclasses. */
        return parent::getDefaultValueDeclarationSQL($column);
    }

    /**
     * @param  list<ColumnProperties>  $columns
     * @param  CreateTableParameters  $options
     * @return list<string>
     */
    protected function _getCreateTableSQL(string $name, array $columns, array $options = []): array
    {
        /** @psalm-suppress InternalMethod Inherited AbstractPlatform helper for platform subclasses. */
        $this->validateCreateTableOptions($options, __METHOD__);

        if (($options['uniqueConstraints'] ?? []) !== []) {
            throw NotSupported::new('Unique constraints are not supported by ClickHouse.');
        }

        if (($options['foreignKeys'] ?? []) !== []) {
            throw NotSupported::new('Foreign key constraints are not supported by ClickHouse.');
        }

        $columnParts = [$this->getColumnDeclarationListSQL($columns)];

        foreach ($options['indexes'] ?? [] as $index) {
            /** @psalm-suppress DeprecatedMethod Skip primary indexes when assembling ClickHouse column/index definitions. */
            if (! $index->isPrimary()) {
                $columnParts[] = $this->getSkippingIndexDeclarationSQL($index);
            }
        }

        /** @var array<string, mixed> $tableOptions */
        $tableOptions = $options;

        if (isset($tableOptions['projections']) && is_array($tableOptions['projections'])) {
            /** @psalm-suppress MixedAssignment Projection names and expressions are validated below. */
            foreach ($tableOptions['projections'] as $projectionName => $projectionQuery) {
                if (! is_string($projectionName) || trim($projectionName) === '') {
                    throw new InvalidArgumentException('ClickHouse projection names must be non-empty strings.');
                }

                if (! is_string($projectionQuery) || trim($projectionQuery) === '') {
                    throw new InvalidArgumentException('ClickHouse projection definitions must be non-empty SQL strings.');
                }

                $columnParts[] = sprintf(
                    'PROJECTION %s (%s)',
                    $this->quoteSingleIdentifier($projectionName),
                    $this->safeExpression(trim($projectionQuery), "projection {$projectionName}"),
                );
            }
        }

        $onCluster = '';
        if (isset($tableOptions['on_cluster']) && is_string($tableOptions['on_cluster']) && $tableOptions['on_cluster'] !== '') {
            $onCluster = ' ON CLUSTER '.$this->quoteSingleIdentifier($tableOptions['on_cluster']);
        }

        $sql = sprintf('CREATE TABLE %s%s (%s)', $name, $onCluster, implode(', ', $columnParts));

        $engine = isset($tableOptions['engine']) && is_string($tableOptions['engine']) && trim($tableOptions['engine']) !== ''
            ? $this->safeExpression(trim($tableOptions['engine']), 'table engine')
            : 'MergeTree()';
        $sql .= ' ENGINE = '.$engine;

        if (isset($tableOptions['partition_by']) && is_string($tableOptions['partition_by']) && trim($tableOptions['partition_by']) !== '') {
            $sql .= ' PARTITION BY '.$this->safeExpression(trim($tableOptions['partition_by']), 'PARTITION BY expression');
        }

        $explicitPrimaryKey = $this->resolveKeyClause($tableOptions['primary_key'] ?? null, []);
        $fallbackPrimaryKey = $this->resolveKeyClause(null, $tableOptions['primary'] ?? []);
        $explicitOrderBy = $this->resolveKeyClause($tableOptions['order_by'] ?? null, []);

        $primaryKeyClause = $explicitPrimaryKey;
        if (
            $primaryKeyClause === null
            && $fallbackPrimaryKey !== null
            && ($explicitOrderBy === null || $this->isKeyPrefix($fallbackPrimaryKey, $explicitOrderBy))
        ) {
            $primaryKeyClause = $fallbackPrimaryKey;
        }

        if ($primaryKeyClause !== null) {
            $sql .= ' PRIMARY KEY '.$primaryKeyClause;
        }

        if ($explicitOrderBy !== null) {
            $sql .= ' ORDER BY '.$explicitOrderBy;
        } elseif ($primaryKeyClause !== null) {
            $sql .= ' ORDER BY '.$primaryKeyClause;
        } elseif (stripos($engine, 'MergeTree') !== false) {
            $sql .= ' ORDER BY tuple()';
        }

        if (isset($tableOptions['sample_by']) && is_string($tableOptions['sample_by']) && trim($tableOptions['sample_by']) !== '') {
            $sql .= ' SAMPLE BY '.$this->safeExpression(trim($tableOptions['sample_by']), 'SAMPLE BY expression');
        }

        if (isset($tableOptions['ttl']) && is_string($tableOptions['ttl']) && trim($tableOptions['ttl']) !== '') {
            $sql .= ' TTL '.$this->safeExpression(trim($tableOptions['ttl']), 'table TTL expression');
        }

        if (isset($tableOptions['settings']) && is_array($tableOptions['settings']) && $tableOptions['settings'] !== []) {
            $settings = [];
            /** @psalm-suppress MixedAssignment Table settings are validated below. */
            foreach ($tableOptions['settings'] as $settingKey => $settingValue) {
                if (! is_string($settingKey)) {
                    throw new InvalidArgumentException('ClickHouse table setting names must be strings.');
                }

                try {
                    $validKey = ClickHouseSql::settingName($settingKey);
                    $literal = ClickHouseSql::literal($settingValue, "table setting {$validKey}");
                } catch (PhpInvalidArgumentException $exception) {
                    throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
                }

                $settings[] = sprintf('%s = %s', $validKey, $literal);
            }

            $sql .= ' SETTINGS '.implode(', ', $settings);
        }

        if (isset($tableOptions['comment']) && is_string($tableOptions['comment']) && $tableOptions['comment'] !== '') {
            $sql .= ' COMMENT '.$this->quoteStringLiteral($tableOptions['comment']);
        }

        return [$sql];
    }

    /** @return list<string> */
    public function getAlterTableSQL(TableDiff $diff): array
    {
        if (
            $diff->getAddedForeignKeys() !== []
            || $diff->getDroppedForeignKeyConstraintNames() !== []
        ) {
            throw NotSupported::new('Foreign key constraints are not supported by ClickHouse.');
        }

        $tableName = $diff->getOldTable()->getObjectName()->toSQL($this);
        $statements = [];

        foreach ($diff->getDroppedIndexes() as $index) {
            /** @psalm-suppress DeprecatedMethod Reject primary key drop via ALTER TABLE. */
            if ($index->isPrimary()) {
                throw NotSupported::new('Dropping a primary key is not supported by ClickHouse.');
            }

            $statements[] = $this->getDropIndexSQL($index->getObjectName()->toSQL($this), $tableName);
        }

        foreach ($diff->getAddedColumns() as $column) {
            $statements[] = sprintf(
                'ALTER TABLE %s ADD COLUMN %s',
                $tableName,
                $this->getColumnDeclarationSQL($column->getObjectName()->toSQL($this), $this->columnProperties($column)),
            );
        }

        foreach ($diff->getChangedColumns() as $columnDiff) {
            $oldColumn = $columnDiff->getOldColumn();
            $newColumn = $columnDiff->getNewColumn();

            if ($columnDiff->hasNameChanged()) {
                $statements[] = sprintf(
                    'ALTER TABLE %s RENAME COLUMN %s TO %s',
                    $tableName,
                    $oldColumn->getObjectName()->toSQL($this),
                    $newColumn->getObjectName()->toSQL($this),
                );
            }

            $otherChanges = $columnDiff->countChangedProperties() - ($columnDiff->hasNameChanged() ? 1 : 0);
            if ($otherChanges > 0) {
                $statements[] = sprintf(
                    'ALTER TABLE %s MODIFY COLUMN %s',
                    $tableName,
                    $this->getColumnDeclarationSQL($newColumn->getObjectName()->toSQL($this), $this->columnProperties($newColumn)),
                );
            }
        }

        foreach ($diff->getDroppedColumns() as $column) {
            $statements[] = sprintf(
                'ALTER TABLE %s DROP COLUMN %s',
                $tableName,
                $column->getObjectName()->toSQL($this),
            );
        }

        foreach ($diff->getAddedIndexes() as $index) {
            /** @psalm-suppress DeprecatedMethod Reject primary key addition via ALTER TABLE. */
            if ($index->isPrimary()) {
                throw NotSupported::new('Adding a primary key via ALTER TABLE is not supported by ClickHouse.');
            }

            $statements[] = $this->getCreateIndexSQL($index, $tableName);
        }

        return $statements;
    }

    public function getRenameTableSQL(string $oldName, string $newName): string
    {
        return sprintf('RENAME TABLE %s TO %s', $oldName, $newName);
    }

    public function getTruncateTableSQL(string $tableName, bool $cascade = false): string
    {
        $trimmed = trim($tableName);
        if (str_contains($trimmed, '`')) {
            return 'TRUNCATE TABLE '.$trimmed;
        }

        $parts = array_map(
            fn (string $part): string => $this->quoteSingleIdentifier($part),
            explode('.', $trimmed),
        );

        return 'TRUNCATE TABLE '.implode('.', $parts);
    }

    public function getCreateIndexSQL(Index $index, string $table): string
    {
        /** @psalm-suppress DeprecatedMethod Reject primary key addition via ALTER TABLE. */
        if ($index->isPrimary()) {
            throw NotSupported::new('Adding a primary key via ALTER TABLE is not supported by ClickHouse.');
        }

        if ($index->getType() === IndexType::UNIQUE) {
            throw NotSupported::new('Unique indexes are not supported by ClickHouse.');
        }

        return sprintf('ALTER TABLE %s ADD %s', $table, $this->getSkippingIndexDeclarationSQL($index));
    }

    public function getDropIndexSQL(string $name, string $table): string
    {
        return sprintf('ALTER TABLE %s DROP INDEX %s', $table, $name);
    }

    public function getCreateForeignKeySQL(ForeignKeyConstraint $foreignKey, string $table): string
    {
        throw NotSupported::new(__METHOD__);
    }

    public function getDropForeignKeySQL(string $foreignKey, string $table): string
    {
        throw NotSupported::new(__METHOD__);
    }

    public function getCreateUniqueConstraintSQL(UniqueConstraint $constraint, string $tableName): string
    {
        throw NotSupported::new(__METHOD__);
    }

    public function getDropUniqueConstraintSQL(string $name, string $tableName): string
    {
        throw NotSupported::new(__METHOD__);
    }

    public function getSetTransactionIsolationSQL(TransactionIsolationLevel $level): string
    {
        throw NotSupported::new(__METHOD__);
    }

    public function appendLockHint(string $fromClause, LockMode $lockMode): string
    {
        if ($lockMode === LockMode::PESSIMISTIC_READ || $lockMode === LockMode::PESSIMISTIC_WRITE) {
            throw NotSupported::new('Pessimistic row locking is not supported by ClickHouse.');
        }

        return $fromClause;
    }

    public function createSelectSQLBuilder(): SelectSQLBuilder
    {
        /** @psalm-suppress InternalMethod Platform subclasses construct DefaultSelectSQLBuilder directly. */
        return new DefaultSelectSQLBuilder($this, null, null);
    }

    public function getCurrentDatabaseExpression(): string
    {
        return 'currentDatabase()';
    }

    public function getCurrentDateSQL(): string
    {
        return 'today()';
    }

    public function getCurrentTimestampSQL(): string
    {
        return 'now()';
    }

    public function getRegexpExpression(): string
    {
        return 'REGEXP';
    }

    public function getLengthExpression(string $string): string
    {
        return sprintf('lengthUTF8(%s)', $string);
    }

    public function getModExpression(string $dividend, string $divisor): string
    {
        return sprintf('modulo(%s, %s)', $dividend, $divisor);
    }

    public function getLocateExpression(string $string, string $substring, ?string $start = null): string
    {
        if ($start === null) {
            return sprintf('positionUTF8(%s, %s)', $string, $substring);
        }

        return sprintf(
            'if(positionUTF8(substringUTF8(%1$s, %3$s), %2$s) > 0, positionUTF8(substringUTF8(%1$s, %3$s), %2$s) + (%3$s) - 1, 0)',
            $string,
            $substring,
            $start,
        );
    }

    public function getSubstringExpression(string $string, string $start, ?string $length = null): string
    {
        if ($length === null) {
            return sprintf('substringUTF8(%s, %s)', $string, $start);
        }

        return sprintf('substringUTF8(%s, %s, %s)', $string, $start, $length);
    }

    public function getConcatExpression(string ...$string): string
    {
        $parts = array_values($string);
        if ($parts === []) {
            return "''";
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        return sprintf('concat(%s)', implode(', ', $parts));
    }

    public function getDateDiffExpression(string $date1, string $date2): string
    {
        return sprintf("dateDiff('day', %s, %s)", $date2, $date1);
    }

    protected function getDateArithmeticIntervalExpression(
        string $date,
        string $operator,
        string $interval,
        DateIntervalUnit $unit,
    ): string {
        $prefix = $operator === '-' ? 'subtract' : 'add';

        $function = match ($unit) {
            DateIntervalUnit::SECOND => $prefix.'Seconds',
            DateIntervalUnit::MINUTE => $prefix.'Minutes',
            DateIntervalUnit::HOUR => $prefix.'Hours',
            DateIntervalUnit::DAY => $prefix.'Days',
            DateIntervalUnit::WEEK => $prefix.'Weeks',
            DateIntervalUnit::MONTH => $prefix.'Months',
            DateIntervalUnit::QUARTER => $prefix.'Quarters',
            DateIntervalUnit::YEAR => $prefix.'Years',
        };

        return sprintf('%s(%s, %s)', $function, $date, $interval);
    }

    public function getBitAndComparisonExpression(string $value1, string $value2): string
    {
        return sprintf('bitAnd(%s, %s)', $value1, $value2);
    }

    public function getBitOrComparisonExpression(string $value1, string $value2): string
    {
        return sprintf('bitOr(%s, %s)', $value1, $value2);
    }

    public function getUnionDistinctSQL(): string
    {
        return 'UNION DISTINCT';
    }

    public function getListDatabasesSQL(): string
    {
        return 'SELECT name FROM system.databases ORDER BY name';
    }

    public function getListViewsSQL(string $database): string
    {
        return sprintf(
            "SELECT name, as_select FROM system.tables WHERE database = %s AND engine IN ('View', 'MaterializedView', 'LiveView', 'WindowView') ORDER BY name",
            $this->quoteStringLiteral($database),
        );
    }

    public function supportsSavepoints(): bool
    {
        return false;
    }

    public function supportsSequences(): bool
    {
        return false;
    }

    public function supportsIdentityColumns(): bool
    {
        return false;
    }

    public function supportsSchemas(): bool
    {
        return false;
    }

    public function supportsInlineColumnComments(): bool
    {
        return true;
    }

    public function supportsCommentOnStatement(): bool
    {
        return false;
    }

    public function createMetadataProvider(Connection $connection): MetadataProvider
    {
        return new ClickHouseMetadataProvider($connection, $this);
    }

    public function createSchemaManager(Connection $connection): ClickHouseSchemaManager
    {
        return new ClickHouseSchemaManager($connection, $this);
    }

    /** @psalm-suppress DeprecatedClass AbstractPlatform still requires createReservedKeywordsList() in DBAL 4. */
    protected function createReservedKeywordsList(): KeywordList
    {
        return new ClickHouseKeywords;
    }

    protected function initializeDoctrineTypeMappings(): void
    {
        $this->doctrineTypeMapping = [
            'bool' => Types::BOOLEAN,
            'int8' => Types::SMALLINT,
            'uint8' => Types::SMALLINT,
            'int16' => Types::SMALLINT,
            'uint16' => Types::SMALLINT,
            'int32' => Types::INTEGER,
            'uint32' => Types::INTEGER,
            'int64' => Types::BIGINT,
            'uint64' => Types::BIGINT,
            'int128' => Types::STRING,
            'uint128' => Types::STRING,
            'int256' => Types::STRING,
            'uint256' => Types::STRING,
            'float32' => Types::SMALLFLOAT,
            'float64' => Types::FLOAT,
            'decimal' => Types::DECIMAL,
            'decimal32' => Types::DECIMAL,
            'decimal64' => Types::DECIMAL,
            'decimal128' => Types::DECIMAL,
            'decimal256' => Types::DECIMAL,
            'string' => Types::STRING,
            'fixedstring' => Types::STRING,
            'lowcardinality' => Types::STRING,
            'uuid' => Types::GUID,
            'ipv4' => Types::STRING,
            'ipv6' => Types::STRING,
            'date' => Types::DATE_IMMUTABLE,
            'date32' => Types::DATE_IMMUTABLE,
            'datetime' => Types::DATETIME_IMMUTABLE,
            'datetime64' => Types::DATETIME_IMMUTABLE,
            'time' => Types::TIME_IMMUTABLE,
            'time64' => Types::TIME_IMMUTABLE,
            'enum8' => Types::ENUM,
            'enum16' => Types::ENUM,
            'json' => Types::JSON,
            'array' => Types::STRING,
            'map' => Types::STRING,
            'tuple' => Types::STRING,
            'point' => Types::STRING,
            'ring' => Types::STRING,
            'polygon' => Types::STRING,
            'multipolygon' => Types::STRING,
        ];
    }

    private function applyClickHouseTypeWrappers(string $typeDecl, bool $nullable, bool $lowCardinality): string
    {
        $alreadyNullable = preg_match('/\ANullable\(/i', $typeDecl) === 1;
        $alreadyLowCardinality = preg_match('/\ALowCardinality\((.*)\)\z/is', $typeDecl, $lcMatch) === 1;

        if ($alreadyLowCardinality) {
            $inner = trim($lcMatch[1]);
            if ($nullable && preg_match('/\ANullable\(/i', $inner) !== 1 && ! ClickHouseTypeParser::isCompositeType($inner)) {
                return sprintf('LowCardinality(Nullable(%s))', $inner);
            }

            return $typeDecl;
        }

        if ($nullable && ! $alreadyNullable && ! ClickHouseTypeParser::isCompositeType($typeDecl)) {
            $typeDecl = sprintf('Nullable(%s)', $typeDecl);
        }

        if ($lowCardinality) {
            $typeDecl = sprintf('LowCardinality(%s)', $typeDecl);
        }

        return $typeDecl;
    }

    private function resolveKeyClause(mixed $option, mixed $fallbackQuotedColumns): ?string
    {
        if (is_string($option) && trim($option) !== '') {
            $trimmed = trim($option);
            $safe = $this->safeExpression($trimmed, 'table key expression');

            return str_starts_with($safe, '(') || strcasecmp($safe, 'tuple()') === 0
                ? $safe
                : '('.$safe.')';
        }

        if (is_array($option) && $option !== []) {
            $quoted = [];
            /** @psalm-suppress MixedAssignment Column names are validated below. */
            foreach ($option as $column) {
                if (! is_string($column) || trim($column) === '') {
                    throw new InvalidArgumentException('ClickHouse key columns must be non-empty strings.');
                }

                $quoted[] = $this->quoteSingleIdentifier($column);
            }

            return '('.implode(', ', array_values(array_unique($quoted))).')';
        }

        if (is_array($fallbackQuotedColumns) && $fallbackQuotedColumns !== []) {
            $quoted = [];
            /** @psalm-suppress MixedAssignment Fallback columns come from DBAL Index::getQuotedColumns. */
            foreach ($fallbackQuotedColumns as $column) {
                if (is_string($column) && $column !== '') {
                    $quoted[] = $column;
                }
            }

            if ($quoted !== []) {
                return '('.implode(', ', array_values(array_unique($quoted))).')';
            }
        }

        return null;
    }

    private function isKeyPrefix(string $primaryKeyClause, string $orderByClause): bool
    {
        $primaryColumns = $this->extractKeyIdentifiers($primaryKeyClause);
        $orderColumns = $this->extractKeyIdentifiers($orderByClause);

        if ($primaryColumns === [] || count($primaryColumns) > count($orderColumns)) {
            return false;
        }

        foreach ($primaryColumns as $index => $column) {
            if ($orderColumns[$index] !== $column) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private function extractKeyIdentifiers(string $clause): array
    {
        $trimmed = trim($clause);
        if (str_starts_with($trimmed, '(') && str_ends_with($trimmed, ')')) {
            $trimmed = substr($trimmed, 1, -1);
        }

        $identifiers = [];
        foreach (ClickHouseTypeParser::splitTopLevelArgs($trimmed) as $part) {
            $part = trim($part);
            if (str_starts_with($part, '`') && str_ends_with($part, '`') && strlen($part) >= 2) {
                $part = str_replace('``', '`', substr($part, 1, -1));
            }
            if ($part !== '') {
                $identifiers[] = $part;
            }
        }

        return $identifiers;
    }

    private function getSkippingIndexDeclarationSQL(Index $index): string
    {
        if ($index->getType() === IndexType::UNIQUE) {
            throw NotSupported::new('Unique indexes are not supported by ClickHouse.');
        }

        $columns = array_map(
            fn ($indexedColumn): string => $indexedColumn->getColumnName()->toSQL($this),
            $index->getIndexedColumns(),
        );

        /** @psalm-suppress DeprecatedMethod Skipping index metadata options are passed via Index options. */
        $options = $index->getOptions();

        $expression = isset($options['expression']) && is_string($options['expression'])
            ? $this->safeExpression($options['expression'], 'skipping index expression')
            : (count($columns) === 1 ? $columns[0] : '('.implode(', ', $columns).')');

        $type = isset($options['type']) && is_string($options['type'])
            ? $this->safeExpression($options['type'], 'skipping index type')
            : 'minmax';

        $granularity = isset($options['granularity']) && is_int($options['granularity'])
            ? $options['granularity']
            : 1;

        if ($granularity < 1) {
            throw new InvalidArgumentException('ClickHouse skipping index granularity must be at least 1.');
        }

        return sprintf(
            'INDEX %s %s TYPE %s GRANULARITY %d',
            $index->getObjectName()->toSQL($this),
            $expression,
            $type,
            $granularity,
        );
    }

    /** @return array<string, mixed> */
    private function columnProperties(Column $column): array
    {
        return array_merge($column->toArray(true), [
            'name' => $column->getObjectName()->toSQL($this),
            'comment' => $column->getComment(),
        ]);
    }

    private function safeExpression(string $expression, string $label): string
    {
        try {
            return ClickHouseSql::safeExpression($expression, $label);
        } catch (PhpInvalidArgumentException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }
    }
}
