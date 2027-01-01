<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Type;

use function is_string;
use function preg_match;

final class UuidType extends Type
{
    private const PATTERN = '/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/';

    /**
     * @param  array<string, mixed>  $column
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'UUID';
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['uuid'] : [];
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw InvalidType::new($value, self::class, ['null', 'string']);
        }

        if (preg_match(self::PATTERN, $value) !== 1) {
            throw InvalidFormat::new($value, self::class, 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx');
        }

        return $value;
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw InvalidType::new($value, self::class, ['null', 'string']);
        }

        if (preg_match(self::PATTERN, $value) !== 1) {
            throw InvalidFormat::new($value, self::class, 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx');
        }

        return $value;
    }
}
