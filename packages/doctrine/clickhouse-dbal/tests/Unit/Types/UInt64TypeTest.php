<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Types;

use ClickHouse\DBAL\Types\UInt64Type;
use Doctrine\DBAL\ParameterType;

final class UInt64TypeTest extends TypeTestCase
{
    public function test_declaration_mapping_and_binding(): void
    {
        $type = new UInt64Type;
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        self::assertSame('UInt64', $type->getSQLDeclaration([], $clickHouse));
        self::assertSame(['uint64'], $type->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $type->getMappedDatabaseTypes($other));
        self::assertSame(ParameterType::STRING, $type->getBindingType());
    }

    public function test_database_conversion(): void
    {
        $type = new UInt64Type;
        $platform = self::clickHousePlatform();

        self::assertNull($type->convertToDatabaseValue(null, $platform));
        self::assertSame('0', $type->convertToDatabaseValue(0, $platform));
        self::assertSame('42', $type->convertToDatabaseValue(42, $platform));
        self::assertSame('18446744073709551615', $type->convertToDatabaseValue('18446744073709551615', $platform));
        self::assertSame('00042', $type->convertToDatabaseValue('00042', $platform));

        self::assertConversionFails(static fn () => $type->convertToDatabaseValue(-1, $platform));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue('18446744073709551616', $platform));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue('1e5', $platform));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue('', $platform));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue(1.5, $platform));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue(true, $platform));
    }

    public function test_php_conversion_preserves_large_values(): void
    {
        $type = new UInt64Type;
        $platform = self::clickHousePlatform();

        self::assertNull($type->convertToPHPValue(null, $platform));
        self::assertSame(0, $type->convertToPHPValue(0, $platform));
        self::assertSame(123, $type->convertToPHPValue('123', $platform));
        self::assertSame(PHP_INT_MAX, $type->convertToPHPValue((string) PHP_INT_MAX, $platform));
        self::assertSame('18446744073709551615', $type->convertToPHPValue('18446744073709551615', $platform));

        self::assertConversionFails(static fn () => $type->convertToPHPValue(-1, $platform));
        self::assertConversionFails(static fn () => $type->convertToPHPValue('18446744073709551616', $platform));
        self::assertConversionFails(static fn () => $type->convertToPHPValue('abc', $platform));
        self::assertConversionFails(static fn () => $type->convertToPHPValue(1.5, $platform));
    }
}
