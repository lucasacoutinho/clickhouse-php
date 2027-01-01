<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\PhpIntegerMappingType;
use Doctrine\DBAL\Types\Type;

use function filter_var;
use function get_debug_type;
use function is_int;
use function is_string;
use function preg_match;
use function sprintf;
use function strtolower;

/** @psalm-suppress InternalClass */
abstract class AbstractIntegerType extends Type implements PhpIntegerMappingType
{
    abstract protected function clickHouseTypeName(): string;

    abstract protected function minimumValue(): int;

    abstract protected function maximumValue(): int;

    /**
     * @param  array<string, mixed>  $column
     */
    final public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $this->clickHouseTypeName();
    }

    /** @return array<int, string> */
    final public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        if (! ClickHouseTypeSupport::isClickHousePlatform($platform)) {
            return [];
        }

        return [strtolower($this->clickHouseTypeName())];
    }

    public function getBindingType(): ParameterType
    {
        return ParameterType::INTEGER;
    }

    final public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?int
    {
        if ($value === null) {
            return null;
        }

        $integer = $this->parseInteger($value);
        $minimum = $this->minimumValue();
        $maximum = $this->maximumValue();

        if ($integer < $minimum || $integer > $maximum) {
            throw new ConversionException(sprintf(
                'Value %d is out of range for %s (%d..%d).',
                $integer,
                $this->clickHouseTypeName(),
                $minimum,
                $maximum,
            ));
        }

        return $integer;
    }

    final public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?int
    {
        if ($value === null) {
            return null;
        }

        return $this->parseInteger($value);
    }

    private function parseInteger(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[+-]?\d+$/', $value) === 1) {
            $parsed = filter_var($value, FILTER_VALIDATE_INT);

            if (is_int($parsed)) {
                return $parsed;
            }
        }

        throw new ConversionException(sprintf(
            'Could not convert value of type %s to %s.',
            get_debug_type($value),
            $this->clickHouseTypeName(),
        ));
    }
}
