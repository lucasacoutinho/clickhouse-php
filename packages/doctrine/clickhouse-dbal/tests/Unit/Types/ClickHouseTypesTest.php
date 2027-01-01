<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Types;

use ClickHouse\DBAL\Types\ArrayType;
use ClickHouse\DBAL\Types\BoolType;
use ClickHouse\DBAL\Types\ClickHouseDateTimeImmutableType;
use ClickHouse\DBAL\Types\ClickHouseDateTimeType;
use ClickHouse\DBAL\Types\ClickHouseDateTimeTzImmutableType;
use ClickHouse\DBAL\Types\ClickHouseDateTimeTzType;
use ClickHouse\DBAL\Types\ClickHouseTimeImmutableType;
use ClickHouse\DBAL\Types\ClickHouseTimeType;
use ClickHouse\DBAL\Types\ClickHouseTypes;
use ClickHouse\DBAL\Types\Date32Type;
use ClickHouse\DBAL\Types\DateTime64Type;
use ClickHouse\DBAL\Types\DateTimeType;
use ClickHouse\DBAL\Types\DateType;
use ClickHouse\DBAL\Types\Decimal128Type;
use ClickHouse\DBAL\Types\Decimal32Type;
use ClickHouse\DBAL\Types\Decimal64Type;
use ClickHouse\DBAL\Types\DecimalType;
use ClickHouse\DBAL\Types\Enum16Type;
use ClickHouse\DBAL\Types\Enum8Type;
use ClickHouse\DBAL\Types\FixedStringType;
use ClickHouse\DBAL\Types\Float32Type;
use ClickHouse\DBAL\Types\Float64Type;
use ClickHouse\DBAL\Types\Int128Type;
use ClickHouse\DBAL\Types\Int16Type;
use ClickHouse\DBAL\Types\Int32Type;
use ClickHouse\DBAL\Types\Int64Type;
use ClickHouse\DBAL\Types\Int8Type;
use ClickHouse\DBAL\Types\IPv4Type;
use ClickHouse\DBAL\Types\IPv6Type;
use ClickHouse\DBAL\Types\JsonType;
use ClickHouse\DBAL\Types\LowCardinalityType;
use ClickHouse\DBAL\Types\MapType;
use ClickHouse\DBAL\Types\MultiPolygonType;
use ClickHouse\DBAL\Types\PointType;
use ClickHouse\DBAL\Types\PolygonType;
use ClickHouse\DBAL\Types\RingType;
use ClickHouse\DBAL\Types\StringType;
use ClickHouse\DBAL\Types\Time64Type;
use ClickHouse\DBAL\Types\TimeType;
use ClickHouse\DBAL\Types\TupleType;
use ClickHouse\DBAL\Types\UInt128Type;
use ClickHouse\DBAL\Types\UInt16Type;
use ClickHouse\DBAL\Types\UInt32Type;
use ClickHouse\DBAL\Types\UInt64Type;
use ClickHouse\DBAL\Types\UInt8Type;
use ClickHouse\DBAL\Types\UuidType;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use Doctrine\DBAL\Types\DateTimeType as DbalDateTimeType;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;
use Doctrine\DBAL\Types\DateTimeTzType;
use Doctrine\DBAL\Types\TimeImmutableType;
use Doctrine\DBAL\Types\TimeType as DbalTimeType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;

