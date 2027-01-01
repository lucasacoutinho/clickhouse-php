<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\PhpFloatMappingType;
use Doctrine\DBAL\Types\Type;

use function get_debug_type;
use function is_finite;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function sprintf;

/** @psalm-suppress InternalClass */
final class Float64Type extends Type implements PhpFloatMappingType
{
    /**
     * @param  array<string, mixed>  $column
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'Float64';
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['float64'] : [];
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?float
    {
        if ($value === null) {
            return null;
        }

        return $this->parseFloat($value);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?float
    {
        if ($value === null) {
            return null;
        }

        return $this->parseFloat($value);
    }

    private function parseFloat(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            $float = (float) $value;
        } elseif (is_string($value) && is_numeric($value)) {
            $float = (float) $value;
        } else {
            throw new ConversionException(sprintf(
                'Could not convert value of type %s to %s.',
                get_debug_type($value),
                'Float64',
            ));
        }

        if (! is_finite($float)) {
            throw new ConversionException('Float64 only supports finite values.');
        }

        return $float;
    }
}
