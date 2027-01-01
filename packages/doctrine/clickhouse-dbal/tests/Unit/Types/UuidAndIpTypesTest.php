<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Types;

use ClickHouse\DBAL\Types\IPv4Type;
use ClickHouse\DBAL\Types\IPv6Type;
use ClickHouse\DBAL\Types\UuidType;
use Doctrine\DBAL\Types\Type;

final class UuidAndIpTypesTest extends TypeTestCase
{
    public function test_uuid_type(): void
    {
        $type = new UuidType;
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();
        $uuid = '550e8400-e29b-41d4-a716-446655440000';

        self::assertSame('UUID', $type->getSQLDeclaration([], $clickHouse));
        self::assertSame(['uuid'], $type->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $type->getMappedDatabaseTypes($other));
        self::assertNull($type->convertToDatabaseValue(null, $clickHouse));
        self::assertNull($type->convertToPHPValue(null, $clickHouse));
        self::assertSame($uuid, $type->convertToDatabaseValue($uuid, $clickHouse));
        self::assertSame($uuid, $type->convertToPHPValue($uuid, $clickHouse));
        self::assertSame(strtoupper($uuid), $type->convertToPHPValue(strtoupper($uuid), $clickHouse));

        self::assertConversionFails(static fn () => $type->convertToDatabaseValue('not-a-uuid', $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue('550e8400e29b41d4a716446655440000', $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToDatabaseValue(123, $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToPHPValue('550e8400-e29b-41d4-a716-44665544000g', $clickHouse));
    }

    public function test_ipv4_type(): void
    {
        $this->assertIpType(
            new IPv4Type,
            'IPv4',
            'ipv4',
            '192.168.0.1',
            ['::1', '999.1.1.1', '192.168.0'],
        );
    }

    public function test_ipv6_type(): void
    {
        $this->assertIpType(
            new IPv6Type,
            'IPv6',
            'ipv6',
            '2001:db8::1',
            ['192.168.0.1', '::gggg', '2001:db8::1::2'],
        );
    }

    /**
     * @param  list<string>  $invalid
     */
    private function assertIpType(Type $type, string $sqlName, string $mappedName, string $valid, array $invalid): void
    {
        $clickHouse = self::clickHousePlatform();
        $other = self::nonClickHousePlatform();

        self::assertSame($sqlName, $type->getSQLDeclaration([], $clickHouse));
        self::assertSame([$mappedName], $type->getMappedDatabaseTypes($clickHouse));
        self::assertSame([], $type->getMappedDatabaseTypes($other));
        self::assertNull($type->convertToDatabaseValue(null, $clickHouse));
        self::assertNull($type->convertToPHPValue(null, $clickHouse));
        self::assertSame($valid, $type->convertToDatabaseValue($valid, $clickHouse));
        self::assertSame($valid, $type->convertToPHPValue($valid, $clickHouse));

        foreach ($invalid as $value) {
            self::assertConversionFails(static fn () => $type->convertToDatabaseValue($value, $clickHouse));
            self::assertConversionFails(static fn () => $type->convertToPHPValue($value, $clickHouse));
        }

        self::assertConversionFails(static fn () => $type->convertToDatabaseValue(123, $clickHouse));
        self::assertConversionFails(static fn () => $type->convertToPHPValue(123, $clickHouse));
    }
}
