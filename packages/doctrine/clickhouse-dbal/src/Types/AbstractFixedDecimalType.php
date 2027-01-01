<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

abstract class AbstractFixedDecimalType extends Type
{
    abstract protected function clickHouseTypeName(): string;

    abstract protected function maxScale(): int;

    /** @param array<string, mixed> $column */
    final public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $scale = $column['scale'] ?? 0;
        if (! is_int($scale) || $scale < 0 || $scale > $this->maxScale()) {
            throw new InvalidArgumentException(sprintf(
                '%s scale must be an integer between 0 and %d.',
                $this->clickHouseTypeName(),
                $this->maxScale(),
            ));
        }

        return sprintf('%s(%d)', $this->clickHouseTypeName(), $scale);
    }

    /** @return array<int, string> */
    final public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform)
            ? [strtolower($this->clickHouseTypeName())]
            : [];
    }

    final public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $this->normalizeDecimal($value);
    }

    final public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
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
                throw new ConversionException(sprintf(
                    'Non-finite float cannot be converted to %s.',
                    $this->clickHouseTypeName(),
                ));
            }

            return (string) $value;
        }

        if (is_string($value) && preg_match('/\A[+-]?(?:\d+(?:\.\d+)?|\.\d+)\z/', trim($value)) === 1) {
            return trim($value);
        }

        throw new ConversionException(sprintf(
            'Could not convert value of type %s to %s.',
            get_debug_type($value),
            $this->clickHouseTypeName(),
        ));
    }
}
