<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\TypeRegistry;
use Doctrine\DBAL\Types\Types;

use function method_exists;

final class ClickHouseTypes
{
    public const INT8 = 'clickhouse_int8';

    public const INT16 = 'clickhouse_int16';

    public const INT32 = 'clickhouse_int32';

    public const INT64 = 'clickhouse_int64';

    public const INT128 = 'clickhouse_int128';

    public const UINT8 = 'clickhouse_uint8';

    public const UINT16 = 'clickhouse_uint16';

    public const UINT32 = 'clickhouse_uint32';

    public const UINT64 = 'clickhouse_uint64';

    public const UINT128 = 'clickhouse_uint128';

    public const FLOAT32 = 'clickhouse_float32';

    public const FLOAT64 = 'clickhouse_float64';

    public const BOOL = 'clickhouse_bool';

    public const DECIMAL = 'clickhouse_decimal';

    public const DECIMAL32 = 'clickhouse_decimal32';

    public const DECIMAL64 = 'clickhouse_decimal64';

    public const DECIMAL128 = 'clickhouse_decimal128';

    public const DATE = 'clickhouse_date';

    public const DATE32 = 'clickhouse_date32';

    public const DATETIME = 'clickhouse_datetime';

    public const DATETIME64 = 'clickhouse_datetime64';

    public const TIME = 'clickhouse_time';

    public const TIME64 = 'clickhouse_time64';

    public const ENUM8 = 'clickhouse_enum8';

    public const ENUM16 = 'clickhouse_enum16';

    public const UUID = 'clickhouse_uuid';

    public const IPV4 = 'clickhouse_ipv4';

    public const IPV6 = 'clickhouse_ipv6';

    public const STRING = 'clickhouse_string';

    public const FIXED_STRING = 'clickhouse_fixed_string';

    public const LOW_CARDINALITY = 'clickhouse_low_cardinality';

    public const JSON = 'clickhouse_json';

    public const ARRAY = 'clickhouse_array';

    public const MAP = 'clickhouse_map';

    public const TUPLE = 'clickhouse_tuple';

    public const POINT = 'clickhouse_point';

    public const RING = 'clickhouse_ring';

    public const POLYGON = 'clickhouse_polygon';

    public const MULTI_POLYGON = 'clickhouse_multipolygon';

    private function __construct() {}

    /** @return array<string, class-string<Type>> */
    public static function all(): array
    {
        return [
            self::INT8 => Int8Type::class,
            self::INT16 => Int16Type::class,
            self::INT32 => Int32Type::class,
            self::INT64 => Int64Type::class,
            self::INT128 => Int128Type::class,
            self::UINT8 => UInt8Type::class,
            self::UINT16 => UInt16Type::class,
            self::UINT32 => UInt32Type::class,
            self::UINT64 => UInt64Type::class,
            self::UINT128 => UInt128Type::class,
            self::FLOAT32 => Float32Type::class,
            self::FLOAT64 => Float64Type::class,
            self::BOOL => BoolType::class,
            self::DECIMAL => DecimalType::class,
            self::DECIMAL32 => Decimal32Type::class,
            self::DECIMAL64 => Decimal64Type::class,
            self::DECIMAL128 => Decimal128Type::class,
            self::DATE => DateType::class,
            self::DATE32 => Date32Type::class,
            self::DATETIME => DateTimeType::class,
            self::DATETIME64 => DateTime64Type::class,
            self::TIME => TimeType::class,
            self::TIME64 => Time64Type::class,
            self::ENUM8 => Enum8Type::class,
            self::ENUM16 => Enum16Type::class,
            self::UUID => UuidType::class,
            self::IPV4 => IPv4Type::class,
            self::IPV6 => IPv6Type::class,
            self::STRING => StringType::class,
            self::FIXED_STRING => FixedStringType::class,
            self::LOW_CARDINALITY => LowCardinalityType::class,
            self::JSON => JsonType::class,
            self::ARRAY => ArrayType::class,
            self::MAP => MapType::class,
            self::TUPLE => TupleType::class,
            self::POINT => PointType::class,
            self::RING => RingType::class,
            self::POLYGON => PolygonType::class,
            self::MULTI_POLYGON => MultiPolygonType::class,
        ];
    }

    public static function createTypeRegistry(bool $overrideDateTime = true): TypeRegistry
    {
        $types = self::all();

        if ($overrideDateTime) {
            $types[Types::DATETIME_IMMUTABLE] = ClickHouseDateTimeImmutableType::class;
            /** @psalm-suppress DeprecatedConstant */
            $types[Types::DATETIME_MUTABLE] = ClickHouseDateTimeType::class;
            $types[Types::DATETIMETZ_IMMUTABLE] = ClickHouseDateTimeTzImmutableType::class;
            /** @psalm-suppress DeprecatedConstant */
            $types[Types::DATETIMETZ_MUTABLE] = ClickHouseDateTimeTzType::class;
            $types[Types::TIME_IMMUTABLE] = ClickHouseTimeImmutableType::class;
            /** @psalm-suppress DeprecatedConstant */
            $types[Types::TIME_MUTABLE] = ClickHouseTimeType::class;
        }

        return new TypeRegistry($types);
    }

    public static function register(?Configuration $configuration = null, bool $overrideDateTime = true): void
    {
        $setTypeProvider = 'setTypeProvider';

        // @phpstan-ignore function.alreadyNarrowedType
        if ($configuration !== null && method_exists($configuration, $setTypeProvider)) {
            $configuration->$setTypeProvider(self::createTypeRegistry($overrideDateTime));

            return;
        }

        /** @psalm-suppress DeprecatedMethod */
        $registry = Type::getTypeRegistry();

        foreach (self::all() as $name => $typeClass) {
            if (! $registry->has($name)) {
                $registry->register($name, $typeClass);
            }
        }

        if ($overrideDateTime) {
            $registry->override(Types::DATETIME_IMMUTABLE, ClickHouseDateTimeImmutableType::class);
            /** @psalm-suppress DeprecatedConstant */
            $registry->override(Types::DATETIME_MUTABLE, ClickHouseDateTimeType::class);
            $registry->override(Types::DATETIMETZ_IMMUTABLE, ClickHouseDateTimeTzImmutableType::class);
            /** @psalm-suppress DeprecatedConstant */
            $registry->override(Types::DATETIMETZ_MUTABLE, ClickHouseDateTimeTzType::class);
            $registry->override(Types::TIME_IMMUTABLE, ClickHouseTimeImmutableType::class);
            /** @psalm-suppress DeprecatedConstant */
            $registry->override(Types::TIME_MUTABLE, ClickHouseTimeType::class);
        }
    }
}
