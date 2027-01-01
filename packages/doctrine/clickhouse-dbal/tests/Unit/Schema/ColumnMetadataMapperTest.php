<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Schema;

use ClickHouse\DBAL\Platforms\ClickHousePlatform;
use ClickHouse\DBAL\Schema\ColumnMetadataMapper;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentDate;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\TypeRegistry;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;

final class ColumnMetadataMapperTest extends TestCase
{
    public function test_maps_click_house_column_metadata(): void
    {
        $platform = new ClickHousePlatform;
        $platform->setTypeProvider(new TypeRegistry);

        $col = ColumnMetadataMapper::mapColumn([
            'name' => 'amount',
            'type' => 'Nullable(Decimal(12, 2))',
            'default_kind' => 'DEFAULT',
            'default_expression' => '0.00',
            'comment' => 'Total price',
        ], $platform);

        self::assertSame('amount', $col->getName());
        self::assertSame(Types::DECIMAL, $col->getTypeName());
        self::assertFalse($col->getNotnull());
        self::assertSame(12, $col->getPrecision());
        self::assertSame(2, $col->getScale());
        self::assertSame(0.0, $col->getDefault());
        self::assertSame('Total price', $col->getComment());
    }

    public function test_maps_temporal_defaults_and_primary_key_order(): void
    {
        $platform = new ClickHousePlatform;
        $platform->setTypeProvider(new TypeRegistry);

        $ts = ColumnMetadataMapper::mapColumn([
            'name' => 'created_at',
            'type' => 'DateTime',
            'default_kind' => 'DEFAULT',
            'default_expression' => 'now()',
            'comment' => '',
        ], $platform);
        self::assertInstanceOf(CurrentTimestamp::class, $ts->getDefault());

        $d = ColumnMetadataMapper::mapColumn([
            'name' => 'day',
            'type' => 'Date',
            'default_kind' => 'DEFAULT',
            'default_expression' => 'today()',
            'comment' => '',
        ], $platform);
        self::assertInstanceOf(CurrentDate::class, $d->getDefault());

        self::assertSame(
            ['tenant_id', 'id'],
            ColumnMetadataMapper::parseKeyColumnNames(
                'tenant_id, `id`, toYYYYMM(created_at)',
                ['id' => true, 'tenant_id' => true, 'created_at' => true],
            ),
        );
    }
}
