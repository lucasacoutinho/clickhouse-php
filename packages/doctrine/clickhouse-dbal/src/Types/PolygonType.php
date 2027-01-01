<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

final class PolygonType extends Type
{
    /** @param array<string, mixed> $column */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'Polygon';
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['polygon'] : [];
    }

    public function convertToDatabaseValueSQL(string $sqlExpr, AbstractPlatform $platform): string
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform)
            ? sprintf("JSONExtract(%s, 'Polygon')", $sqlExpr)
            : $sqlExpr;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        return GeometrySupport::encodeJson(GeometrySupport::normalizePolygon($value), 'Polygon');
    }

    /** @return list<list<array{0: float, 1: float}>>|null */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?array
    {
        if ($value === null) {
            return null;
        }

        return GeometrySupport::normalizePolygon(GeometrySupport::decodeJsonIfString($value, 'Polygon'));
    }
}
