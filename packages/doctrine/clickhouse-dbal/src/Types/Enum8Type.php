<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class Enum8Type extends AbstractEnumType
{
    protected function clickHouseTypeName(): string
    {
        return 'Enum8';
    }

    protected function minimumId(): int
    {
        return -128;
    }

    protected function maximumId(): int
    {
        return 127;
    }
}
