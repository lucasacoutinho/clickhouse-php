<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class Int16Type extends AbstractIntegerType
{
    protected function clickHouseTypeName(): string
    {
        return 'Int16';
    }

    protected function minimumValue(): int
    {
        return -32768;
    }

    protected function maximumValue(): int
    {
        return 32767;
    }
}
