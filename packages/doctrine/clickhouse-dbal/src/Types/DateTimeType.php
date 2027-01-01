<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use InvalidArgumentException;

final class DateTimeType extends DateTimeImmutableType
{
    /** @param array<string, mixed> $column */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $timezone = $column['timezone'] ?? null;
        if ($timezone === null) {
            return 'DateTime';
        }

        if (! is_string($timezone)) {
            throw new InvalidArgumentException('DateTime timezone must be a string.');
        }

        $timezone = ClickHouseTypeSupport::safeTypeExpression($timezone, 'DateTime timezone');
        $escapedTimezone = str_replace(['\\', "'"], ['\\\\', "\\'"], $timezone);

        return sprintf("DateTime('%s')", $escapedTimezone);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTimeImmutable
    {
        if (is_int($value)) {
            return (new DateTimeImmutable)->setTimestamp($value);
        }

        return parent::convertToPHPValue($value, $platform);
    }
}
