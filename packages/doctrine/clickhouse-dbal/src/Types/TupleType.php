<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;
use JsonException;

use function array_is_list;
use function implode;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function sprintf;

final class TupleType extends Type
{
    /**
     * @param  array<string, mixed>  $column
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $elements = $column['elements'] ?? null;

        if (! is_array($elements) || $elements === [] || ! array_is_list($elements)) {
            throw new InvalidArgumentException('Tuple elements must be a non-empty list of type expressions.');
        }

        $expressions = [];

        foreach ($elements as $element) {
            if (! is_string($element)) {
                throw new InvalidArgumentException('Tuple element must be a string.');
            }

            $expressions[] = ClickHouseTypeSupport::safeTypeExpression($element, 'Tuple element');
        }

        return sprintf('Tuple(%s)', implode(', ', $expressions));
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['tuple'] : [];
    }

    /** @return list<mixed>|null */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            if (! array_is_list($value)) {
                throw new ConversionException('Tuple PHP value must be a list.');
            }

            return $value;
        }

        if (! is_string($value)) {
            throw InvalidType::new($value, self::class, ['null', 'array', 'string']);
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ConversionException(sprintf('Could not decode Tuple value "%s".', $value), 0, $exception);
        }

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new ConversionException('Tuple value must decode to a JSON array.');
        }

        return $decoded;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value) || ! array_is_list($value)) {
            throw new ConversionException('Tuple value must be a list.');
        }

        try {
            $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ConversionException('Could not encode Tuple value.', 0, $exception);
        }

        return $encoded;
    }
}
