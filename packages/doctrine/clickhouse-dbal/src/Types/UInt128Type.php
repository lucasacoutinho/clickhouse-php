<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;

final class UInt128Type extends Type
{
    private const MAX_VALUE = '340282366920938463463374607431768211455';

    /** @param array<string, mixed> $column */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'UInt128';
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['uint128'] : [];
    }

    public function getBindingType(): ParameterType
    {
        return ParameterType::STRING;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $this->normalizeUnsigned128($value);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $this->normalizeUnsigned128($value);
    }

    private function normalizeUnsigned128(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            if ($value < 0) {
                throw new ConversionException(sprintf('Value %d is out of range for UInt128.', $value));
            }

            return (string) $value;
        }

        if (! is_string($value) || preg_match('/\A\d+\z/', $value) !== 1) {
            throw new ConversionException(sprintf(
                'Could not convert value of type %s to UInt128.',
                get_debug_type($value),
            ));
        }

        $digits = ltrim($value, '0');
        if ($digits === '') {
            return '0';
        }

        if (self::compareUnsigned($digits, self::MAX_VALUE) > 0) {
            throw new ConversionException(sprintf('Value "%s" is out of range for UInt128.', $value));
        }

        return $digits;
    }

    private static function compareUnsigned(string $left, string $right): int
    {
        $lengthComparison = strlen($left) <=> strlen($right);

        return $lengthComparison !== 0 ? $lengthComparison : strcmp($left, $right);
    }
}
