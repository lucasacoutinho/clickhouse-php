<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Support;

use ClickHouse\DBAL\Support\ClickHouseTypeParser;
use PHPUnit\Framework\TestCase;

final class ClickHouseTypeParserTest extends TestCase
{
    public function test_parses_nullable_and_low_cardinality_wrappers(): void
    {
        $parsed = ClickHouseTypeParser::parse('LowCardinality(Nullable(FixedString(16)))');

        self::assertSame('fixedstring', $parsed->baseType);
        self::assertTrue($parsed->lowCardinality);
        self::assertTrue($parsed->nullable);
        self::assertTrue($parsed->fixed);
        self::assertSame(16, $parsed->length);
    }

    public function test_parses_unsigned_integer_and_decimal_types(): void
    {
        $uint = ClickHouseTypeParser::parse('UInt64');
        self::assertSame('uint64', $uint->baseType);
        self::assertTrue($uint->unsigned);
        self::assertFalse($uint->nullable);

        $decimal = ClickHouseTypeParser::parse('Nullable(Decimal(12, 4))');
        self::assertSame('decimal', $decimal->baseType);
        self::assertTrue($decimal->nullable);
        self::assertSame(12, $decimal->precision);
        self::assertSame(4, $decimal->scale);

        $dec64 = ClickHouseTypeParser::parse('Decimal64(6)');
        self::assertSame('decimal64', $dec64->baseType);
        self::assertSame(18, $dec64->precision);
        self::assertSame(6, $dec64->scale);
    }

    public function test_parses_temporal_and_enum_types(): void
    {
        $dt64 = ClickHouseTypeParser::parse("DateTime64(3, 'UTC')");
        self::assertSame('datetime64', $dt64->baseType);
        self::assertSame(3, $dt64->precision);
        self::assertSame('UTC', $dt64->timezone);

        $enum = ClickHouseTypeParser::parse("Enum8('pending' = 1, 'it\\'s done' = 2)");
        self::assertSame('enum8', $enum->baseType);
        self::assertSame(['pending', "it's done"], $enum->enumValues);
    }

    public function test_parses_composite_types(): void
    {
        $array = ClickHouseTypeParser::parse('Array(Nullable(String))');
        self::assertSame('array', $array->baseType);
        self::assertSame('Nullable(String)', $array->elementType);
        self::assertTrue(ClickHouseTypeParser::isCompositeType('Array(Nullable(String))'));

        $map = ClickHouseTypeParser::parse('Map(String, Array(UInt64))');
        self::assertSame('map', $map->baseType);
        self::assertSame('String', $map->keyType);
        self::assertSame('Array(UInt64)', $map->valueType);

        $tuple = ClickHouseTypeParser::parse('Tuple(String, Map(String, Int32), Float64)');
        self::assertSame('tuple', $tuple->baseType);
        self::assertSame(['String', 'Map(String, Int32)', 'Float64'], $tuple->tupleElements);
    }
}
