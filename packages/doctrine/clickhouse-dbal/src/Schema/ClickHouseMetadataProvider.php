<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Schema;

use ClickHouse\DBAL\Platforms\ClickHousePlatform;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DatabaseRequired;
use Doctrine\DBAL\Platforms\Exception\NotSupported;
use Doctrine\DBAL\Schema\Exception\UnsupportedName;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Metadata\DatabaseMetadataRow;
use Doctrine\DBAL\Schema\Metadata\ForeignKeyConstraintColumnMetadataRow;
use Doctrine\DBAL\Schema\Metadata\IndexColumnMetadataRow;
use Doctrine\DBAL\Schema\Metadata\MetadataProvider;
use Doctrine\DBAL\Schema\Metadata\PrimaryKeyConstraintColumnRow;
use Doctrine\DBAL\Schema\Metadata\TableColumnMetadataRow;
use Doctrine\DBAL\Schema\Metadata\TableMetadataRow;
use Doctrine\DBAL\Schema\Metadata\UniqueConstraintColumnMetadataRow;
use Doctrine\DBAL\Schema\Metadata\ViewMetadataRow;

final readonly class ClickHouseMetadataProvider implements MetadataProvider
{
    /** @var non-empty-string */
    private string $databaseName;

    public function __construct(
        private Connection $connection,
        private ClickHousePlatform $platform,
    ) {
        $databaseName = $connection->fetchOne('SELECT currentDatabase()');

        if (! is_string($databaseName) || $databaseName === '') {
            throw DatabaseRequired::new(__METHOD__);
        }

        $this->databaseName = $databaseName;
    }

    /** @return iterable<DatabaseMetadataRow> */
    public function getAllDatabaseNames(): iterable
    {
        foreach ($this->connection->iterateNumeric('SELECT name FROM system.databases ORDER BY name') as $row) {
            $name = isset($row[0]) && is_string($row[0]) ? $row[0] : '';
            if ($name !== '') {
                yield new DatabaseMetadataRow($name);
            }
        }
    }

    public function getAllSchemaNames(): iterable
    {
        throw NotSupported::new(__METHOD__);
    }

    /** @return iterable<TableMetadataRow> */
    public function getAllTableNames(): iterable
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

        foreach ($this->connection->iterateNumeric($sql, [$this->databaseName]) as $row) {
            $name = isset($row[0]) && is_string($row[0]) ? $row[0] : '';
            if ($name !== '') {
                yield new TableMetadataRow(null, $name, []);
            }
        }
    }

    /** @return iterable<TableColumnMetadataRow> */
    public function getTableColumnsForAllTables(): iterable
    {
        return $this->getTableColumns(null);
    }

    /**
     * @param  ?non-empty-string  $schemaName
     * @param  non-empty-string  $tableName
     * @return iterable<TableColumnMetadataRow>
     */
    public function getTableColumnsForTable(?string $schemaName, string $tableName): iterable
    {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return $this->getTableColumns($tableName);
    }

    /** @return iterable<IndexColumnMetadataRow> */
    public function getIndexColumnsForAllTables(): iterable
    {
        return $this->getIndexColumns(null);
    }

    /**
     * @param  ?non-empty-string  $schemaName
     * @param  non-empty-string  $tableName
     * @return iterable<IndexColumnMetadataRow>
     */
    public function getIndexColumnsForTable(?string $schemaName, string $tableName): iterable
    {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return $this->getIndexColumns($tableName);
    }

    /** @return iterable<PrimaryKeyConstraintColumnRow> */
    public function getPrimaryKeyConstraintColumnsForAllTables(): iterable
    {
        return $this->getPrimaryKeyColumns(null);
    }

    /**
     * @param  ?non-empty-string  $schemaName
     * @param  non-empty-string  $tableName
     * @return iterable<PrimaryKeyConstraintColumnRow>
     */
    public function getPrimaryKeyConstraintColumnsForTable(?string $schemaName, string $tableName): iterable
    {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return $this->getPrimaryKeyColumns($tableName);
    }

    /** @return iterable<UniqueConstraintColumnMetadataRow> */
    public function getUniqueConstraintColumnsForAllTables(): iterable
    {
        return [];
    }

    /**
     * @param  ?non-empty-string  $schemaName
     * @param  non-empty-string  $tableName
     * @return iterable<UniqueConstraintColumnMetadataRow>
     */
    public function getUniqueConstraintColumnsForTable(?string $schemaName, string $tableName): iterable
    {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return [];
    }

    /** @return iterable<ForeignKeyConstraintColumnMetadataRow> */
    public function getForeignKeyConstraintColumnsForAllTables(): iterable
    {
        return [];
    }

    /**
     * @param  ?non-empty-string  $schemaName
     * @param  non-empty-string  $tableName
     * @return iterable<ForeignKeyConstraintColumnMetadataRow>
     */
    public function getForeignKeyConstraintColumnsForTable(?string $schemaName, string $tableName): iterable
    {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return [];
    }

    /** @return iterable<TableMetadataRow> */
    public function getTableOptionsForAllTables(): iterable
    {
        return $this->getTableOptions(null);
    }

    /**
     * @param  ?non-empty-string  $schemaName
     * @param  non-empty-string  $tableName
     * @return iterable<TableMetadataRow>
     */
    public function getTableOptionsForTable(?string $schemaName, string $tableName): iterable
    {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return $this->getTableOptions($tableName);
    }

    /** @return iterable<ViewMetadataRow> */
    public function getAllViews(): iterable
    {
        $sql = <<<'SQL'
        SELECT name, as_select
        FROM system.tables
        WHERE database = ?
          AND engine IN ('View', 'MaterializedView', 'LiveView', 'WindowView')
        ORDER BY name
        SQL;

        foreach ($this->connection->iterateNumeric($sql, [$this->databaseName]) as $row) {
            $name = isset($row[0]) && is_string($row[0]) ? $row[0] : '';
            $definition = isset($row[1]) && is_string($row[1]) ? $row[1] : '';

            if ($name !== '') {
                yield new ViewMetadataRow(null, $name, $definition);
            }
        }
    }

    public function getAllSequences(): iterable
    {
        throw NotSupported::new(__METHOD__);
    }

    /** @return iterable<TableColumnMetadataRow> */
    private function getTableColumns(?string $tableName): iterable
    {
        $conditions = [
            'c.database = ?',
            't.database = ?',
            "t.engine NOT IN ('View', 'MaterializedView', 'LiveView', 'WindowView')",
            't.is_temporary = 0',
            "NOT startsWith(t.name, '.inner')",
        ];
        $params = [$this->databaseName, $this->databaseName];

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

        $typeProvider = $this->connection->getConfiguration()->getTypeProvider();

        foreach ($this->connection->iterateNumeric($sql, $params) as $row) {
            $table = isset($row[0]) && is_string($row[0]) ? $row[0] : '';
            $name = isset($row[1]) && is_string($row[1]) ? $row[1] : '';
            if ($table === '' || $name === '') {
                continue;
            }

            $column = ColumnMetadataMapper::mapColumn(
                [
                    'name' => $name,
                    'type' => isset($row[2]) && is_string($row[2]) ? $row[2] : 'String',
                    'default_kind' => isset($row[3]) && is_string($row[3]) ? $row[3] : '',
                    'default_expression' => isset($row[4]) && is_string($row[4]) ? $row[4] : '',
                    'comment' => isset($row[5]) && is_string($row[5]) ? $row[5] : '',
                ],
                $this->platform,
                $typeProvider,
                true,
            );

            yield new TableColumnMetadataRow(null, $table, $column);
        }
    }

    /** @return iterable<IndexColumnMetadataRow> */
    private function getIndexColumns(?string $tableName): iterable
    {
        $conditions = ['database = ?'];
        $params = [$this->databaseName];

        if ($tableName !== null) {
            $conditions[] = 'table = ?';
            $params[] = $tableName;
        }

        $sql = sprintf(
            <<<'SQL'
            SELECT table, name, expr
            FROM system.data_skipping_indices
            WHERE %s
            ORDER BY table, name
            SQL,
            implode(' AND ', $conditions),
        );

        $columnsByTable = $this->fetchValidColumnsByTable($tableName);

        foreach ($this->connection->iterateNumeric($sql, $params) as $row) {
            $table = isset($row[0]) && is_string($row[0]) ? $row[0] : '';
            $indexName = isset($row[1]) && is_string($row[1]) ? $row[1] : '';
            $expr = isset($row[2]) && is_string($row[2]) ? $row[2] : '';

            if ($table === '' || $indexName === '') {
                continue;
            }

            $validColumns = $columnsByTable[$table] ?? [];
            $indexColumns = ColumnMetadataMapper::parseKeyColumnNames($expr, $validColumns);

            foreach ($indexColumns as $columnName) {
                yield new IndexColumnMetadataRow(
                    schemaName: null,
                    tableName: $table,
                    indexName: $indexName,
                    type: IndexType::REGULAR,
                    isClustered: false,
                    predicate: null,
                    columnName: $columnName,
                    columnLength: null,
                );
            }
        }
    }

    /** @return iterable<PrimaryKeyConstraintColumnRow> */
    private function getPrimaryKeyColumns(?string $tableName): iterable
    {
        $conditions = [
            'database = ?',
            "engine NOT IN ('View', 'MaterializedView', 'LiveView', 'WindowView')",
            'is_temporary = 0',
            "NOT startsWith(name, '.inner')",
            "primary_key != ''",
        ];
        $params = [$this->databaseName];

        if ($tableName !== null) {
            $conditions[] = 'name = ?';
            $params[] = $tableName;
        }

        $sql = sprintf(
            <<<'SQL'
            SELECT name, primary_key
            FROM system.tables
            WHERE %s
            ORDER BY name
            SQL,
            implode(' AND ', $conditions),
        );

        $columnsByTable = $this->fetchValidColumnsByTable($tableName);

        foreach ($this->connection->iterateNumeric($sql, $params) as $row) {
            $table = isset($row[0]) && is_string($row[0]) ? $row[0] : '';
            $primaryKey = isset($row[1]) && is_string($row[1]) ? $row[1] : '';

            if ($table === '' || $primaryKey === '') {
                continue;
            }

            $validColumns = $columnsByTable[$table] ?? [];
            foreach (ColumnMetadataMapper::parseKeyColumnNames($primaryKey, $validColumns) as $columnName) {
                yield new PrimaryKeyConstraintColumnRow(
                    schemaName: null,
                    tableName: $table,
                    constraintName: null,
                    isClustered: true,
                    columnName: $columnName,
                );
            }
        }
    }

    /** @return iterable<TableMetadataRow> */
    private function getTableOptions(?string $tableName): iterable
    {
        $conditions = [
            'database = ?',
            "engine NOT IN ('View', 'MaterializedView', 'LiveView', 'WindowView')",
            'is_temporary = 0',
            "NOT startsWith(name, '.inner')",
        ];
        $params = [$this->databaseName];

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

        foreach ($this->connection->iterateNumeric($sql, $params) as $row) {
            $table = isset($row[0]) && is_string($row[0]) ? $row[0] : '';
            if ($table === '') {
                continue;
            }

            $options = [
                'engine' => isset($row[2]) && is_string($row[2]) && $row[2] !== ''
                    ? $row[2]
                    : (isset($row[1]) && is_string($row[1]) ? $row[1] : ''),
                'order_by' => isset($row[3]) && is_string($row[3]) ? $row[3] : '',
                'primary_key' => isset($row[4]) && is_string($row[4]) ? $row[4] : '',
                'partition_by' => isset($row[5]) && is_string($row[5]) ? $row[5] : '',
                'sample_by' => isset($row[6]) && is_string($row[6]) ? $row[6] : '',
                'comment' => isset($row[7]) && is_string($row[7]) ? $row[7] : '',
            ];

            yield new TableMetadataRow(null, $table, $options);
        }
    }

    /** @return array<string, array<string, true>> */
    private function fetchValidColumnsByTable(?string $tableName): array
    {
        $conditions = ['database = ?'];
        $params = [$this->databaseName];

        if ($tableName !== null) {
            $conditions[] = 'table = ?';
            $params[] = $tableName;
        }

        $sql = sprintf(
            'SELECT table, name FROM system.columns WHERE %s ORDER BY table, position',
            implode(' AND ', $conditions),
        );

        $columnsByTable = [];
        foreach ($this->connection->iterateNumeric($sql, $params) as $row) {
            $table = isset($row[0]) && is_string($row[0]) ? $row[0] : '';
            $column = isset($row[1]) && is_string($row[1]) ? $row[1] : '';
            if ($table !== '' && $column !== '') {
                $columnsByTable[$table][$column] = true;
            }
        }

        return $columnsByTable;
    }
}
