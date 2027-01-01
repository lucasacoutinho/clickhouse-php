<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class Int8Type extends AbstractIntegerType
{
    protected function clickHouseTypeName(): string
    {
        return 'Int8';
    }

    protected function minimumValue(): int
    {
        return -128;
    }

    protected function maximumValue(): int
    {
        return 127;
    }
}
