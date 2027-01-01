<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class Int32Type extends AbstractIntegerType
{
    protected function clickHouseTypeName(): string
    {
        return 'Int32';
    }

    protected function minimumValue(): int
    {
        return -2147483648;
    }

    protected function maximumValue(): int
    {
        return 2147483647;
    }
}