final class ClickHouseTypesTest extends TypeTestCase
{
    public function test_constants(): void
    {
        self::assertSame('clickhouse_int8', ClickHouseTypes::INT8);
        self::assertSame('clickhouse_int16', ClickHouseTypes::INT16);
        self::assertSame('clickhouse_int32', ClickHouseTypes::INT32);
        self::assertSame('clickhouse_int64', ClickHouseTypes::INT64);
        self::assertSame('clickhouse_int128', ClickHouseTypes::INT128);
        self::assertSame('clickhouse_uint8', ClickHouseTypes::UINT8);
        self::assertSame('clickhouse_uint16', ClickHouseTypes::UINT16);
        self::assertSame('clickhouse_uint32', ClickHouseTypes::UINT32);
        self::assertSame('clickhouse_uint64', ClickHouseTypes::UINT64);
        self::assertSame('clickhouse_uint128', ClickHouseTypes::UINT128);
        self::assertSame('clickhouse_float32', ClickHouseTypes::FLOAT32);
        self::assertSame('clickhouse_float64', ClickHouseTypes::FLOAT64);
        self::assertSame('clickhouse_bool', ClickHouseTypes::BOOL);
        self::assertSame('clickhouse_decimal', ClickHouseTypes::DECIMAL);
        self::assertSame('clickhouse_decimal32', ClickHouseTypes::DECIMAL32);
        self::assertSame('clickhouse_decimal64', ClickHouseTypes::DECIMAL64);
        self::assertSame('clickhouse_decimal128', ClickHouseTypes::DECIMAL128);
        self::assertSame('clickhouse_date', ClickHouseTypes::DATE);
        self::assertSame('clickhouse_date32', ClickHouseTypes::DATE32);
        self::assertSame('clickhouse_datetime', ClickHouseTypes::DATETIME);
        self::assertSame('clickhouse_datetime64', ClickHouseTypes::DATETIME64);
        self::assertSame('clickhouse_time', ClickHouseTypes::TIME);
        self::assertSame('clickhouse_time64', ClickHouseTypes::TIME64);
        self::assertSame('clickhouse_enum8', ClickHouseTypes::ENUM8);
        self::assertSame('clickhouse_enum16', ClickHouseTypes::ENUM16);
        self::assertSame('clickhouse_uuid', ClickHouseTypes::UUID);
        self::assertSame('clickhouse_ipv4', ClickHouseTypes::IPV4);
        self::assertSame('clickhouse_ipv6', ClickHouseTypes::IPV6);
        self::assertSame('clickhouse_string', ClickHouseTypes::STRING);
        self::assertSame('clickhouse_fixed_string', ClickHouseTypes::FIXED_STRING);
        self::assertSame('clickhouse_low_cardinality', ClickHouseTypes::LOW_CARDINALITY);
        self::assertSame('clickhouse_json', ClickHouseTypes::JSON);
        self::assertSame('clickhouse_array', ClickHouseTypes::ARRAY);
        self::assertSame('clickhouse_map', ClickHouseTypes::MAP);
        self::assertSame('clickhouse_tuple', ClickHouseTypes::TUPLE);
        self::assertSame('clickhouse_point', ClickHouseTypes::POINT);
        self::assertSame('clickhouse_ring', ClickHouseTypes::RING);
        self::assertSame('clickhouse_polygon', ClickHouseTypes::POLYGON);
        self::assertSame('clickhouse_multipolygon', ClickHouseTypes::MULTI_POLYGON);
    }

