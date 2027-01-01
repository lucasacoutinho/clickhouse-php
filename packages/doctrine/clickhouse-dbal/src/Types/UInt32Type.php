<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class UInt32Type extends AbstractIntegerType
{
    protected function clickHouseTypeName(): string
    {
        return 'UInt32';
    }

    protected function minimumValue(): int
    {
        return 0;
    }

    protected function maximumValue(): int
    {
        return 4294967295;
    }
}
