<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\PhpIntegerMappingType;
use Doctrine\DBAL\Types\Type;

use function get_debug_type;
use function is_int;
use function is_string;
use function ltrim;
use function preg_match;
use function sprintf;
use function strcmp;
use function strlen;

/** @psalm-suppress InternalClass */
final class UInt64Type extends Type implements PhpIntegerMappingType
{
    private const MAX_VALUE = '18446744073709551615';

    /**
     * @param  array<string, mixed>  $column
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'UInt64';
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['uint64'] : [];
    }

    public function getBindingType(): ParameterType
    {
        return ParameterType::STRING;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            if ($value < 0) {
                throw new ConversionException(sprintf('Value %d is out of range for UInt64.', $value));
            }

            return (string) $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            if (self::compareUnsigned(self::normalize($value), self::MAX_VALUE) <= 0) {
                return $value;
            }

            throw new ConversionException(sprintf('Value "%s" is out of range for UInt64.', $value));
        }

        throw new ConversionException(sprintf(
            'Could not convert value of type %s to UInt64.',
            get_debug_type($value),
        ));
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): int|string|null
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            if ($value < 0) {
                throw new ConversionException(sprintf('Value %d is out of range for UInt64.', $value));
            }

            return $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $normalized = self::normalize($value);

            if (self::compareUnsigned($normalized, self::MAX_VALUE) > 0) {
                throw new ConversionException(sprintf('Value "%s" is out of range for UInt64.', $value));
            }

            if (self::compareUnsigned($normalized, (string) PHP_INT_MAX) <= 0) {
                return (int) $normalized;
            }

            return $value;
        }

        throw new ConversionException(sprintf(
            'Could not convert value of type %s to UInt64.',
            get_debug_type($value),
        ));
    }

    private static function normalize(string $value): string
    {
        $normalized = ltrim($value, '0');

        return $normalized === '' ? '0' : $normalized;
    }

    private static function compareUnsigned(string $left, string $right): int
    {
        $lengthComparison = strlen($left) <=> strlen($right);

        if ($lengthComparison !== 0) {
            return $lengthComparison;
        }

        return strcmp($left, $right);
    }
}
