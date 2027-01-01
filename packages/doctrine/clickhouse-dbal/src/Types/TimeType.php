<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\TimeImmutableType;

final class TimeType extends TimeImmutableType
{
    /** @param array<string, mixed> $column */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'Time';
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTimeImmutable
    {
        if (is_int($value)) {
            return (new DateTimeImmutable('@0'))->setTimestamp($value);
        }

        return parent::convertToPHPValue($value, $platform);
    }
}
