<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;

final class ClickHouseDateTimeTzImmutableType extends DateTimeTzImmutableType
{
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTimeImmutable
    {
        if (is_int($value)) {
            return (new DateTimeImmutable)->setTimestamp($value);
        }

        return parent::convertToPHPValue($value, $platform);
    }
}
