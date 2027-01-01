<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class Enum16Type extends AbstractEnumType
{
    protected function clickHouseTypeName(): string
    {
        return 'Enum16';
    }

    protected function minimumId(): int
    {
        return -32768;
    }

    protected function maximumId(): int
    {
        return 32767;
    }
}
