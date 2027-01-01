<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Types;

use ClickHouse\DBAL\Types\ClickHouseDateTimeImmutableType;
use ClickHouse\DBAL\Types\ClickHouseDateTimeType;
use ClickHouse\DBAL\Types\ClickHouseDateTimeTzImmutableType;
use ClickHouse\DBAL\Types\ClickHouseDateTimeTzType;
use ClickHouse\DBAL\Types\ClickHouseTimeImmutableType;
use ClickHouse\DBAL\Types\ClickHouseTimeType;
use DateTime;
use DateTimeImmutable;

final class DateTimeAndTimeOverrideTypesTest extends TypeTestCase
{
    public function test_date_time_immutable_handles_unix_timestamps(): void
    {
        $type = new ClickHouseDateTimeImmutableType;
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        $expected = (new DateTimeImmutable)->setTimestamp(1700000000);
        $actual = $type->convertToPHPValue(1700000000, $clickHouse);

        self::assertInstanceOf(DateTimeImmutable::class, $actual);
        self::assertSame($expected->getTimestamp(), $actual->getTimestamp());
        self::assertNull($type->convertToPHPValue(null, $clickHouse));

        $fromString = $type->convertToPHPValue('2024-01-02 03:04:05', $clickHouse);
        self::assertInstanceOf(DateTimeImmutable::class, $fromString);
        self::assertSame('2024-01-02 03:04:05', $fromString->format('Y-m-d H:i:s'));

        self::assertSame(['datetime'], $type->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $type->getMappedDatabaseTypes($other));
    }

    public function test_mutable_and_tz_date_time_overrides_handle_unix_timestamps(): void
    {
        $clickHouse = self::clickHousePlatform();

        $mutable = (new ClickHouseDateTimeType)->convertToPHPValue(1700000000, $clickHouse);
        self::assertInstanceOf(DateTime::class, $mutable);
        self::assertSame(1700000000, $mutable->getTimestamp());
        self::assertNull((new ClickHouseDateTimeType)->convertToPHPValue(null, $clickHouse));

        $tzImmutable = (new ClickHouseDateTimeTzImmutableType)->convertToPHPValue(1700000000, $clickHouse);
        self::assertInstanceOf(DateTimeImmutable::class, $tzImmutable);
        self::assertSame(1700000000, $tzImmutable->getTimestamp());

        $tzMutable = (new ClickHouseDateTimeTzType)->convertToPHPValue(1700000000, $clickHouse);
        self::assertInstanceOf(DateTime::class, $tzMutable);
        self::assertSame(1700000000, $tzMutable->getTimestamp());
    }

    public function test_time_overrides_handle_integer_seconds(): void
    {
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        $immutableType = new ClickHouseTimeImmutableType;
        $actual = $immutableType->convertToPHPValue(3661, $clickHouse);
        self::assertInstanceOf(DateTimeImmutable::class, $actual);
        self::assertSame('01:01:01', $actual->format('H:i:s'));
        self::assertNull($immutableType->convertToPHPValue(null, $clickHouse));

        $fromString = $immutableType->convertToPHPValue('01:01:01', $clickHouse);
        self::assertInstanceOf(DateTimeImmutable::class, $fromString);
        self::assertSame('01:01:01', $fromString->format('H:i:s'));
        self::assertSame(['time'], $immutableType->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $immutableType->getMappedDatabaseTypes($other));

        $mutableType = new ClickHouseTimeType;
        $mutable = $mutableType->convertToPHPValue(3661, $clickHouse);
        self::assertInstanceOf(DateTime::class, $mutable);
        self::assertSame('01:01:01', $mutable->format('H:i:s'));
        self::assertNull($mutableType->convertToPHPValue(null, $clickHouse));
    }
}
