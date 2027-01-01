<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Type;

use function filter_var;
use function is_string;

final class IPv6Type extends Type
{
    /**
     * @param  array<string, mixed>  $column
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'IPv6';
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['ipv6'] : [];
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->validateAddress($value);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->validateAddress($value);
    }

    private function validateAddress(mixed $value): string
    {
        if (! is_string($value)) {
            throw InvalidType::new($value, self::class, ['null', 'string']);
        }

        if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            throw InvalidFormat::new($value, self::class, 'IPv6 address');
        }

        return $value;
    }
}