    public function test_all_returns_every_type(): void
    {
        $all = ClickHouseTypes::all();

        self::assertCount(39, $all);
        self::assertSame(
            [
                ClickHouseTypes::INT8 => Int8Type::class,
                ClickHouseTypes::INT16 => Int16Type::class,
                ClickHouseTypes::INT32 => Int32Type::class,
                ClickHouseTypes::INT64 => Int64Type::class,
                ClickHouseTypes::INT128 => Int128Type::class,
                ClickHouseTypes::UINT8 => UInt8Type::class,
                ClickHouseTypes::UINT16 => UInt16Type::class,
                ClickHouseTypes::UINT32 => UInt32Type::class,
                ClickHouseTypes::UINT64 => UInt64Type::class,
                ClickHouseTypes::UINT128 => UInt128Type::class,
                ClickHouseTypes::FLOAT32 => Float32Type::class,
                ClickHouseTypes::FLOAT64 => Float64Type::class,
                ClickHouseTypes::BOOL => BoolType::class,
                ClickHouseTypes::DECIMAL => DecimalType::class,
                ClickHouseTypes::DECIMAL32 => Decimal32Type::class,
                ClickHouseTypes::DECIMAL64 => Decimal64Type::class,
                ClickHouseTypes::DECIMAL128 => Decimal128Type::class,
                ClickHouseTypes::DATE => DateType::class,
                ClickHouseTypes::DATE32 => Date32Type::class,
                ClickHouseTypes::DATETIME => DateTimeType::class,
                ClickHouseTypes::DATETIME64 => DateTime64Type::class,
                ClickHouseTypes::TIME => TimeType::class,
                ClickHouseTypes::TIME64 => Time64Type::class,
                ClickHouseTypes::ENUM8 => Enum8Type::class,
                ClickHouseTypes::ENUM16 => Enum16Type::class,
                ClickHouseTypes::UUID => UuidType::class,
                ClickHouseTypes::IPV4 => IPv4Type::class,
                ClickHouseTypes::IPV6 => IPv6Type::class,
                ClickHouseTypes::STRING => StringType::class,
                ClickHouseTypes::FIXED_STRING => FixedStringType::class,
                ClickHouseTypes::LOW_CARDINALITY => LowCardinalityType::class,
                ClickHouseTypes::JSON => JsonType::class,
                ClickHouseTypes::ARRAY => ArrayType::class,
                ClickHouseTypes::MAP => MapType::class,
                ClickHouseTypes::TUPLE => TupleType::class,
                ClickHouseTypes::POINT => PointType::class,
                ClickHouseTypes::RING => RingType::class,
                ClickHouseTypes::POLYGON => PolygonType::class,
                ClickHouseTypes::MULTI_POLYGON => MultiPolygonType::class,
            ],
            $all,
        );

        foreach ($all as $class) {
            self::assertTrue(is_subclass_of($class, Type::class));
        }
    }

    public function test_create_type_registry_overrides_temporal_types_by_default(): void
    {
        $registry = ClickHouseTypes::createTypeRegistry();

        foreach (ClickHouseTypes::all() as $name => $class) {
            self::assertTrue($registry->has($name));
            self::assertInstanceOf($class, $registry->get($name));
        }

        self::assertInstanceOf(ClickHouseDateTimeImmutableType::class, $registry->get(Types::DATETIME_IMMUTABLE));
        self::assertInstanceOf(ClickHouseDateTimeType::class, $registry->get(Types::DATETIME_MUTABLE));
        self::assertInstanceOf(ClickHouseDateTimeTzImmutableType::class, $registry->get(Types::DATETIMETZ_IMMUTABLE));
        self::assertInstanceOf(ClickHouseDateTimeTzType::class, $registry->get(Types::DATETIMETZ_MUTABLE));
        self::assertInstanceOf(ClickHouseTimeImmutableType::class, $registry->get(Types::TIME_IMMUTABLE));
        self::assertInstanceOf(ClickHouseTimeType::class, $registry->get(Types::TIME_MUTABLE));
    }

    public function test_create_type_registry_can_preserve_temporal_types(): void
    {
        $registry = ClickHouseTypes::createTypeRegistry(false);

        foreach (ClickHouseTypes::all() as $name => $class) {
            self::assertInstanceOf($class, $registry->get($name));
        }

        self::assertInstanceOf(DateTimeImmutableType::class, $registry->get(Types::DATETIME_IMMUTABLE));
        self::assertNotInstanceOf(ClickHouseDateTimeImmutableType::class, $registry->get(Types::DATETIME_IMMUTABLE));
        self::assertInstanceOf(DbalDateTimeType::class, $registry->get(Types::DATETIME_MUTABLE));
        self::assertNotInstanceOf(ClickHouseDateTimeType::class, $registry->get(Types::DATETIME_MUTABLE));
        self::assertInstanceOf(DateTimeTzImmutableType::class, $registry->get(Types::DATETIMETZ_IMMUTABLE));
        self::assertNotInstanceOf(ClickHouseDateTimeTzImmutableType::class, $registry->get(Types::DATETIMETZ_IMMUTABLE));
        self::assertInstanceOf(DateTimeTzType::class, $registry->get(Types::DATETIMETZ_MUTABLE));
        self::assertNotInstanceOf(ClickHouseDateTimeTzType::class, $registry->get(Types::DATETIMETZ_MUTABLE));
        self::assertInstanceOf(TimeImmutableType::class, $registry->get(Types::TIME_IMMUTABLE));
        self::assertNotInstanceOf(ClickHouseTimeImmutableType::class, $registry->get(Types::TIME_IMMUTABLE));
        self::assertInstanceOf(DbalTimeType::class, $registry->get(Types::TIME_MUTABLE));
        self::assertNotInstanceOf(ClickHouseTimeType::class, $registry->get(Types::TIME_MUTABLE));
    }

