<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Types;

use ClickHouse\DBAL\Types\Date32Type;
use ClickHouse\DBAL\Types\DateTime64Type;
use DateTime;
use DateTimeImmutable;

final class DateTypesTest extends TypeTestCase
{
    public function test_date32_declaration_mapping_and_conversions(): void
    {
        $type = new Date32Type;
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        self::assertSame('Date32', $type->getSQLDeclaration([], $clickHouse));
        self::assertSame(['date32'], $type->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $type->getMappedDatabaseTypes($other));

        $date = new DateTimeImmutable('2024-02-29');
        self::assertSame('2024-02-29', $type->convertToDatabaseValue($date, $clickHouse));
        self::assertNull($type->convertToDatabaseValue(null, $clickHouse));

        $php = $type->convertToPHPValue('2024-02-29', $clickHouse);
        self::assertInstanceOf(DateTimeImmutable::class, $php);
        self::assertSame('2024-02-29', $php->format('Y-m-d'));
        self::assertNull($type->convertToPHPValue(null, $clickHouse));
    }

    public function test_date_time64_declaration(): void
    {
        $type = new DateTime64Type;
        $platform = self::clickHousePlatform();

        self::assertSame('DateTime64(3)', $type->getSQLDeclaration([], $platform));
        self::assertSame('DateTime64(0)', $type->getSQLDeclaration(['precision' => 0], $platform));
        self::assertSame('DateTime64(9)', $type->getSQLDeclaration(['precision' => 9], $platform));
        self::assertSame(
            "DateTime64(6, 'UTC')",
            $type->getSQLDeclaration(['precision' => 6, 'timezone' => 'UTC'], $platform),
        );
        self::assertSame(
            "DateTime64(3, 'Asia/Tokyo')",
            $type->getSQLDeclaration(['timezone' => 'Asia/Tokyo'], $platform),
        );

        $this->expectException(\InvalidArgumentException::class);
        $type->getSQLDeclaration(['precision' => 10], $platform);
    }

    public function test_date_time64_rejects_invalid_precision_and_timezone(): void
    {
        $type = new DateTime64Type;
        $platform = self::clickHousePlatform();

        foreach ([['precision' => -1], ['precision' => 10], ['precision' => 'abc'], ['timezone' => 1]] as $column) {
            try {
                $type->getSQLDeclaration($column, $platform);
                self::fail('Expected InvalidArgumentException.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $type->getSQLDeclaration(['timezone' => 'UTC; DROP TABLE x'], $platform);
    }

    public function test_date_time64_mapping_and_php_conversions(): void
    {
        $type = new DateTime64Type;
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        self::assertSame(['datetime64'], $type->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $type->getMappedDatabaseTypes($other));

        self::assertNull($type->convertToPHPValue(null, $clickHouse));

        $fromString = $type->convertToPHPValue('2024-01-02 03:04:05.123456', $clickHouse);
        self::assertInstanceOf(DateTimeImmutable::class, $fromString);
        self::assertSame('2024-01-02 03:04:05.123456', $fromString->format('Y-m-d H:i:s.u'));

        $withoutMicroseconds = $type->convertToPHPValue('2024-01-02 03:04:05', $clickHouse);
        self::assertInstanceOf(DateTimeImmutable::class, $withoutMicroseconds);
        self::assertSame('2024-01-02 03:04:05.000000', $withoutMicroseconds->format('Y-m-d H:i:s.u'));

        $fromTimestamp = $type->convertToPHPValue(1700000000, $clickHouse);
        self::assertInstanceOf(DateTimeImmutable::class, $fromTimestamp);
        self::assertSame(1700000000, $fromTimestamp->getTimestamp());

        $alreadyImmutable = new DateTimeImmutable('2024-01-02 03:04:05.123456');
        self::assertSame($alreadyImmutable, $type->convertToPHPValue($alreadyImmutable, $clickHouse));

        $mutable = new DateTime('2024-01-02 03:04:05');
        $convertedMutable = $type->convertToPHPValue($mutable, $clickHouse);
        self::assertInstanceOf(DateTimeImmutable::class, $convertedMutable);
        self::assertSame('2024-01-02 03:04:05', $convertedMutable->format('Y-m-d H:i:s'));

        self::assertConversionFails(static fn () => $type->convertToPHPValue('not-a-date', $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToPHPValue([], $clickHouse));
    }

    public function test_date_time64_database_conversion(): void
    {
        $type = new DateTime64Type;
        $platform = self::clickHousePlatform();

        self::assertNull($type->convertToDatabaseValue(null, $platform));

        $date = new DateTimeImmutable('2024-01-02 03:04:05.123456');
        self::assertSame('2024-01-02 03:04:05.123456', $type->convertToDatabaseValue($date, $platform));

        $mutable = new DateTime('2024-01-02 03:04:05');
        self::assertSame('2024-01-02 03:04:05.000000', $type->convertToDatabaseValue($mutable, $platform));

        self::assertConversionFails(static fn () => $type->convertToDatabaseValue('2024-01-02', $platform));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue(123, $platform));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue(new \stdClass, $platform));
    }
}
