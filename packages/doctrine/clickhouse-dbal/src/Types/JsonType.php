<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;
use JsonException;

/**
 * ClickHouse native JSON column type.
 *
 * Distinct from Doctrine DBAL's built-in `json` type, which maps to a PDO-safe
 * `String` column on ClickHousePlatform.
 */
final class JsonType extends Type
{
    /** @param array<string, mixed> $column */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'JSON';
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['json'] : [];
    }

    public function convertToPHPValueSQL(string $sqlExpr, AbstractPlatform $platform): string
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform)
            ? sprintf('toJSONString(%s)', $sqlExpr)
            : $sqlExpr;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new ConversionException('Could not encode ClickHouse JSON value.', 0, $exception);
        }
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value)) {
            throw new ConversionException(sprintf(
                'Could not decode value of type %s from ClickHouse JSON.',
                get_debug_type($value),
            ));
        }

        try {
            return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ConversionException('Could not decode ClickHouse JSON value.', 0, $exception);
        }
    }
}
