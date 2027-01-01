<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Types;

use ClickHouse\DBAL\Types\FixedStringType;
use ClickHouse\DBAL\Types\LowCardinalityType;
use InvalidArgumentException;

final class FixedStringLowCardinalityTest extends TypeTestCase
{
    public function test_fixed_string_declaration_and_mapping(): void
    {
        $type = new FixedStringType;
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        self::assertSame('FixedString(16)', $type->getSQLDeclaration(['length' => 16], $clickHouse));
        self::assertSame(['fixedstring'], $type->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $type->getMappedDatabaseTypes($other));
        self::assertSame('abc', $type->convertToDatabaseValue('abc', $clickHouse));
        self::assertSame('abc', $type->convertToPHPValue('abc', $clickHouse));

        foreach ([[], ['length' => 0], ['length' => -1], ['length' => '16'], ['length' => 1.5]] as $column) {
            try {
                $type->getSQLDeclaration($column, $clickHouse);
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_low_cardinality_declaration_and_mapping(): void
    {
        $type = new LowCardinalityType;
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        self::assertSame('LowCardinality(String)', $type->getSQLDeclaration([], $clickHouse));
        self::assertSame('LowCardinality(String)', $type->getSQLDeclaration(['subtype' => 'String'], $clickHouse));
        self::assertSame('LowCardinality(UInt8)', $type->getSQLDeclaration(['subtype' => 'UInt8'], $clickHouse));
        self::assertSame('LowCardinality(DateTime64(3))', $type->getSQLDeclaration(['inner_type' => 'DateTime64(3)'], $clickHouse));
        self::assertSame(['lowcardinality'], $type->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $type->getMappedDatabaseTypes($other));

        foreach (
            [
                ['subtype' => ''],
                ['subtype' => '   '],
                ['subtype' => 'String); DROP TABLE x'],
                ['subtype' => 'String -- comment'],
                ['subtype' => 'String # comment'],
                ['subtype' => 'String /* comment */'],
                ['subtype' => "String\nInject"],
                ['subtype' => 123],
            ] as $column
        ) {
            try {
                $type->getSQLDeclaration($column, $clickHouse);
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
