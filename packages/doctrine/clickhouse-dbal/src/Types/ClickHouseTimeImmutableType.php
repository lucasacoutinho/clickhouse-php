<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\TimeImmutableType;

use function is_int;

final class ClickHouseTimeImmutableType extends TimeImmutableType
{
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTimeImmutable
    {
        if (is_int($value)) {
            return (new DateTimeImmutable('@0'))->setTimestamp($value);
        }

        return parent::convertToPHPValue($value, $platform);
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['time'] : [];
    }
}
