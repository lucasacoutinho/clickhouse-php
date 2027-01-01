<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Support;

use ClickHouse\DBAL\Support\ClickHouseSql;
use ClickHouse\DBAL\Support\ClickHouseValue;
use ClickHouse\DBAL\Support\InsertRows;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ClickHouseSqlAndValueTest extends TestCase
{
    public function test_quotes_identifiers_and_strings_safely(): void
    {
        self::assertSame('`events`', ClickHouseSql::quoteIdentifier('events'));
        self::assertSame('`a``b`', ClickHouseSql::quoteIdentifier('a`b'));
        self::assertSame("'plain'", ClickHouseSql::quoteString('plain'));
        self::assertSame("'it\\'s \\\\ ok\\x0A'", ClickHouseSql::quoteString("it's \\ ok\n"));
    }

    public function test_rejects_unsafe_sql_expressions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ClickHouseSql::safeExpression('MergeTree(); DROP TABLE users', 'engine');
    }

    public function test_encodes_composite_literals(): void
    {
        self::assertSame("['a', 'b\\'c']", ClickHouseValue::array(['a', "b'c"]));
        self::assertSame("{'k': 1, 'flag': 1}", ClickHouseValue::map(['k' => 1, 'flag' => true]));
        self::assertSame("(1, 'x', NULL)", ClickHouseValue::tuple(1, 'x', null));
        self::assertSame('{"ok":true}', ClickHouseValue::json(['ok' => true]));
    }

    public function test_validates_and_chunks_insert_rows(): void
    {
        $types = ['id' => 'UInt64', 'name' => 'String'];
        $chunks = iterator_to_array(InsertRows::chunks([
            ['id' => 1, 'name' => 'a'],
            ['id' => 2, 'name' => 'b'],
            ['id' => 3, 'name' => 'c'],
        ], 2, $types));

        self::assertCount(2, $chunks);
        self::assertCount(2, $chunks[0]);
        self::assertCount(1, $chunks[1]);
    }

    public function test_rejects_mismatched_columns_in_insert_rows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        InsertRows::normalize([['id' => 1, 'wrong' => 'x']], ['id' => 'UInt64', 'name' => 'String']);
    }
}
