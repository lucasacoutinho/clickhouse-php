<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Exception;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception;

final class TransactionsNotSupportedException extends AbstractException implements Exception
{
    public static function make(string $operation = 'Transactions'): self
    {
        return new self(
            "{$operation} are not supported by ClickHouse.",
            'IM001',
        );
    }
}
