<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use DateTimeInterface;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

final class Time64Type extends Type
{
    private const DEFAULT_PRECISION = 3;

    /** @param array<string, mixed> $column */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $precision = $column['precision'] ?? self::DEFAULT_PRECISION;
        if (! is_int($precision) || $precision < 0 || $precision > 9) {
            throw new InvalidArgumentException('Time64 precision must be an integer between 0 and 9.');
        }

        return sprintf('Time64(%d)', $precision);
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['time64'] : [];
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): int|string|null
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('H:i:s.u');
        }

        if (is_int($value) || is_string($value)) {
            return $value;
        }

        throw new ConversionException(sprintf(
            'Could not convert value of type %s to Time64.',
            get_debug_type($value),
        ));
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): int|string|null
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_string($value)) {
            return $value;
        }

        throw new ConversionException(sprintf(
            'Could not convert value of type %s from Time64.',
            get_debug_type($value),
        ));
    }
}
