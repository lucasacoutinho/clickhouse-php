<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Platforms;

use ClickHouse\DBAL\Platforms\ClickHousePlatform;
use ClickHouse\DBAL\Types\ClickHouseTypes;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\Exception\NotSupported;
use Doctrine\DBAL\Query\ForUpdate;
use Doctrine\DBAL\Query\ForUpdate\ConflictResolutionMode;
use Doctrine\DBAL\Query\Limit;
use Doctrine\DBAL\Query\SelectQuery;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ColumnDiff;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\DBAL\Types\TypeRegistry;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;

final class ClickHousePlatformTest extends TestCase
{
    private ClickHousePlatform $platform;

    protected function setUp(): void
    {
        $this->platform = new ClickHousePlatform;
        $this->platform->setTypeProvider(new TypeRegistry);
    }

    public function test_quotes_identifiers_with_backticks_and_escapes_strings(): void
    {
        self::assertSame('`users`', $this->platform->quoteSingleIdentifier('users'));
        self::assertSame('`my``table`', $this->platform->quoteSingleIdentifier('my`table'));
        self::assertSame("'a\\'b\\\\c'", $this->platform->quoteStringLiteral("a'b\\c"));
    }

    public function test_generates_create_table_with_merge_tree_defaults_and_click_house_options(): void
    {
        $table = new Table('events');
        $table->addColumn('id', Types::BIGINT, ['unsigned' => true]);
        $table->addColumn('tenant_id', Types::INTEGER, ['unsigned' => true]);
        $table->addColumn('note', Types::STRING, ['notnull' => false, 'comment' => 'Optional note']);
        $table->addColumn('amount', Types::DECIMAL, ['precision' => 12, 'scale' => 2]);
        $table->addColumn('occurred_at', Types::DATETIME_IMMUTABLE);
        $table->setPrimaryKey(['tenant_id', 'id']);
        $table->addOption('engine', 'ReplacingMergeTree()');
        $table->addOption('partition_by', 'toYYYYMM(occurred_at)');
        $table->addOption('order_by', ['tenant_id', 'id', 'occurred_at']);
        $table->addOption('settings', ['index_granularity' => 8192]);
        $table->addOption('comment', 'Analytics events');

        $sql = $this->platform->getCreateTableSQL($table);

        self::assertSame([
            "CREATE TABLE events (id UInt64, tenant_id UInt32, note Nullable(String) COMMENT 'Optional note', amount Decimal(12, 2), occurred_at DateTime)"
            .' ENGINE = ReplacingMergeTree()'
            .' PARTITION BY toYYYYMM(occurred_at)'
            .' PRIMARY KEY (tenant_id, id)'
            .' ORDER BY (`tenant_id`, `id`, `occurred_at`)'
            .' SETTINGS index_granularity = 8192'
            ." COMMENT 'Analytics events'",
        ], $sql);
    }

    public function test_omits_incompatible_primary_key_when_order_by_starts_with_different_column(): void
    {
        $table = new Table('events');
        $table->addColumn('id', Types::GUID);
        $table->addColumn('site_id', Types::BIGINT, ['unsigned' => true]);
        $table->addColumn('occurred_at', Types::DATETIME_IMMUTABLE);
        $table->setPrimaryKey(['id']);
        $table->addOption('order_by', ['site_id', 'occurred_at', 'id']);

        self::assertSame([
            'CREATE TABLE events (id UUID, site_id UInt64, occurred_at DateTime)'
            .' ENGINE = MergeTree()'
            .' ORDER BY (`site_id`, `occurred_at`, `id`)',
        ], $this->platform->getCreateTableSQL($table));
    }

    public function test_defaults_to_order_by_tuple_when_no_primary_key_on_merge_tree(): void
    {
        $table = new Table('logs');
        $table->addColumn('message', Types::TEXT);

        self::assertSame(
            ['CREATE TABLE logs (message String) ENGINE = MergeTree() ORDER BY tuple()'],
            $this->platform->getCreateTableSQL($table),
        );
    }

    public function test_generates_alter_table_sql_for_add_modify_rename_drop_and_skipping_index(): void
    {
        $oldTable = new Table('events');
        $oldTable->addColumn('id', Types::BIGINT, ['unsigned' => true]);
        $oldStatus = $oldTable->addColumn('status', Types::STRING);
        $oldDrop = $oldTable->addColumn('legacy', Types::STRING);

        $newCol = Column::editor()
            ->setUnquotedName('country')
            ->setTypeName(Types::STRING)
            ->setNotNull(false)
            ->create();

        $renamedStatus = Column::editor()
            ->setUnquotedName('state')
            ->setTypeName(Types::STRING)
            ->setDefaultValue('new')
            ->create();

        $skipIndex = new Index('idx_state', ['state'], false, false, [], [
            'type' => 'set(100)',
            'granularity' => 4,
        ]);

        $diff = new TableDiff(
            oldTable: $oldTable,
            addedColumns: [$newCol],
            changedColumns: ['status' => new ColumnDiff($oldStatus, $renamedStatus)],
            droppedColumns: [$oldDrop],
            addedIndexes: [$skipIndex],
        );

        self::assertSame([
            'ALTER TABLE `events` ADD COLUMN `country` Nullable(String)',
            'ALTER TABLE `events` RENAME COLUMN `status` TO `state`',
            "ALTER TABLE `events` MODIFY COLUMN `state` String DEFAULT 'new'",
            'ALTER TABLE `events` DROP COLUMN `legacy`',
            'ALTER TABLE `events` ADD INDEX `idx_state` `state` TYPE set(100) GRANULARITY 4',
        ], $this->platform->getAlterTableSQL($diff));
    }

