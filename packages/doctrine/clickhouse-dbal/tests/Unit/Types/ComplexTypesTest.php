<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Types;

use ClickHouse\DBAL\Types\ArrayType;
use ClickHouse\DBAL\Types\MapType;
use ClickHouse\DBAL\Types\TupleType;
use InvalidArgumentException;

final class ComplexTypesTest extends TypeTestCase
{
    public function test_array_declaration_and_conversions(): void
    {
        $type = new ArrayType;
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        self::assertSame('Array(String)', $type->getSQLDeclaration([], $clickHouse));
        self::assertSame('Array(Int32)', $type->getSQLDeclaration(['subtype' => 'Int32'], $clickHouse));
        self::assertSame('Array(Nullable(Int32))', $type->getSQLDeclaration(['element_type' => 'Nullable(Int32)'], $clickHouse));
        self::assertSame(['array'], $type->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $type->getMappedDatabaseTypes($other));

        self::assertNull($type->convertToPHPValue(null, $clickHouse));
        self::assertSame(['a', 1], $type->convertToPHPValue(['a', 1], $clickHouse));
        self::assertSame([1, 'a', null], $type->convertToPHPValue('[1,"a",null]', $clickHouse));
        self::assertNull($type->convertToDatabaseValue(null, $clickHouse));
        self::assertSame('[1,"a",null]', $type->convertToDatabaseValue([1, 'a', null], $clickHouse));

        self::assertConversionFails(static fn () => $type->convertToPHPValue('{invalid', $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToPHPValue('"scalar"', $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToPHPValue(123, $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue(['a' => 1], $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue('not-an-array', $clickHouse));
        self::assertInvalidArgumentFails(static fn () => $type->getSQLDeclaration(['subtype' => 'String; DROP'], $clickHouse));
        self::assertInvalidArgumentFails(static fn () => $type->getSQLDeclaration(['subtype' => 1], $clickHouse));
    }

    public function test_map_declaration_and_conversions(): void
    {
        $type = new MapType;
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        self::assertSame('Map(String, String)', $type->getSQLDeclaration([], $clickHouse));
        self::assertSame(
            'Map(String, Int32)',
            $type->getSQLDeclaration(['key_type' => 'String', 'value_type' => 'Int32'], $clickHouse),
        );
        self::assertSame(['map'], $type->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $type->getMappedDatabaseTypes($other));

        self::assertNull($type->convertToPHPValue(null, $clickHouse));
        self::assertSame(['a' => 1, 'b' => 2], $type->convertToPHPValue(['a' => 1, 'b' => 2], $clickHouse));
        self::assertSame(['a' => 1, 'b' => 2], $type->convertToPHPValue('{"a":1,"b":2}', $clickHouse));
        self::assertNull($type->convertToDatabaseValue(null, $clickHouse));
        self::assertSame('{"a":1,"b":2}', $type->convertToDatabaseValue(['a' => 1, 'b' => 2], $clickHouse));

        self::assertConversionFails(static fn () => $type->convertToPHPValue('{invalid', $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToPHPValue('"scalar"', $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToPHPValue(123, $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue('not-an-array', $clickHouse));
        self::assertInvalidArgumentFails(static fn () => $type->getSQLDeclaration(['key_type' => 'String--'], $clickHouse));
        self::assertInvalidArgumentFails(static fn () => $type->getSQLDeclaration(['value_type' => 1], $clickHouse));
    }

    public function test_tuple_declaration_and_conversions(): void
    {
        $type = new TupleType;
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        self::assertSame('Tuple(Int32, String)', $type->getSQLDeclaration(['elements' => ['Int32', 'String']], $clickHouse));
        self::assertSame(['tuple'], $type->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $type->getMappedDatabaseTypes($other));

        self::assertNull($type->convertToPHPValue(null, $clickHouse));
        self::assertSame([1, 'a'], $type->convertToPHPValue([1, 'a'], $clickHouse));
        self::assertSame([1, 'a'], $type->convertToPHPValue('[1,"a"]', $clickHouse));
        self::assertNull($type->convertToDatabaseValue(null, $clickHouse));
        self::assertSame('[1,"a"]', $type->convertToDatabaseValue([1, 'a'], $clickHouse));

        self::assertConversionFails(static fn () => $type->convertToPHPValue('{invalid', $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToPHPValue('{"a":1}', $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToPHPValue(['a' => 1], $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToPHPValue(123, $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue(['a' => 1], $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue('not-a-list', $clickHouse));

        foreach (
            [
                [],
                ['elements' => []],
                ['elements' => ['a' => 'Int32']],
                ['elements' => ['Int32', 1]],
                ['elements' => ['Int32; DROP TABLE x']],
                ['elements' => ['Int32 -- comment']],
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

    public function test_array_php_value_returned_as_is(): void
    {
        $type = new ArrayType;
        $platform = self::clickHousePlatform();
        $value = ['a', 'b', 1];

        self::assertSame($value, $type->convertToPHPValue($value, $platform));
    }
}
