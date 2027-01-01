<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;
use JsonException;

use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function sprintf;

final class MapType extends Type
{
    /**
     * @param  array<string, mixed>  $column
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $keyType = $column['key_type'] ?? 'String';
        $valueType = $column['value_type'] ?? 'String';

        if (! is_string($keyType)) {
            throw new InvalidArgumentException('Map key type must be a string.');
        }

        if (! is_string($valueType)) {
            throw new InvalidArgumentException('Map value type must be a string.');
        }

        $keyType = ClickHouseTypeSupport::safeTypeExpression($keyType, 'Map key type');
        $valueType = ClickHouseTypeSupport::safeTypeExpression($valueType, 'Map value type');

        return sprintf('Map(%s, %s)', $keyType, $valueType);
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['map'] : [];
    }

    /** @return array<array-key, mixed>|null */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value)) {
            throw InvalidType::new($value, self::class, ['null', 'array', 'string']);
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ConversionException(sprintf('Could not decode Map value "%s".', $value), 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new ConversionException('Map value must decode to a JSON object.');
        }

        return $decoded;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            throw new ConversionException('Map value must be an array.');
        }

        try {
            $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ConversionException('Could not encode Map value.', 0, $exception);
        }

        return $encoded;
    }
}
