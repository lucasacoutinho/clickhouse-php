<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Support;

/** @internal */
final readonly class ParsedClickHouseType
{
    /**
     * @param  list<string>  $enumValues
     * @param  list<string>  $tupleElements
     */
    public function __construct(
        public string $rawType,
        public string $baseType,
        public string $innerType,
        public bool $nullable = false,
        public bool $lowCardinality = false,
        public bool $unsigned = false,
        public bool $fixed = false,
        public ?int $length = null,
        public ?int $precision = null,
        public ?int $scale = null,
        public ?string $timezone = null,
        public array $enumValues = [],
        public ?string $elementType = null,
        public ?string $keyType = null,
        public ?string $valueType = null,
        public array $tupleElements = [],
    ) {}
}
