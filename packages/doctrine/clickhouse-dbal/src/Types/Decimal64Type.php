<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class Decimal64Type extends AbstractFixedDecimalType
{
    protected function clickHouseTypeName(): string
    {
        return 'Decimal64';
    }

    protected function maxScale(): int
    {
        return 18;
    }
}
