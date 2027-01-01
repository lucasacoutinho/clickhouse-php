<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Types;

use ClickHouse\DBAL\Types\BoolType;
use ClickHouse\DBAL\Types\DateTimeType;
use ClickHouse\DBAL\Types\DateType;
use ClickHouse\DBAL\Types\Decimal128Type;
use ClickHouse\DBAL\Types\Decimal32Type;
use ClickHouse\DBAL\Types\Decimal64Type;
use ClickHouse\DBAL\Types\DecimalType;
use ClickHouse\DBAL\Types\Enum16Type;
use ClickHouse\DBAL\Types\Enum8Type;
use ClickHouse\DBAL\Types\Int128Type;
use ClickHouse\DBAL\Types\JsonType;
use ClickHouse\DBAL\Types\MultiPolygonType;
use ClickHouse\DBAL\Types\PointType;
use ClickHouse\DBAL\Types\PolygonType;
use ClickHouse\DBAL\Types\RingType;
use ClickHouse\DBAL\Types\StringType;
use ClickHouse\DBAL\Types\Time64Type;
use ClickHouse\DBAL\Types\TimeType;
use ClickHouse\DBAL\Types\UInt128Type;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Stringable;

final class ExtendedAndGeometryTypesTest extends TypeTestCase
{
    public function test_string_bool_decimal_and_base_temporal_types(): void
    {
        $ch = self::clickHousePlatform();

        $string = new StringType;
        self::assertSame('String', $string->getSQLDeclaration(['length' => 50, 'fixed' => true], $ch));
        self::assertSame([], $string->getMappedDatabaseTypes($ch));
        self::assertSame('hello', $string->convertToDatabaseValue('hello', $ch));
        $stringable = new class implements Stringable
        {
            public function __toString(): string
            {
                return 'from-stringable';
            }
        };
        self::assertSame('from-stringable', $string->convertToPHPValue($stringable, $ch));
        self::assertNull($string->convertToPHPValue(null, $ch));
        self::assertConversionFails(static fn () => $string->convertToDatabaseValue(123, $ch));

        $bool = new BoolType;
        self::assertSame('Bool', $bool->getSQLDeclaration([], $ch));
        self::assertSame(ParameterType::BOOLEAN, $bool->getBindingType());
        self::assertSame([], $bool->getMappedDatabaseTypes($ch));
        self::assertTrue($bool->convertToPHPValue(1, $ch));
        self::assertFalse($bool->convertToPHPValue('false', $ch));
        self::assertTrue($bool->convertToDatabaseValue('1', $ch));
        self::assertNull($bool->convertToDatabaseValue(null, $ch));
        self::assertConversionFails(static fn () => $bool->convertToDatabaseValue('maybe', $ch));

        $decimal = new DecimalType;
        self::assertSame('Decimal(10, 0)', $decimal->getSQLDeclaration([], $ch));
        self::assertSame('Decimal(18, 4)', $decimal->getSQLDeclaration(['precision' => 18, 'scale' => 4], $ch));
        self::assertSame('123.45', $decimal->convertToDatabaseValue(' 123.45 ', $ch));
        self::assertSame('42', $decimal->convertToPHPValue(42, $ch));
        self::assertConversionFails(static fn () => $decimal->convertToDatabaseValue(NAN, $ch));
        self::assertConversionFails(static fn () => $decimal->convertToDatabaseValue('not-a-decimal', $ch));

        $date = new DateType;
        self::assertSame('Date', $date->getSQLDeclaration([], $ch));
        self::assertSame('2026-07-04', $date->convertToDatabaseValue(new DateTimeImmutable('2026-07-04'), $ch));
        $parsedDate = $date->convertToPHPValue('2026-07-04', $ch);
        self::assertInstanceOf(DateTimeImmutable::class, $parsedDate);
        self::assertSame('2026-07-04', $parsedDate->format('Y-m-d'));

        $dateTime = new DateTimeType;
        self::assertSame('DateTime', $dateTime->getSQLDeclaration([], $ch));
        self::assertSame("DateTime('UTC')", $dateTime->getSQLDeclaration(['timezone' => 'UTC'], $ch));
        $parsedDt = $dateTime->convertToPHPValue(1700000000, $ch);
        self::assertInstanceOf(DateTimeImmutable::class, $parsedDt);
        self::assertSame(1700000000, $parsedDt->getTimestamp());

        $time = new TimeType;
        self::assertSame('Time', $time->getSQLDeclaration([], $ch));
        $parsedTime = $time->convertToPHPValue(3661, $ch);
        self::assertInstanceOf(DateTimeImmutable::class, $parsedTime);
        self::assertSame('01:01:01', $parsedTime->format('H:i:s'));
    }

