--TEST--
Decimal uses whole units, validates precision before decoding and never truncates fractions
--EXTENSIONS--
clickhouse
--FILE--
<?php
use ClickHouse\Driver\Column;
use ClickHouse\Driver\Exception\ValidationException;

$cases = [
    'Decimal(5,2)' => [[123, '123', '-7', '0.5', '0001.20', '0'], ['123.00', '123.00', '-7.00', '0.50', '1.20', '0.00']],
    'Decimal(2,2)' => [['.01', '-.99', '0'], ['0.01', '-0.99', '0.00']],
    'Decimal(38,4)' => [[str_repeat('9', 34)], [str_repeat('9', 34).'.0000']],
    'Decimal64(3)' => [['5'], ['5.000']],
    'Array(Nullable(Decimal(6,2)))' => [[[null, '4', '-8.1']], [[null, '4.00', '-8.10']]],
    'Map(String, Decimal(6,2))' => [[['a' => '4'], [], ['b' => '-8.1']], [['a' => '4.00'], [], ['b' => '-8.10']]],
];
foreach ($cases as $type => [$input, $expected]) {
    if (Column::create($type, $input)->toArray() !== $expected) {
        throw new RuntimeException("Unexpected result for $type");
    }
}

foreach ([
    ['Decimal(0,0)', []],
    ['Decimal(9,10)', []],
    ['Decimal32(10)', []],
    ['Decimal(39,2)', []],
    ['Decimal(76,0)', ['1']],
    ['Array(Decimal(76,2))', []],
    ['Decimal(5,2)', ['1000']],
    ['Decimal(5,2)', ['-1000.00']],
    ['Decimal(5,2)', ['1.239']],
    ['Decimal(5,2)', ['1.230']],
    ['Decimal(5,2)', ['-.']],
    ['Decimal(5,0)', ['1.0']],
    ['Nullable(Decimal(3,2))', ['0.001']],
] as [$type, $values]) {
    try {
        Column::create($type, $values);
        throw new RuntimeException("Accepted invalid $type");
    } catch (ValidationException $e) {
    }
}
echo "OK\n";
?>
--EXPECT--
OK
