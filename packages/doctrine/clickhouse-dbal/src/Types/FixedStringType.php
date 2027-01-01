<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

use function is_int;
use function sprintf;

final class FixedStringType extends Type
{
    /**
     * @param  array<string, mixed>  $column
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $length = $column['length'] ?? null;

        if (! is_int($length) || $length <= 0) {
            throw new InvalidArgumentException('FixedString length must be a positive integer.');
        }

        return sprintf('FixedString(%d)', $length);
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['fixedstring'] : [];
    }
}
