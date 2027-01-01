<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use ClickHouse\DBAL\Support\ClickHouseSql;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

abstract class AbstractEnumType extends Type
{
    abstract protected function clickHouseTypeName(): string;

    abstract protected function minimumId(): int;

    abstract protected function maximumId(): int;

    /**
     * Supports either a list of labels (`['active', 'archived']`, numbered 1..N)
     * or an explicit label => integer ID map (`['active' => 1, 'archived' => 2]`).
     *
     * @param  array<string, mixed>  $column
     */
    final public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $values = $column['values'] ?? null;
        if (! is_array($values) || $values === []) {
            throw new InvalidArgumentException(sprintf(
                '%s requires a non-empty values array.',
                $this->clickHouseTypeName(),
            ));
        }

        $entries = [];
        $seenLabels = [];
        $seenIds = [];

        if (array_is_list($values)) {
            /** @psalm-suppress MixedAssignment Enum values are validated below. */
            foreach ($values as $index => $label) {
                if (! is_string($label) && ! is_int($label)) {
                    throw new InvalidArgumentException(sprintf(
                        '%s labels must be strings or integers.',
                        $this->clickHouseTypeName(),
                    ));
                }

                $name = (string) $label;
                $id = $index + 1;
                $this->recordEntry($name, $id, $seenLabels, $seenIds, $entries);
            }
        } else {
            /** @psalm-suppress MixedAssignment Enum map entries are validated below. */
            foreach ($values as $label => $id) {
                if (! is_string($label)) {
                    throw new InvalidArgumentException(sprintf(
                        '%s map keys must be strings.',
                        $this->clickHouseTypeName(),
                    ));
                }

                if (! is_int($id)) {
                    throw new InvalidArgumentException(sprintf(
                        '%s map values must be integers.',
                        $this->clickHouseTypeName(),
                    ));
                }

                $this->recordEntry($label, $id, $seenLabels, $seenIds, $entries);
            }
        }

        return sprintf('%s(%s)', $this->clickHouseTypeName(), implode(', ', $entries));
    }

    /** @return array<int, string> */
    final public function getMappedDatabaseTypes(AbstractPlatform $platform): array
    {
        return ClickHouseTypeSupport::isClickHousePlatform($platform)
            ? [strtolower($this->clickHouseTypeName())]
            : [];
    }

    final public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        throw new ConversionException(sprintf(
            'Could not convert value of type %s to %s.',
            get_debug_type($value),
            $this->clickHouseTypeName(),
        ));
    }

    final public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        throw new ConversionException(sprintf(
            'Could not convert value of type %s from %s.',
            get_debug_type($value),
            $this->clickHouseTypeName(),
        ));
    }

    /**
     * @param  array<string, true>  $seenLabels
     * @param  array<int, true>  $seenIds
     * @param  list<string>  $entries
     */
    private function recordEntry(
        string $label,
        int $id,
        array &$seenLabels,
        array &$seenIds,
        array &$entries,
    ): void {
        if ($id < $this->minimumId() || $id > $this->maximumId()) {
            throw new InvalidArgumentException(sprintf(
                '%s ID %d is out of range (%d..%d).',
                $this->clickHouseTypeName(),
                $id,
                $this->minimumId(),
                $this->maximumId(),
            ));
        }

        if (isset($seenLabels[$label])) {
            throw new InvalidArgumentException(sprintf(
                'Duplicate %s label "%s".',
                $this->clickHouseTypeName(),
                $label,
            ));
        }

        if (isset($seenIds[$id])) {
            throw new InvalidArgumentException(sprintf(
                'Duplicate %s ID %d.',
                $this->clickHouseTypeName(),
                $id,
            ));
        }

        $seenLabels[$label] = true;
        $seenIds[$id] = true;
        $entries[] = sprintf('%s = %d', ClickHouseSql::quoteString($label), $id);
    }
}