    public function test_generates_click_house_expressions(): void
    {
        self::assertSame('currentDatabase()', $this->platform->getCurrentDatabaseExpression());
        self::assertSame('lengthUTF8(name)', $this->platform->getLengthExpression('name'));
        self::assertSame("positionUTF8(name, 'foo')", $this->platform->getLocateExpression('name', "'foo'"));
        self::assertSame('substringUTF8(name, 2, 4)', $this->platform->getSubstringExpression('name', '2', '4'));
        self::assertSame("concat(a, ' ', b)", $this->platform->getConcatExpression('a', "' '", 'b'));
        self::assertSame("dateDiff('day', d2, d1)", $this->platform->getDateDiffExpression('d1', 'd2'));
        self::assertSame('addDays(ts, 7)', $this->platform->getDateAddDaysExpression('ts', '7'));
        self::assertSame('subtractHours(ts, 3)', $this->platform->getDateSubHourExpression('ts', '3'));
        self::assertSame('bitAnd(a, b)', $this->platform->getBitAndComparisonExpression('a', 'b'));
        self::assertSame('bitOr(a, b)', $this->platform->getBitOrComparisonExpression('a', 'b'));
        self::assertSame('modulo(a, b)', $this->platform->getModExpression('a', 'b'));
        self::assertSame('UNION DISTINCT', $this->platform->getUnionDistinctSQL());
        self::assertSame('RENAME TABLE old_t TO new_t', $this->platform->getRenameTableSQL('old_t', 'new_t'));
        self::assertSame('TRUNCATE TABLE `events`', $this->platform->getTruncateTableSQL('events'));
    }

    public function test_rejects_unsupported_relational_features(): void
    {
        self::assertFalse($this->platform->supportsSavepoints());
        self::assertFalse($this->platform->supportsSequences());
        self::assertFalse($this->platform->supportsIdentityColumns());
        self::assertFalse($this->platform->supportsSchemas());

        $this->expectException(NotSupported::class);
        $this->platform->getSetTransactionIsolationSQL(TransactionIsolationLevel::READ_COMMITTED);
    }

    public function test_rejects_foreign_keys(): void
    {
        $fk = new ForeignKeyConstraint(['user_id'], 'users', ['id'], 'fk_user');

        $this->expectException(NotSupported::class);
        $this->platform->getCreateForeignKeySQL($fk, 'events');
    }

    public function test_generates_projections_and_keeps_geometry_non_nullable(): void
    {
        $this->platform->setTypeProvider(ClickHouseTypes::createTypeRegistry());

        $table = new Table('geo_events');
        $table->addColumn('id', ClickHouseTypes::UINT64);
        $table->addColumn('user_id', ClickHouseTypes::UINT64);
        $table->addColumn('loc', ClickHouseTypes::POINT, ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addOption('projections', [
            'by_user' => 'SELECT user_id, count() GROUP BY user_id',
        ]);

        self::assertSame([
            'CREATE TABLE geo_events (id UInt64, user_id UInt64, loc Point, PROJECTION `by_user` (SELECT user_id, count() GROUP BY user_id))'
            .' ENGINE = MergeTree() PRIMARY KEY (id) ORDER BY (id)',
        ], $this->platform->getCreateTableSQL($table));
    }

    public function test_rejects_auto_increment_and_pessimistic_locks(): void
    {
        self::assertSame('events', $this->platform->appendLockHint('events', LockMode::NONE));
        self::assertSame('events', $this->platform->appendLockHint('events', LockMode::OPTIMISTIC));

        try {
            $this->platform->getIntegerTypeDeclarationSQL(['autoincrement' => true]);
            self::fail('Expected NotSupported for autoincrement.');
        } catch (NotSupported) {
            self::assertTrue(true);
        }

        try {
            $this->platform->appendLockHint('events', LockMode::PESSIMISTIC_WRITE);
            self::fail('Expected NotSupported for pessimistic write lock.');
        } catch (NotSupported) {
            self::assertTrue(true);
        }

        $this->expectException(NotSupported::class);
        $this->platform->createSelectSQLBuilder()->buildSQL(new SelectQuery(
            distinct: false,
            columns: ['1'],
            from: ['events'],
            where: null,
            groupBy: [],
            having: null,
            orderBy: [],
            limit: new Limit(null, 0),
            forUpdate: new ForUpdate(ConflictResolutionMode::ORDINARY),
        ));
    }
}
