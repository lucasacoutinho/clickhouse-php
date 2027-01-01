<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Schema;

use ClickHouse\DBAL\Platforms\ClickHousePlatform;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\View;
use LogicException;

/**
 * Schema manager for ClickHouse backed by system catalog tables.
 *
 * @api
 *
 * @extends AbstractSchemaManager<ClickHousePlatform>
 */
class ClickHouseSchemaManager extends AbstractSchemaManager
{
    /** @param array<string, string> $database */
    protected function _getPortableDatabaseDefinition(array $database): string
    {
        return $database['name'] ?? '';
    }

    /**
     * @param  array<string, mixed>  $table
     * @return non-empty-string
     */
    protected function _getPortableTableDefinition(array $table): string
    {
        $name = $table['name'] ?? $table['table'] ?? '';
        if (! is_string($name) || $name === '') {
            throw new LogicException('ClickHouse table metadata row is missing a table name.');
        }

        return $name;
    }

    /** @param array<string, mixed> $view */
    protected function _getPortableViewDefinition(array $view): View
    {
        $name = isset($view['name']) && is_string($view['name']) && $view['name'] !== ''
            ? $view['name']
            : throw new LogicException('ClickHouse view metadata row is missing a view name.');
        $sql = isset($view['as_select']) && is_string($view['as_select']) ? $view['as_select'] : '';

        return View::editor()
            ->setQuotedName($name)
            ->setSQL($sql)
            ->create();
    }

    /** @param array<string, mixed> $tableColumn */
    protected function _getPortableTableColumnDefinition(array $tableColumn): Column
    {
        $name = isset($tableColumn['name']) && is_string($tableColumn['name']) && $tableColumn['name'] !== ''
            ? $tableColumn['name']
            : throw new LogicException('ClickHouse column metadata row is missing a column name.');

        return ColumnMetadataMapper::mapColumn(
            [
                'name' => $name,
                'type' => isset($tableColumn['type']) && is_string($tableColumn['type']) ? $tableColumn['type'] : 'String',
                'default_kind' => isset($tableColumn['default_kind']) && is_string($tableColumn['default_kind']) ? $tableColumn['default_kind'] : '',
                'default_expression' => isset($tableColumn['default_expression']) && is_string($tableColumn['default_expression']) ? $tableColumn['default_expression'] : '',
                'comment' => isset($tableColumn['comment']) && is_string($tableColumn['comment']) ? $tableColumn['comment'] : '',
            ],
            $this->platform,
            $this->connection->getConfiguration()->getTypeProvider(),
        );
    }

    /** @param array<string, mixed> $tableForeignKey */
    protected function _getPortableTableForeignKeyDefinition(array $tableForeignKey): ForeignKeyConstraint
    {
        throw new LogicException('ClickHouse does not support foreign key constraints.');
    }

    protected function selectTableNames(string $databaseName): Result
    {
        $sql = <<<'SQL'
        SELECT name
        FROM system.tables
        WHERE database = ?
          AND engine NOT IN ('View', 'MaterializedView', 'LiveView', 'WindowView')
          AND is_temporary = 0
          AND NOT startsWith(name, '.inner')
        ORDER BY name
        SQL;

        return $this->connection->executeQuery($sql, [$databaseName]);
    }

    protected function selectTableColumns(string $databaseName, ?string $tableName = null): Result
    {
        $conditions = [
            'c.database = ?',
            't.database = ?',
            "t.engine NOT IN ('View', 'MaterializedView', 'LiveView', 'WindowView')",
            't.is_temporary = 0',
            "NOT startsWith(t.name, '.inner')",
        ];
        $params = [$databaseName, $databaseName];

        if ($tableName !== null) {
            $conditions[] = 't.name = ?';
            $params[] = $tableName;
        }

        $sql = sprintf(
            <<<'SQL'
            SELECT c.table,
                   c.name,
                   c.type,
                   c.default_kind,
                   c.default_expression,
                   c.comment
            FROM system.columns AS c
            INNER JOIN system.tables AS t
                ON t.database = c.database AND t.name = c.table
            WHERE %s
            ORDER BY c.table, c.position
            SQL,
            implode(' AND ', $conditions),
        );

        return $this->connection->executeQuery($sql, $params);
    }

    protected function selectIndexColumns(string $databaseName, ?string $tableName = null): Result
    {
        // Primary keys and skipping indexes are expanded from system.tables and
        // system.data_skipping_indices in fetchIndexColumns() so multi-column key
        // order is preserved cleanly.
        return $this->connection->executeQuery('SELECT 1 WHERE 0');
    }

