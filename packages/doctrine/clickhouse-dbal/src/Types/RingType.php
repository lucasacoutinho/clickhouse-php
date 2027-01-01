<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

final class RingType extends Type
{
    /** @param array<string, mixed> $column */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'Ring';
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['ring'] : [];
    }

    public function convertToDatabaseValueSQL(string $sqlExpr, AbstractPlatform $platform): string
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform)
            ? sprintf("JSONExtract(%s, 'Ring')", $sqlExpr)
            : $sqlExpr;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        return GeometrySupport::encodeJson(GeometrySupport::normalizeRing($value), 'Ring');
    }

    /** @return list<array{0: float, 1: float}>|null */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?array
    {
        if ($value === null) {
            return null;
        }

        return GeometrySupport::normalizeRing(GeometrySupport::decodeJsonIfString($value, 'Ring'));
    }
}
