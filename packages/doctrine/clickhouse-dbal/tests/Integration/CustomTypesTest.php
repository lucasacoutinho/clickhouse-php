<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Integration;

use ClickHouse\DBAL\Support\ClickHouseValue;
use ClickHouse\DBAL\Types\ClickHouseTypes;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

final class CustomTypesTest extends IntegrationTestCase
{
    public function test_custom_types_round_trip_on_live_click_house(): void
    {
        $config = new Configuration;
        ClickHouseTypes::register($config);

        $conn = $this->connection([], $config);
        $tableName = $this->uniqueTableName('custom_types');

        try {
            $table = new Table($tableName);
            $table->addColumn('id', ClickHouseTypes::UINT64);
            $table->addColumn('u8', ClickHouseTypes::UINT8);
            $table->addColumn('i8', ClickHouseTypes::INT8);
            $table->addColumn('f32', ClickHouseTypes::FLOAT32);
            $table->addColumn('f64', ClickHouseTypes::FLOAT64);
            $table->addColumn('historical_day', ClickHouseTypes::DATE32);
            $table->addColumn('occurred_at', ClickHouseTypes::DATETIME64, ['precision' => 3]);
            $table->addColumn('created_at', Types::DATETIME_IMMUTABLE);
            $table->addColumn('request_id', ClickHouseTypes::UUID);
            $table->addColumn('client_ip', ClickHouseTypes::IPV4);
            $table->addColumn('client_ip6', ClickHouseTypes::IPV6);
            $table->addColumn('code', ClickHouseTypes::FIXED_STRING, ['length' => 8]);
            $table->addColumn('country', ClickHouseTypes::LOW_CARDINALITY);
            $table->addColumn('tags', ClickHouseTypes::ARRAY);
            $table->addColumn('attrs', ClickHouseTypes::MAP, ['platformOptions' => ['key_type' => 'String', 'value_type' => 'Int32']]);
            $table->addColumn('pair', ClickHouseTypes::TUPLE, ['platformOptions' => ['elements' => ['String', 'Int32']]]);
            $table->setPrimaryKey(['id']);

            $conn->createSchemaManager()->createTable($table);

            $hugeUint64 = '18446744073709551615';
            $uuid = '550e8400-e29b-41d4-a716-446655440000';
            $historical = new DateTimeImmutable('1950-06-15', new DateTimeZone('UTC'));
            $occurred = new DateTimeImmutable('2026-07-04 12:34:56.789', new DateTimeZone('UTC'));
            $created = new DateTimeImmutable('2026-07-04 12:34:56', new DateTimeZone('UTC'));

            $conn->executeStatement(
                sprintf(
                    "INSERT INTO `%s` VALUES (%s, 250, -42, 1.5, 3.14159, '%s', '%s', '%s', '%s', '192.0.2.1', '2001:db8::1', 'ABCD1234', 'BR', %s, %s, %s)",
                    $tableName,
                    $hugeUint64,
                    $conn->convertToDatabaseValue($historical, ClickHouseTypes::DATE32),
                    $conn->convertToDatabaseValue($occurred, ClickHouseTypes::DATETIME64),
                    $conn->convertToDatabaseValue($created, Types::DATETIME_IMMUTABLE),
                    $conn->convertToDatabaseValue($uuid, ClickHouseTypes::UUID),
                    ClickHouseValue::array(['alpha', 'beta']),
                    ClickHouseValue::map(['hits' => 7]),
                    ClickHouseValue::tuple('ok', 99),
                ),
            );

            $row = $conn->fetchAssociative("SELECT * FROM `{$tableName}`");
            self::assertIsArray($row);

            self::assertSame($hugeUint64, (string) $conn->convertToPHPValue($row['id'], ClickHouseTypes::UINT64));
            self::assertSame(250, $conn->convertToPHPValue($row['u8'], ClickHouseTypes::UINT8));
            self::assertSame(-42, $conn->convertToPHPValue($row['i8'], ClickHouseTypes::INT8));
            self::assertEqualsWithDelta(1.5, $conn->convertToPHPValue($row['f32'], ClickHouseTypes::FLOAT32), 0.0001);
            self::assertEqualsWithDelta(3.14159, $conn->convertToPHPValue($row['f64'], ClickHouseTypes::FLOAT64), 0.00001);

            $phpDate32 = $conn->convertToPHPValue($row['historical_day'], ClickHouseTypes::DATE32);
            self::assertInstanceOf(DateTimeImmutable::class, $phpDate32);
            self::assertSame('1950-06-15', $phpDate32->format('Y-m-d'));

            $phpDt64 = $conn->convertToPHPValue($row['occurred_at'], ClickHouseTypes::DATETIME64);
            self::assertInstanceOf(DateTimeImmutable::class, $phpDt64);
            self::assertSame('2026-07-04 12:34:56.789', substr($phpDt64->format('Y-m-d H:i:s.u'), 0, 23));

            // ClickHouse DateTime returns Unix int from pdo_clickhouse; ClickHouseDateTimeImmutableType handles it
            self::assertIsInt($row['created_at']);
            $phpCreated = $conn->convertToPHPValue($row['created_at'], Types::DATETIME_IMMUTABLE);
            self::assertInstanceOf(DateTimeImmutable::class, $phpCreated);
            self::assertSame($created->getTimestamp(), $phpCreated->getTimestamp());

            self::assertSame($uuid, $conn->convertToPHPValue($row['request_id'], ClickHouseTypes::UUID));
            self::assertSame('192.0.2.1', $conn->convertToPHPValue($row['client_ip'], ClickHouseTypes::IPV4));
            self::assertSame('2001:db8::1', $conn->convertToPHPValue($row['client_ip6'], ClickHouseTypes::IPV6));
            self::assertSame('ABCD1234', $conn->convertToPHPValue($row['code'], ClickHouseTypes::FIXED_STRING));
            self::assertSame('BR', $conn->convertToPHPValue($row['country'], ClickHouseTypes::LOW_CARDINALITY));
            self::assertSame(['alpha', 'beta'], $conn->convertToPHPValue($row['tags'], ClickHouseTypes::ARRAY));
            self::assertSame(['hits' => 7], $conn->convertToPHPValue($row['attrs'], ClickHouseTypes::MAP));
            self::assertSame(['ok', 99], $conn->convertToPHPValue($row['pair'], ClickHouseTypes::TUPLE));

            // Introspection with registered ClickHouseTypes resolves exact custom types
            $introspected = $conn->createSchemaManager()->introspectTableByUnquotedName($tableName);
            self::assertSame(ClickHouseTypes::UINT64, $introspected->getColumn('id')->getTypeName());
            self::assertSame(ClickHouseTypes::DATE32, $introspected->getColumn('historical_day')->getTypeName());
            self::assertSame(ClickHouseTypes::DATETIME64, $introspected->getColumn('occurred_at')->getTypeName());
            self::assertSame(ClickHouseTypes::UUID, $introspected->getColumn('request_id')->getTypeName());
            self::assertSame(ClickHouseTypes::IPV4, $introspected->getColumn('client_ip')->getTypeName());
            self::assertSame(ClickHouseTypes::IPV6, $introspected->getColumn('client_ip6')->getTypeName());
            self::assertSame(ClickHouseTypes::FIXED_STRING, $introspected->getColumn('code')->getTypeName());
            self::assertSame(ClickHouseTypes::ARRAY, $introspected->getColumn('tags')->getTypeName());
            self::assertSame(ClickHouseTypes::MAP, $introspected->getColumn('attrs')->getTypeName());
            self::assertSame(ClickHouseTypes::TUPLE, $introspected->getColumn('pair')->getTypeName());
        } finally {
            $conn->executeStatement("DROP TABLE IF EXISTS `{$tableName}`");
            $conn->close();
        }
    }