    /** @return list<array<string, mixed>> */
    protected function fetchIndexColumns(string $databaseName, ?string $tableName = null): array
    {
        $conditions = [
            'database = ?',
            "engine NOT IN ('View', 'MaterializedView', 'LiveView', 'WindowView')",
            'is_temporary = 0',
            "NOT startsWith(name, '.inner')",
        ];
        $params = [$databaseName];

        if ($tableName !== null) {
            $conditions[] = 'name = ?';
            $params[] = $tableName;
        }

        $tablesSql = sprintf(
            'SELECT name, primary_key FROM system.tables WHERE %s ORDER BY name',
            implode(' AND ', $conditions),
        );

        $columnsSql = sprintf(
            'SELECT table, name FROM system.columns WHERE database = ?%s ORDER BY table, position',
            $tableName !== null ? ' AND table = ?' : '',
        );

        $validColumnsByTable = [];
        foreach ($this->connection->fetchAllAssociative($columnsSql, $params) as $colRow) {
            $table = isset($colRow['table']) && is_string($colRow['table']) ? $colRow['table'] : '';
            $colName = isset($colRow['name']) && is_string($colRow['name']) ? $colRow['name'] : '';
            if ($table !== '' && $colName !== '') {
                $validColumnsByTable[$table][$colName] = true;
            }
        }

        $rows = [];
        foreach ($this->connection->fetchAllAssociative($tablesSql, $params) as $tableRow) {
            $table = isset($tableRow['name']) && is_string($tableRow['name']) ? $tableRow['name'] : '';
            $primaryKey = isset($tableRow['primary_key']) && is_string($tableRow['primary_key']) ? $tableRow['primary_key'] : '';
            if ($table === '' || $primaryKey === '') {
                continue;
            }

            $validColumns = $validColumnsByTable[$table] ?? [];
            foreach (ColumnMetadataMapper::parseKeyColumnNames($primaryKey, $validColumns) as $columnName) {
                $rows[] = [
                    'table' => $table,
                    'key_name' => 'PRIMARY',
                    'column_name' => $columnName,
                    'non_unique' => false,
                    'primary' => true,
                ];
            }
        }

        $indexConditions = ['database = ?'];
        if ($tableName !== null) {
            $indexConditions[] = 'table = ?';
        }

        $indexSql = sprintf(
            'SELECT table, name, expr FROM system.data_skipping_indices WHERE %s ORDER BY table, name',
            implode(' AND ', $indexConditions),
        );

        foreach ($this->connection->fetchAllAssociative($indexSql, $params) as $indexRow) {
            $table = isset($indexRow['table']) && is_string($indexRow['table']) ? $indexRow['table'] : '';
            $indexName = isset($indexRow['name']) && is_string($indexRow['name']) ? $indexRow['name'] : '';
            $expr = isset($indexRow['expr']) && is_string($indexRow['expr']) ? $indexRow['expr'] : '';

            if ($table === '' || $indexName === '') {
                continue;
            }

            $validColumns = $validColumnsByTable[$table] ?? [];
            foreach (ColumnMetadataMapper::parseKeyColumnNames($expr, $validColumns) as $columnName) {
                $rows[] = [
                    'table' => $table,
                    'key_name' => $indexName,
                    'column_name' => $columnName,
                    'non_unique' => true,
                    'primary' => false,
                ];
            }
        }

        return $rows;
    }

    protected function selectForeignKeyColumns(string $databaseName, ?string $tableName = null): Result
    {
        return $this->connection->executeQuery('SELECT 1 WHERE 0');
    }

    /**
     * @param  ?non-empty-string  $tableName
     * @return array<non-empty-string, array<string, mixed>>
     */
    protected function fetchTableOptionsByTable(string $databaseName, ?string $tableName = null): array
    {
        $conditions = [
            'database = ?',
            "engine NOT IN ('View', 'MaterializedView', 'LiveView', 'WindowView')",
            'is_temporary = 0',
            "NOT startsWith(name, '.inner')",
        ];
        $params = [$databaseName];

        if ($tableName !== null) {
            $conditions[] = 'name = ?';
            $params[] = $tableName;
        }

        $sql = sprintf(
            <<<'SQL'
            SELECT name, engine, engine_full, sorting_key, primary_key, partition_key, sampling_key, comment
            FROM system.tables
            WHERE %s
            ORDER BY name
            SQL,
            implode(' AND ', $conditions),
        );

        /** @var array<non-empty-string, array<string, mixed>> $result */
        $result = [];
        foreach ($this->connection->fetchAllAssociative($sql, $params) as $row) {
            $table = isset($row['name']) && is_string($row['name']) ? $row['name'] : '';
            if ($table === '') {
                continue;
            }

            $result[$table] = [
                'engine' => isset($row['engine_full']) && is_string($row['engine_full']) && $row['engine_full'] !== ''
                    ? $row['engine_full']
                    : (isset($row['engine']) && is_string($row['engine']) ? $row['engine'] : ''),
                'order_by' => isset($row['sorting_key']) && is_string($row['sorting_key']) ? $row['sorting_key'] : '',
                'primary_key' => isset($row['primary_key']) && is_string($row['primary_key']) ? $row['primary_key'] : '',
                'partition_by' => isset($row['partition_key']) && is_string($row['partition_key']) ? $row['partition_key'] : '',
                'sample_by' => isset($row['sampling_key']) && is_string($row['sampling_key']) ? $row['sampling_key'] : '',
                'comment' => isset($row['comment']) && is_string($row['comment']) ? $row['comment'] : '',
            ];
        }

        return $result;
    }
}