    public function test_int128_and_uint128_bounds_and_conversions(): void
    {
        $ch = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        $i128 = new Int128Type;
        self::assertSame('Int128', $i128->getSQLDeclaration([], $ch));
        self::assertSame(['int128'], $i128->getMappedDatabaseTypes($ch));
        self::assertSame([], $i128->getMappedDatabaseTypes($other));
        self::assertSame(ParameterType::STRING, $i128->getBindingType());
        self::assertSame('-170141183460469231731687303715884105728', $i128->convertToDatabaseValue('-170141183460469231731687303715884105728', $ch));
        self::assertSame('170141183460469231731687303715884105727', $i128->convertToPHPValue('+00170141183460469231731687303715884105727', $ch));
        self::assertSame('0', $i128->convertToDatabaseValue('-000', $ch));
        self::assertSame('-42', $i128->convertToDatabaseValue(-42, $ch));
        self::assertNull($i128->convertToDatabaseValue(null, $ch));
        self::assertConversionFails(static fn () => $i128->convertToDatabaseValue('170141183460469231731687303715884105728', $ch));
        self::assertConversionFails(static fn () => $i128->convertToDatabaseValue('-170141183460469231731687303715884105729', $ch));
        self::assertConversionFails(static fn () => $i128->convertToDatabaseValue('abc', $ch));

        $u128 = new UInt128Type;
        self::assertSame('UInt128', $u128->getSQLDeclaration([], $ch));
        self::assertSame(['uint128'], $u128->getMappedDatabaseTypes($ch));
        self::assertSame([], $u128->getMappedDatabaseTypes($other));
        self::assertSame('340282366920938463463374607431768211455', $u128->convertToDatabaseValue('340282366920938463463374607431768211455', $ch));
        self::assertSame('0', $u128->convertToPHPValue('0000', $ch));
        self::assertConversionFails(static fn () => $u128->convertToDatabaseValue(-1, $ch));
        self::assertConversionFails(static fn () => $u128->convertToDatabaseValue('340282366920938463463374607431768211456', $ch));
    }

    public function test_fixed_decimal_types_and_time64(): void
    {
        $ch = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        $d32 = new Decimal32Type;
        self::assertSame('Decimal32(4)', $d32->getSQLDeclaration(['scale' => 4], $ch));
        self::assertSame(['decimal32'], $d32->getMappedDatabaseTypes($ch));
        self::assertSame([], $d32->getMappedDatabaseTypes($other));
        self::assertSame('12.3456', $d32->convertToDatabaseValue('12.3456', $ch));

        $d64 = new Decimal64Type;
        self::assertSame('Decimal64(6)', $d64->getSQLDeclaration(['scale' => 6], $ch));
        self::assertSame(['decimal64'], $d64->getMappedDatabaseTypes($ch));

        $d128 = new Decimal128Type;
        self::assertSame('Decimal128(10)', $d128->getSQLDeclaration(['scale' => 10], $ch));
        self::assertSame(['decimal128'], $d128->getMappedDatabaseTypes($ch));

        $t64 = new Time64Type;
        self::assertSame('Time64(3)', $t64->getSQLDeclaration([], $ch));
        self::assertSame('Time64(6)', $t64->getSQLDeclaration(['precision' => 6], $ch));
        self::assertSame(['time64'], $t64->getMappedDatabaseTypes($ch));
        self::assertSame([], $t64->getMappedDatabaseTypes($other));
        self::assertSame('12:34:56.789000', $t64->convertToDatabaseValue(new DateTimeImmutable('2026-07-04 12:34:56.789000'), $ch));
        self::assertSame(45296789, $t64->convertToPHPValue(45296789, $ch));
        self::assertNull($t64->convertToPHPValue(null, $ch));
        self::assertConversionFails(static fn () => $t64->convertToDatabaseValue([], $ch));

        $this->expectException(InvalidArgumentException::class);
        $d32->getSQLDeclaration(['scale' => 10], $ch);
    }

