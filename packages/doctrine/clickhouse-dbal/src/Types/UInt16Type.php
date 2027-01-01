<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class UInt16Type extends AbstractIntegerType
{
    protected function clickHouseTypeName(): string
    {
        return 'UInt16';
    }

    protected function minimumValue(): int
    {
        return 0;
    }

    protected function maximumValue(): int
    {
        return 65535;
    }
}
