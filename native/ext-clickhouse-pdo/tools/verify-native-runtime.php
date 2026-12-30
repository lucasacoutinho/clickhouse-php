<?php

use ClickHouse\Driver\Client;
use ClickHouse\Driver\ClientOptions;
use ClickHouse\Driver\Column;
use ClickHouse\Driver\Exception\ValidationException;
use ClickHouse\Driver\Type;

if (!extension_loaded('clickhouse')) {
    throw new RuntimeException('The native clickhouse extension is not loaded');
}

foreach (['beginSelect', 'nextBlock', 'cancel', 'isSelecting', 'getLastQueryStats'] as $method) {
    if (!method_exists(Client::class, $method)) {
        throw new RuntimeException("The native ClickHouse client is missing {$method}()");
    }
}

if (Column::create('Decimal(5,2)', ['123'])->at(0) !== '123.00') {
    throw new RuntimeException('The native ClickHouse extension misinterprets whole decimal units');
}

$constructor = new ReflectionMethod(ClientOptions::class, '__construct');
if (count($constructor->getParameters()) !== 20) {
    throw new RuntimeException(
        'The native clickhouse extension exposes obsolete ClientOptions arginfo'
    );
}

$nativeTypeIds = [
    'Time' => 37,
    'Time64' => 38,
    'JSON' => 39,
    'Bool' => 40,
];

foreach ($nativeTypeIds as $name => $expectedId) {
    $case = constant(Type::class . "::{$name}");
    $actualId = is_object($case) ? $case->value : $case;

    if ($actualId !== $expectedId) {
        throw new RuntimeException(
            "The native clickhouse extension exposes an obsolete {$name} type ID"
        );
    }
}

$invalidValues = [
    'Decimal256 wire width' => static function () {
        Column::create('Decimal(39,2)', []);
    },
    'Decimal excess scale' => static function () {
        Column::create('Decimal(5,2)', ['1.239']);
    },
    'Decimal precision overflow' => static function () {
        Column::create('Decimal(9,0)', ['3000000000']);
    },
    'invalid Date' => static function () {
        Column::create('Date', ['2024-02-30']);
    },
    'DateTime underflow' => static function () {
        Column::create('DateTime', [-1]);
    },
    'Date32 overflow' => static function () {
        Column::create('Date32', ['2300-01-01']);
    },
    'IPv4 overflow' => static function () {
        Column::create('IPv4', [4294967296]);
    },
    'DateTime64 coercion' => static function () {
        Column::create('DateTime64(3)', [[]]);
    },
];

foreach ($invalidValues as $label => $factory) {
    try {
        $factory();
    } catch (ValidationException $exception) {
        continue;
    }

    throw new RuntimeException("The native clickhouse extension accepted {$label}");
}
