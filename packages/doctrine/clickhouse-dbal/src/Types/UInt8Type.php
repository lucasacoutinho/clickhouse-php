<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class UInt8Type extends AbstractIntegerType
{
    protected function clickHouseTypeName(): string
    {
        return 'UInt8';
    }

    protected function minimumValue(): int
    {
        return 0;
    }

    protected function maximumValue(): int
    {
        return 255;
    }
}
