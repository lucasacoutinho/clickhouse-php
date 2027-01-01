<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

final class Decimal128Type extends AbstractFixedDecimalType
{
    protected function clickHouseTypeName(): string
    {
        return 'Decimal128';
    }

    protected function maxScale(): int
    {
        return 38;
    }
}
