<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use DateTime;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeType as DbalDateTimeType;

/** @psalm-suppress DeprecatedClass Kept to decode integer ClickHouse DateTime values for mutable DBAL types. */
final class ClickHouseDateTimeType extends DbalDateTimeType
{
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTime
    {
        if (is_int($value)) {
            return (new DateTime)->setTimestamp($value);
        }

        /** @psalm-suppress DeprecatedClass */
        return parent::convertToPHPValue($value, $platform);
    }
}