    public function test_enum8_enum16_and_native_json(): void
    {
        $ch = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        $e8 = new Enum8Type;
        self::assertSame("Enum8('draft' = 1, 'published' = 2)", $e8->getSQLDeclaration(['values' => ['draft', 'published']], $ch));
        self::assertSame("Enum8('err' = -1, 'ok' = 10)", $e8->getSQLDeclaration(['values' => ['err' => -1, 'ok' => 10]], $ch));
        self::assertSame(['enum8'], $e8->getMappedDatabaseTypes($ch));
        self::assertSame([], $e8->getMappedDatabaseTypes($other));
        self::assertSame('ok', $e8->convertToDatabaseValue('ok', $ch));
        self::assertSame('ok', $e8->convertToPHPValue('ok', $ch));
        self::assertConversionFails(static fn () => $e8->convertToDatabaseValue(1, $ch));

        $e16 = new Enum16Type;
        self::assertSame("Enum16('x' = 1000, 'y' = 2000)", $e16->getSQLDeclaration(['values' => ['x' => 1000, 'y' => 2000]], $ch));
        self::assertSame(['enum16'], $e16->getMappedDatabaseTypes($ch));

        $json = new JsonType;
        self::assertSame('JSON', $json->getSQLDeclaration([], $ch));
        self::assertSame(['json'], $json->getMappedDatabaseTypes($ch));
        self::assertSame([], $json->getMappedDatabaseTypes($other));
        self::assertSame('toJSONString(payload)', $json->convertToPHPValueSQL('payload', $ch));
        self::assertSame('payload', $json->convertToPHPValueSQL('payload', $other));
        self::assertSame('{"k":"v","u":"café"}', $json->convertToDatabaseValue(['k' => 'v', 'u' => 'café'], $ch));
        self::assertSame(['k' => 'v'], $json->convertToPHPValue('{"k":"v"}', $ch));
        self::assertSame(['k' => 'v'], $json->convertToPHPValue(['k' => 'v'], $ch));
        self::assertNull($json->convertToPHPValue('', $ch));
        self::assertConversionFails(static fn () => $json->convertToPHPValue('{invalid', $ch));

        $this->expectException(InvalidArgumentException::class);
        $e8->getSQLDeclaration(['values' => ['too_high' => 200]], $ch);
    }

    public function test_geometry_types_declarations_sql_conversions_and_validation(): void
    {
        $ch = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        $point = new PointType;
        self::assertSame('Point', $point->getSQLDeclaration([], $ch));
        self::assertSame(['point'], $point->getMappedDatabaseTypes($ch));
        self::assertSame([], $point->getMappedDatabaseTypes($other));
        self::assertSame("JSONExtract(?, 'Point')", $point->convertToDatabaseValueSQL('?', $ch));
        self::assertSame('?', $point->convertToDatabaseValueSQL('?', $other));
        self::assertSame('[1.5,2.5]', $point->convertToDatabaseValue([1.5, 2.5], $ch));
        self::assertSame([1.0, 2.5], $point->convertToPHPValue([1, 2.5], $ch));
        self::assertSame([1.5, 2.5], $point->convertToPHPValue('[1.5, 2.5]', $ch));
        self::assertNull($point->convertToDatabaseValue(null, $ch));
        self::assertConversionFails(static fn () => $point->convertToDatabaseValue([1.0], $ch));
        self::assertConversionFails(static fn () => $point->convertToDatabaseValue([NAN, 1.0], $ch));

        $ring = new RingType;
        self::assertSame('Ring', $ring->getSQLDeclaration([], $ch));
        self::assertSame(['ring'], $ring->getMappedDatabaseTypes($ch));
        self::assertSame("JSONExtract(?, 'Ring')", $ring->convertToDatabaseValueSQL('?', $ch));
        self::assertSame([[0.0, 0.0], [1.0, 1.0]], $ring->convertToPHPValue([[0, 0], [1, 1]], $ch));

        $polygon = new PolygonType;
        self::assertSame('Polygon', $polygon->getSQLDeclaration([], $ch));
        self::assertSame(['polygon'], $polygon->getMappedDatabaseTypes($ch));
        self::assertSame("JSONExtract(?, 'Polygon')", $polygon->convertToDatabaseValueSQL('?', $ch));
        self::assertSame([[[0.0, 0.0], [1.0, 0.0], [1.0, 1.0], [0.0, 0.0]]], $polygon->convertToPHPValue('[[[0,0],[1,0],[1,1],[0,0]]]', $ch));

        $multiPolygon = new MultiPolygonType;
        self::assertSame('MultiPolygon', $multiPolygon->getSQLDeclaration([], $ch));
        self::assertSame(['multipolygon'], $multiPolygon->getMappedDatabaseTypes($ch));
        self::assertSame("JSONExtract(?, 'MultiPolygon')", $multiPolygon->convertToDatabaseValueSQL('?', $ch));
        self::assertSame(
            [[[[0.0, 0.0], [1.0, 0.0], [1.0, 1.0], [0.0, 0.0]]]],
            $multiPolygon->convertToPHPValue([[[[0, 0], [1, 0], [1, 1], [0, 0]]]], $ch),
        );
    }
}
