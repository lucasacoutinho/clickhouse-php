<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;

final class Int128Type extends Type
{
    private const MIN_MAGNITUDE = '170141183460469231731687303715884105728';

    private const MAX_VALUE = '170141183460469231731687303715884105727';

    /** @param array<string, mixed> $column */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'Int128';
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['int128'] : [];
    }

    public function getBindingType(): ParameterType
    {
        return ParameterType::STRING;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $this->normalizeSigned128($value);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $this->normalizeSigned128($value);
    }

    private function normalizeSigned128(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (! is_string($value) || preg_match('/\A([+-])?(\d+)\z/', $value, $matches) !== 1) {
            throw new ConversionException(sprintf(
                'Could not convert value of type %s to Int128.',
                get_debug_type($value),
            ));
        }

        $negative = $matches[1] === '-';
        $digits = ltrim($matches[2], '0');
        if ($digits === '') {
            return '0';
        }

        $limit = $negative ? self::MIN_MAGNITUDE : self::MAX_VALUE;
        if (self::compareUnsigned($digits, $limit) > 0) {
            throw new ConversionException(sprintf('Value "%s" is out of range for Int128.', $value));
        }

        return $negative ? '-'.$digits : $digits;
    }

    private static function compareUnsigned(string $left, string $right): int
    {
        $lengthComparison = strlen($left) <=> strlen($right);

        return $lengthComparison !== 0 ? $lengthComparison : strcmp($left, $right);
    }
}
