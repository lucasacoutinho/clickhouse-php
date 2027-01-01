<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\PhpDateTimeMappingType;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

use function is_int;
use function is_string;
use function preg_match;
use function sprintf;
use function str_replace;
use function trim;

/** @psalm-suppress InternalClass */
final class DateTime64Type extends Type implements PhpDateTimeMappingType
{
    private const MIN_PRECISION = 0;

    private const MAX_PRECISION = 9;

    private const DEFAULT_PRECISION = 3;

    /**
     * @param  array<string, mixed>  $column
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $precision = $this->parsePrecision($column['precision'] ?? self::DEFAULT_PRECISION);
        $timezone = $column['timezone'] ?? null;

        if ($timezone === null) {
            return sprintf('DateTime64(%d)', $precision);
        }

        if (! is_string($timezone)) {
            throw new InvalidArgumentException('DateTime64 timezone must be a string.');
        }

        $timezone = ClickHouseTypeSupport::safeTypeExpression($timezone, 'DateTime64 timezone');
        $escapedTimezone = str_replace(['\\', "'"], ['\\\\', "\\'"], $timezone);

        return sprintf("DateTime64(%d, '%s')", $precision, $escapedTimezone);
    }

    /** @return array<int, string> */
    public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform) ? ['datetime64'] : [];
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if (is_int($value)) {
            return (new DateTimeImmutable)->setTimestamp($value);
        }

        if (is_string($value)) {
            return $this->parseDateTimeString($value);
        }

        throw InvalidType::new($value, self::class, ['null', DateTimeImmutable::class, 'int', 'string']);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! $value instanceof DateTimeInterface) {
            throw InvalidType::new($value, self::class, ['null', DateTimeInterface::class]);
        }

        return $value->format('Y-m-d H:i:s.u');
    }

    private function parsePrecision(mixed $precision): int
    {
        if (is_string($precision) && preg_match('/^\d+$/', $precision) === 1) {
            $precision = (int) $precision;
        }

        if (! is_int($precision) || $precision < self::MIN_PRECISION || $precision > self::MAX_PRECISION) {
            throw new InvalidArgumentException(sprintf(
                'DateTime64 precision must be an integer between %d and %d.',
                self::MIN_PRECISION,
                self::MAX_PRECISION,
            ));
        }

        return $precision;
    }

    private function parseDateTimeString(string $value): DateTimeImmutable
    {
        $trimmed = trim($value);

        foreach (['!Y-m-d H:i:s.u', '!Y-m-d H:i:s'] as $format) {
            $dateTime = DateTimeImmutable::createFromFormat($format, $trimmed);
            $errors = DateTimeImmutable::getLastErrors();

            if ($dateTime !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $dateTime;
            }
        }

        throw InvalidFormat::new($value, self::class, 'Y-m-d H:i:s[.u]');
    }
}
