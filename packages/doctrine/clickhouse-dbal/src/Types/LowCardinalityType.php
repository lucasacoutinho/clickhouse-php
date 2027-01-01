<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

use function is_string;
use function sprintf;

final class LowCardinalityType extends Type
{
    /**
     * @param  array<string, mixed>  $column
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $subtype = $column['subtype'] ?? $column['inner_type'] ?? 'String';

        if (! is_string($subtype)) {
            throw new InvalidArgumentException('LowCardinality subtype must be a string.');
        }

        $subtype = ClickHouseTypeSupport::safeTypeExpression($subtype, 'LowCardinality subtype');

        return sprintf('LowCardinality(%s)', $subtype);
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['lowcardinality'] : [];
    }
}
