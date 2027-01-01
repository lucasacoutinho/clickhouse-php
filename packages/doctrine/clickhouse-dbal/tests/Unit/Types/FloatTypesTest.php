<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Types;

use ClickHouse\DBAL\Types\Float32Type;
use ClickHouse\DBAL\Types\Float64Type;
use Doctrine\DBAL\Types\Type;

final class FloatTypesTest extends TypeTestCase
{
    /** @return list<array{Type, string}> */
    private static function floatTypes(): array
    {
        return [
            [new Float32Type, 'Float32'],
            [new Float64Type, 'Float64'],
        ];
    }

    public function test_declarations_and_mappings(): void
    {
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        foreach (self::floatTypes() as [$type, $name]) {
            self::assertSame($name, $type->getSQLDeclaration([], $clickHouse));
            self::assertSame([strtolower($name)], $type->getMappedDatabaseTypes($clickHouse));
            self::assertSame([], $type->getMappedDatabaseTypes($other));
        }
    }

    public function test_conversions(): void
    {
        $platform = self::clickHousePlatform();

        foreach (self::floatTypes() as [$type]) {
            self::assertNull($type->convertToDatabaseValue(null, $platform));
            self::assertNull($type->convertToPHPValue(null, $platform));
            self::assertSame(1.5, $type->convertToDatabaseValue(1.5, $platform));
            self::assertSame(2.0, $type->convertToDatabaseValue(2, $platform));
            self::assertSame(3.25, $type->convertToDatabaseValue('3.25', $platform));
            self::assertSame(3.25, $type->convertToPHPValue('3.25', $platform));
            self::assertSame(-0.5, $type->convertToPHPValue(-0.5, $platform));

            self::assertConversionFails(static fn () => $type->convertToDatabaseValue(INF, $platform));
            self::assertConversionFails(static fn () => $type->convertToDatabaseValue(-INF, $platform));
            self::assertConversionFails(static fn () => $type->convertToDatabaseValue(NAN, $platform));
            self::assertConversionFails(static fn () => $type->convertToDatabaseValue('abc', $platform));
            self::assertConversionFails(static fn () => $type->convertToDatabaseValue(true, $platform));
            self::assertConversionFails(static fn () => $type->convertToPHPValue(NAN, $platform));
            self::assertConversionFails(static fn () => $type->convertToPHPValue('not-a-float', $platform));
        }
    }
}