    public function test_extended_base_decimal_enum_json_and_geometry_types_round_trip_on_live_click_house(): void
    {
        $config = new Configuration;
        ClickHouseTypes::register($config);

        $conn = $this->connection([], $config);
        $tableName = $this->uniqueTableName('extended_types');

        try {
            $table = new Table($tableName);
            $table->addColumn('id', ClickHouseTypes::UINT64);
            $table->addColumn('label', ClickHouseTypes::STRING);
            $table->addColumn('active', ClickHouseTypes::BOOL);
            $table->addColumn('dec', ClickHouseTypes::DECIMAL, ['precision' => 14, 'scale' => 4]);
            $table->addColumn('d', ClickHouseTypes::DATE);
            $table->addColumn('dt', ClickHouseTypes::DATETIME);
            $table->addColumn('tm', ClickHouseTypes::TIME);
            $table->addColumn('i128', ClickHouseTypes::INT128);
            $table->addColumn('u128', ClickHouseTypes::UINT128);
            $table->addColumn('d32', ClickHouseTypes::DECIMAL32, ['scale' => 4]);
            $table->addColumn('d64', ClickHouseTypes::DECIMAL64, ['scale' => 6]);
            $table->addColumn('d128', ClickHouseTypes::DECIMAL128, ['scale' => 10]);
            $table->addColumn('t64', ClickHouseTypes::TIME64, ['precision' => 3]);
            $table->addColumn('e8', ClickHouseTypes::ENUM8, ['values' => ['draft', 'published']]);
            $table->addColumn('e16', ClickHouseTypes::ENUM16, ['values' => ['small' => 1000, 'large' => 2000]]);
            $table->addColumn('payload', ClickHouseTypes::JSON);
            $table->addColumn('pt', ClickHouseTypes::POINT);
            $table->addColumn('rg', ClickHouseTypes::RING);
            $table->addColumn('pg', ClickHouseTypes::POLYGON);
            $table->addColumn('mp', ClickHouseTypes::MULTI_POLYGON);
            $table->setPrimaryKey(['id']);

            $conn->createSchemaManager()->createTable($table);

            $date = new DateTimeImmutable('2026-07-04', new DateTimeZone('UTC'));
            $dateTime = new DateTimeImmutable('2026-07-04 12:34:56', new DateTimeZone('UTC'));
            $time = new DateTimeImmutable('1970-01-01 01:02:03', new DateTimeZone('UTC'));

            $conn->insert("`{$tableName}`", [
                'id' => 1,
                'label' => 'hello clickhouse',
                'active' => true,
                'dec' => '987654.3210',
                'd' => $date,
                'dt' => $dateTime,
                'tm' => $time,
                'i128' => '-170141183460469231731687303715884105728',
                'u128' => '340282366920938463463374607431768211455',
                'd32' => '123.4567',
                'd64' => '123456.789012',
                'd128' => '12345678901234567890.1234567890',
                't64' => '12:34:56.789',
                'e8' => 'published',
                'e16' => 'large',
                'payload' => ['source' => 'dbal', 'hits' => 42],
                'pt' => [1.5, 2.5],
                'rg' => [[0, 0], [1, 0], [1, 1], [0, 0]],
                'pg' => [[[0, 0], [2, 0], [2, 2], [0, 2], [0, 0]]],
                'mp' => [[[[0, 0], [1, 0], [1, 1], [0, 0]]]],
            ], [
                'id' => ClickHouseTypes::UINT64,
                'label' => ClickHouseTypes::STRING,
                'active' => ClickHouseTypes::BOOL,
                'dec' => ClickHouseTypes::DECIMAL,
                'd' => ClickHouseTypes::DATE,
                'dt' => ClickHouseTypes::DATETIME,
                'tm' => ClickHouseTypes::TIME,
                'i128' => ClickHouseTypes::INT128,
                'u128' => ClickHouseTypes::UINT128,
                'd32' => ClickHouseTypes::DECIMAL32,
                'd64' => ClickHouseTypes::DECIMAL64,
                'd128' => ClickHouseTypes::DECIMAL128,
                't64' => ClickHouseTypes::TIME64,
                'e8' => ClickHouseTypes::ENUM8,
                'e16' => ClickHouseTypes::ENUM16,
                'payload' => ClickHouseTypes::JSON,
                'pt' => ClickHouseTypes::POINT,
                'rg' => ClickHouseTypes::RING,
                'pg' => ClickHouseTypes::POLYGON,
                'mp' => ClickHouseTypes::MULTI_POLYGON,
            ]);

            $jsonType = $config->getTypeProvider()->get(ClickHouseTypes::JSON);
            $payloadExpr = $jsonType->convertToPHPValueSQL('payload', $conn->getDatabasePlatform());

            $row = $conn->fetchAssociative(
                "SELECT id, label, active, dec, d, dt, tm, i128, u128, d32, d64, d128, t64, e8, e16, {$payloadExpr} AS payload, pt, rg, pg, mp FROM `{$tableName}`"
            );
            self::assertIsArray($row);

            self::assertSame('hello clickhouse', $conn->convertToPHPValue($row['label'], ClickHouseTypes::STRING));
            self::assertTrue($conn->convertToPHPValue($row['active'], ClickHouseTypes::BOOL));
            self::assertSame('987654.3210', $conn->convertToPHPValue($row['dec'], ClickHouseTypes::DECIMAL));

            $phpDate = $conn->convertToPHPValue($row['d'], ClickHouseTypes::DATE);
            self::assertInstanceOf(DateTimeImmutable::class, $phpDate);
            self::assertSame('2026-07-04', $phpDate->format('Y-m-d'));

            $phpDateTime = $conn->convertToPHPValue($row['dt'], ClickHouseTypes::DATETIME);
            self::assertInstanceOf(DateTimeImmutable::class, $phpDateTime);
            self::assertSame($dateTime->getTimestamp(), $phpDateTime->getTimestamp());

            // Built-in mutable & tz DBAL overrides also decode integer DateTime and Time cleanly
            $mutableDt = $conn->convertToPHPValue($row['dt'], Types::DATETIME_MUTABLE);
            self::assertInstanceOf(DateTime::class, $mutableDt);
            self::assertSame($dateTime->getTimestamp(), $mutableDt->getTimestamp());

            $tzDt = $conn->convertToPHPValue($row['dt'], Types::DATETIMETZ_IMMUTABLE);
            self::assertInstanceOf(DateTimeImmutable::class, $tzDt);
            self::assertSame($dateTime->getTimestamp(), $tzDt->getTimestamp());

            $phpTime = $conn->convertToPHPValue($row['tm'], ClickHouseTypes::TIME);
            self::assertInstanceOf(DateTimeImmutable::class, $phpTime);
            self::assertSame('01:02:03', $phpTime->format('H:i:s'));

            $mutableTime = $conn->convertToPHPValue($row['tm'], Types::TIME_MUTABLE);
            self::assertInstanceOf(DateTime::class, $mutableTime);
            self::assertSame('01:02:03', $mutableTime->format('H:i:s'));

            self::assertSame('-170141183460469231731687303715884105728', $conn->convertToPHPValue($row['i128'], ClickHouseTypes::INT128));
            self::assertSame('340282366920938463463374607431768211455', $conn->convertToPHPValue($row['u128'], ClickHouseTypes::UINT128));
            self::assertSame('123.4567', $conn->convertToPHPValue($row['d32'], ClickHouseTypes::DECIMAL32));
            self::assertSame('123456.789012', $conn->convertToPHPValue($row['d64'], ClickHouseTypes::DECIMAL64));
            self::assertSame('12345678901234567890.1234567890', $conn->convertToPHPValue($row['d128'], ClickHouseTypes::DECIMAL128));
            self::assertSame(45296789, $conn->convertToPHPValue($row['t64'], ClickHouseTypes::TIME64));
            self::assertSame('published', $conn->convertToPHPValue($row['e8'], ClickHouseTypes::ENUM8));
            self::assertSame('large', $conn->convertToPHPValue($row['e16'], ClickHouseTypes::ENUM16));
            self::assertSame(['hits' => 42, 'source' => 'dbal'], $conn->convertToPHPValue($row['payload'], ClickHouseTypes::JSON));
            self::assertSame([1.5, 2.5], $conn->convertToPHPValue($row['pt'], ClickHouseTypes::POINT));
            self::assertSame([[0.0, 0.0], [1.0, 0.0], [1.0, 1.0], [0.0, 0.0]], $conn->convertToPHPValue($row['rg'], ClickHouseTypes::RING));
            self::assertSame([[[0.0, 0.0], [2.0, 0.0], [2.0, 2.0], [0.0, 2.0], [0.0, 0.0]]], $conn->convertToPHPValue($row['pg'], ClickHouseTypes::POLYGON));
            self::assertSame([[[[0.0, 0.0], [1.0, 0.0], [1.0, 1.0], [0.0, 0.0]]]], $conn->convertToPHPValue($row['mp'], ClickHouseTypes::MULTI_POLYGON));

            // Introspection resolves exact ClickHouse types
            $introspected = $conn->createSchemaManager()->introspectTableByUnquotedName($tableName);
            self::assertSame(ClickHouseTypes::INT128, $introspected->getColumn('i128')->getTypeName());
            self::assertSame(ClickHouseTypes::UINT128, $introspected->getColumn('u128')->getTypeName());
            // ClickHouse canonicalizes Decimal32/64/128 to Decimal(9/18/38, S) in system.columns
            self::assertSame(Types::DECIMAL, $introspected->getColumn('d32')->getTypeName());
            self::assertSame(9, $introspected->getColumn('d32')->getPrecision());
            self::assertSame(4, $introspected->getColumn('d32')->getScale());
            self::assertSame(Types::DECIMAL, $introspected->getColumn('d64')->getTypeName());
            self::assertSame(18, $introspected->getColumn('d64')->getPrecision());
            self::assertSame(6, $introspected->getColumn('d64')->getScale());
            self::assertSame(Types::DECIMAL, $introspected->getColumn('d128')->getTypeName());
            self::assertSame(38, $introspected->getColumn('d128')->getPrecision());
            self::assertSame(10, $introspected->getColumn('d128')->getScale());
            self::assertSame(ClickHouseTypes::TIME64, $introspected->getColumn('t64')->getTypeName());
            self::assertSame(ClickHouseTypes::ENUM8, $introspected->getColumn('e8')->getTypeName());
            self::assertSame(ClickHouseTypes::ENUM16, $introspected->getColumn('e16')->getTypeName());
            self::assertSame(ClickHouseTypes::JSON, $introspected->getColumn('payload')->getTypeName());
            self::assertSame(ClickHouseTypes::POINT, $introspected->getColumn('pt')->getTypeName());
            self::assertSame(ClickHouseTypes::RING, $introspected->getColumn('rg')->getTypeName());
            self::assertSame(ClickHouseTypes::POLYGON, $introspected->getColumn('pg')->getTypeName());
            self::assertSame(ClickHouseTypes::MULTI_POLYGON, $introspected->getColumn('mp')->getTypeName());
            // Base types preserve standard DBAL type names for ORM schema diff compatibility
            self::assertSame(Types::STRING, $introspected->getColumn('label')->getTypeName());
            self::assertSame(Types::BOOLEAN, $introspected->getColumn('active')->getTypeName());
        } finally {
            $conn->executeStatement("DROP TABLE IF EXISTS `{$tableName}`");
            $conn->close();
        }
    }
}
