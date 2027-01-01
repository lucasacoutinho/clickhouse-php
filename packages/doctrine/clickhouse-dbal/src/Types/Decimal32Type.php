<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class Decimal32Type extends AbstractFixedDecimalType
{
    protected function clickHouseTypeName(): string
    {
        return 'Decimal32';
    }

    protected function maxScale(): int
    {
        return 9;
    }
}