    public function test_register_on_configuration_uses_type_provider(): void
    {
        if (! method_exists(Configuration::class, 'setTypeProvider')) {
            self::markTestSkipped('DBAL 4.6 type providers are not available.');
        }

        $configuration = new Configuration;
        ClickHouseTypes::register($configuration);
        $provider = $configuration->getTypeProvider();

        foreach (ClickHouseTypes::all() as $name => $class) {
            self::assertTrue($provider->has($name));
            self::assertInstanceOf($class, $provider->get($name));
        }

        self::assertInstanceOf(ClickHouseDateTimeImmutableType::class, $provider->get(Types::DATETIME_IMMUTABLE));
        self::assertInstanceOf(ClickHouseDateTimeType::class, $provider->get(Types::DATETIME_MUTABLE));
        self::assertInstanceOf(ClickHouseDateTimeTzImmutableType::class, $provider->get(Types::DATETIMETZ_IMMUTABLE));
        self::assertInstanceOf(ClickHouseDateTimeTzType::class, $provider->get(Types::DATETIMETZ_MUTABLE));
        self::assertInstanceOf(ClickHouseTimeImmutableType::class, $provider->get(Types::TIME_IMMUTABLE));
        self::assertInstanceOf(ClickHouseTimeType::class, $provider->get(Types::TIME_MUTABLE));
    }

    public function test_register_on_configuration_can_preserve_temporal_types(): void
    {
        if (! method_exists(Configuration::class, 'setTypeProvider')) {
            self::markTestSkipped('DBAL 4.6 type providers are not available.');
        }

        $configuration = new Configuration;
        ClickHouseTypes::register($configuration, false);
        $provider = $configuration->getTypeProvider();

        self::assertSame(Int8Type::class, $provider->get(ClickHouseTypes::INT8)::class);
        self::assertInstanceOf(DateTimeImmutableType::class, $provider->get(Types::DATETIME_IMMUTABLE));
        self::assertNotInstanceOf(ClickHouseDateTimeImmutableType::class, $provider->get(Types::DATETIME_IMMUTABLE));
        self::assertInstanceOf(TimeImmutableType::class, $provider->get(Types::TIME_IMMUTABLE));
        self::assertNotInstanceOf(ClickHouseTimeImmutableType::class, $provider->get(Types::TIME_IMMUTABLE));
    }

    public function test_register_without_configuration_uses_global_registry(): void
    {
        ClickHouseTypes::register();
        ClickHouseTypes::register();

        $registry = Type::getTypeRegistry();

        foreach (ClickHouseTypes::all() as $name => $class) {
            self::assertTrue($registry->has($name));
            self::assertInstanceOf($class, $registry->get($name));
        }

        self::assertInstanceOf(ClickHouseDateTimeImmutableType::class, $registry->get(Types::DATETIME_IMMUTABLE));
        self::assertInstanceOf(ClickHouseDateTimeType::class, $registry->get(Types::DATETIME_MUTABLE));
        self::assertInstanceOf(ClickHouseTimeImmutableType::class, $registry->get(Types::TIME_IMMUTABLE));
        self::assertInstanceOf(ClickHouseTimeType::class, $registry->get(Types::TIME_MUTABLE));
    }
}
