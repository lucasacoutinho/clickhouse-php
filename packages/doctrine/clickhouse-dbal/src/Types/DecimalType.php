<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

final class DecimalType extends Type
{
    private const DEFAULT_PRECISION = 10;

    private const DEFAULT_SCALE = 0;

    private const MAX_PRECISION = 38;

    /** @param array<string, mixed> $column */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $precision = $column['precision'] ?? self::DEFAULT_PRECISION;
        $scale = $column['scale'] ?? self::DEFAULT_SCALE;

        if (! is_int($precision) || $precision < 1 || $precision > self::MAX_PRECISION) {
            throw new InvalidArgumentException(sprintf(
                'Decimal precision must be an integer between 1 and %d.',
                self::MAX_PRECISION,
            ));
        }

        if (! is_int($scale) || $scale < 0 || $scale > $precision) {
            throw new InvalidArgumentException(sprintf(
                'Decimal scale must be an integer between 0 and precision (%d).',
                $precision,
            ));
        }

        return sprintf('Decimal(%d, %d)', $precision, $scale);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $this->normalizeDecimal($value);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $this->normalizeDecimal($value);
    }

    private function normalizeDecimal(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new ConversionException('Non-finite float cannot be converted to Decimal.');
            }

            return (string) $value;
        }

        if (is_string($value) && preg_match('/\A[+-]?(?:\d+(?:\.\d+)?|\.\d+)\z/', trim($value)) === 1) {
            return trim($value);
        }

        throw new ConversionException(sprintf(
            'Could not convert value of type %s to Decimal.',
            get_debug_type($value),
        ));
    }
}
