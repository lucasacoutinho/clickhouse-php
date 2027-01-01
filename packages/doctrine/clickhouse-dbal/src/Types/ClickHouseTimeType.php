<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use DateTime;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\TimeType as DbalTimeType;

/** @psalm-suppress DeprecatedClass Kept to decode integer ClickHouse Time values for mutable DBAL types. */
final class ClickHouseTimeType extends DbalTimeType
{
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTime
    {
        if (is_int($value)) {
            return (new DateTime('@0'))->setTimestamp($value);
        }

        /** @psalm-suppress DeprecatedClass */
        return parent::convertToPHPValue($value, $platform);
    }
}
