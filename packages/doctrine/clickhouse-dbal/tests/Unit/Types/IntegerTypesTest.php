<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Types;

use ClickHouse\DBAL\Types\AbstractIntegerType;
use ClickHouse\DBAL\Types\Int16Type;
use ClickHouse\DBAL\Types\Int32Type;
use ClickHouse\DBAL\Types\Int64Type;
use ClickHouse\DBAL\Types\Int8Type;
use ClickHouse\DBAL\Types\UInt16Type;
use ClickHouse\DBAL\Types\UInt32Type;
use ClickHouse\DBAL\Types\UInt8Type;
use Doctrine\DBAL\ParameterType;

final class IntegerTypesTest extends TypeTestCase
{
    /** @return list<array{AbstractIntegerType, string, int, int}> */
    private static function integerTypes(): array
    {
        return [
            [new Int8Type, 'Int8', -128, 127],
            [new Int16Type, 'Int16', -32768, 32767],
            [new Int32Type, 'Int32', -2147483648, 2147483647],
            [new Int64Type, 'Int64', PHP_INT_MIN, PHP_INT_MAX],
            [new UInt8Type, 'UInt8', 0, 255],
            [new UInt16Type, 'UInt16', 0, 65535],
            [new UInt32Type, 'UInt32', 0, 4294967295],
        ];
    }

    public function test_declarations_mappings_and_binding(): void
    {
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        foreach (self::integerTypes() as [$type, $sqlName]) {
            self::assertSame($sqlName, $type->getSQLDeclaration([], $clickHouse));
            self::assertSame([strtolower($sqlName)], $type->getMappedDatabaseTypes($clickHouse));
            self::assertSame([], $type->getMappedDatabaseTypes($other));
            self::assertSame(ParameterType::INTEGER, $type->getBindingType());
        }
    }

    public function test_bounds_and_conversions(): void
    {
        $platform = self::clickHousePlatform();

        foreach (self::integerTypes() as [$type, , $minimum, $maximum]) {
            self::assertNull($type->convertToDatabaseValue(null, $platform));
            self::assertNull($type->convertToPHPValue(null, $platform));

            self::assertSame($minimum, $type->convertToDatabaseValue($minimum, $platform));
            self::assertSame($maximum, $type->convertToDatabaseValue($maximum, $platform));
            self::assertSame($minimum, $type->convertToDatabaseValue((string) $minimum, $platform));
            self::assertSame($maximum, $type->convertToDatabaseValue((string) $maximum, $platform));

            self::assertSame($minimum, $type->convertToPHPValue($minimum, $platform));
            self::assertSame($maximum, $type->convertToPHPValue((string) $maximum, $platform));

            self::assertConversionFails(static fn () => $type->convertToDatabaseValue($minimum - 1, $platform));
            self::assertConversionFails(static fn () => $type->convertToDatabaseValue($maximum + 1, $platform));
            self::assertConversionFails(static fn () => $type->convertToDatabaseValue('12.5', $platform));
            self::assertConversionFails(static fn () => $type->convertToDatabaseValue('abc', $platform));
            self::assertConversionFails(static fn () => $type->convertToDatabaseValue(true, $platform));
            self::assertConversionFails(static fn () => $type->convertToPHPValue('not-an-int', $platform));
        }
    }

    public function test_int64_rejects_overflowing_string(): void
    {
        $type = new Int64Type;
        $platform = self::clickHousePlatform();

        self::assertSame(PHP_INT_MAX, $type->convertToDatabaseValue((string) PHP_INT_MAX, $platform));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue('9223372036854775808', $platform));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue('-9223372036854775809', $platform));
    }
}
