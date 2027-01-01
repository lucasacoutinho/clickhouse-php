<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Types\ConversionException;
use JsonException;

/** @internal */
final class GeometrySupport
{
    private function __construct() {}

    /** @return array{0: float, 1: float} */
    public static function normalizePoint(mixed $value, string $typeName = 'Point'): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) !== 2) {
            throw new ConversionException("{$typeName} value must be a 2-element list [x, y].");
        }

        return [
            self::coordinate($value[0], $typeName),
            self::coordinate($value[1], $typeName),
        ];
    }

    /** @return list<array{0: float, 1: float}> */
    public static function normalizeRing(mixed $value, string $typeName = 'Ring'): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ConversionException("{$typeName} value must be a list of points.");
        }

        $points = [];
        /** @psalm-suppress MixedAssignment Each point is validated below. */
        foreach ($value as $point) {
            $points[] = self::normalizePoint($point, $typeName);
        }

        return $points;
    }

    /** @return list<list<array{0: float, 1: float}>> */
    public static function normalizePolygon(mixed $value, string $typeName = 'Polygon'): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ConversionException("{$typeName} value must be a list of rings.");
        }

        $rings = [];
        /** @psalm-suppress MixedAssignment Each ring is validated below. */
        foreach ($value as $ring) {
            $rings[] = self::normalizeRing($ring, $typeName);
        }

        return $rings;
    }

    /** @return list<list<list<array{0: float, 1: float}>>> */
    public static function normalizeMultiPolygon(mixed $value, string $typeName = 'MultiPolygon'): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ConversionException("{$typeName} value must be a list of polygons.");
        }

        $polygons = [];
        /** @psalm-suppress MixedAssignment Each polygon is validated below. */
        foreach ($value as $polygon) {
            $polygons[] = self::normalizePolygon($polygon, $typeName);
        }

        return $polygons;
    }

    public static function decodeJsonIfString(mixed $value, string $typeName): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        try {
            return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ConversionException("Could not decode {$typeName} JSON value.", 0, $exception);
        }
    }

    /** @param array<array-key, mixed> $value */
    public static function encodeJson(array $value, string $typeName): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ConversionException("Could not encode {$typeName} value.", 0, $exception);
        }
    }

    private static function coordinate(mixed $value, string $typeName): float
    {
        if (is_int($value)) {
            return (float) $value;
        }

        if (is_float($value) && is_finite($value)) {
            return $value;
        }

        throw new ConversionException("{$typeName} coordinates must be finite numbers.");
    }
}
