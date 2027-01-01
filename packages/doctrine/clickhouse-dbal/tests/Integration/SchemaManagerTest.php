<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Integration;

use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\View;
use Doctrine\DBAL\Types\Types;

final class SchemaManagerTest extends IntegrationTestCase
{
    public function test_create_introspect_alter_and_drop_table_and_view(): void
    {
        $conn = $this->connection();
        $schemaManager = $conn->createSchemaManager();
        $tableName = $this->uniqueTableName('schema_tbl');
        $viewName = $this->uniqueViewName('schema_view');

        $table = new Table($tableName);
        $table->addColumn('tenant_id', Types::INTEGER, ['unsigned' => true]);
        $table->addColumn('id', Types::BIGINT, ['unsigned' => true]);
        $table->addColumn('title', Types::STRING, ['default' => 'untitled', 'comment' => 'Item title']);
        $table->addColumn('notes', Types::TEXT, ['notnull' => false]);
        $table->addColumn('price', Types::DECIMAL, ['precision' => 12, 'scale' => 2]);
        $table->addColumn('active', Types::BOOLEAN, ['default' => true]);
        $table->addColumn('code', Types::STRING, ['fixed' => true, 'length' => 8]);
        $table->addColumn('created_on', Types::DATE_IMMUTABLE);
        $table->setPrimaryKey(['tenant_id', 'id']);
        $table->addIndex(['title'], 'idx_title', [], ['type' => 'bloom_filter(0.01)', 'granularity' => 2]);
        $table->addOption('engine', 'MergeTree()');
        $table->addOption('comment', 'Integration test table');

        $schemaManager->createTable($table);

        // Modern DBAL 4.3+ introspection via ClickHouseMetadataProvider
        $dbNames = array_map(
            static fn ($n): string => $n->getIdentifier()->getValue(),
            $schemaManager->introspectDatabaseNames(),
        );
        self::assertContains('default', $dbNames);
        self::assertTrue($schemaManager->tableExists($tableName));

        $introspected = $schemaManager->introspectTableByUnquotedName($tableName);
        self::assertSame($tableName, $introspected->getObjectName()->getUnqualifiedName()->getValue());
        self::assertSame('Integration test table', $introspected->getOption('comment'));

        $columns = $introspected->getColumns();
        self::assertCount(8, $columns);
        self::assertTrue($introspected->getColumn('tenant_id')->getUnsigned());
        self::assertTrue($introspected->getColumn('id')->getUnsigned());
        self::assertSame('untitled', $introspected->getColumn('title')->getDefault());
        self::assertSame('Item title', $introspected->getColumn('title')->getComment());
        self::assertFalse($introspected->getColumn('notes')->getNotnull());
        self::assertSame(12, $introspected->getColumn('price')->getPrecision());
        self::assertSame(2, $introspected->getColumn('price')->getScale());
        self::assertTrue($introspected->getColumn('code')->getFixed());
        self::assertSame(8, $introspected->getColumn('code')->getLength());

        $pk = $introspected->getPrimaryKeyConstraint();
        self::assertNotNull($pk);
        self::assertSame(
            ['tenant_id', 'id'],
            array_map(static fn ($c): string => $c->getIdentifier()->getValue(), $pk->getColumnNames()),
        );

        // Views
        $schemaManager->createView(new View($viewName, "SELECT tenant_id, id FROM `{$tableName}`"));
        $views = $schemaManager->introspectViews();
        $viewNames = array_map(static fn (View $v): string => $v->getObjectName()->getUnqualifiedName()->getValue(), $views);
        self::assertContains($viewName, $viewNames);

        // Alter table via Comparator
        $target = clone $introspected;
        $target->addColumn('extra_score', Types::FLOAT, ['notnull' => false]);
        $target->dropColumn('notes');
        $target->addIndex(['price'], 'idx_price', [], ['type' => 'minmax', 'granularity' => 1]);

        $diff = $schemaManager->createComparator()->compareTables($introspected, $target);
        self::assertFalse($diff->isEmpty());
        $schemaManager->alterTable($diff);

        $afterAlter = $schemaManager->introspectTableByUnquotedName($tableName);
        self::assertTrue($afterAlter->hasColumn('extra_score'));
        self::assertFalse($afterAlter->hasColumn('notes'));
        self::assertTrue($afterAlter->hasIndex('idx_price'));

        // Rename and drop
        $renamed = $this->uniqueTableName('schema_renamed');
        $schemaManager->renameTable($tableName, $renamed);
        self::assertFalse($schemaManager->tableExists($tableName));
        self::assertTrue($schemaManager->tableExists($renamed));

        $schemaManager->dropView($viewName);
        $schemaManager->dropTable($renamed);
        self::assertFalse($schemaManager->tableExists($renamed));
    }

    public function test_introspects_legacy_schema_manager_methods(): void
    {
        $conn = $this->connection();
        $schemaManager = $conn->createSchemaManager();
        $tableName = $this->uniqueTableName('legacy_tbl');

        $conn->executeStatement(
            "CREATE TABLE `{$tableName}` (id UInt64, tag LowCardinality(Nullable(String))) ENGINE = MergeTree() ORDER BY id"
        );

        $tables = $schemaManager->listTableNames();
        self::assertContains($tableName, $tables);

        $cols = $schemaManager->listTableColumns($tableName);
        self::assertArrayHasKey('id', $cols);
        self::assertArrayHasKey('tag', $cols);
        self::assertFalse($cols['tag']->getNotnull());

        $indexes = $schemaManager->listTableIndexes($tableName);
        self::assertArrayHasKey('primary', $indexes);
        self::assertSame(['id'], $indexes['primary']->getColumns());
    }
}
