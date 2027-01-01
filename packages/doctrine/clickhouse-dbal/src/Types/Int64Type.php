<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class Int64Type extends AbstractIntegerType
{
    protected function clickHouseTypeName(): string
    {
        return 'Int64';
    }

    protected function minimumValue(): int
    {
        return PHP_INT_MIN;
    }

    protected function maximumValue(): int
    {
        return PHP_INT_MAX;
    }
}
