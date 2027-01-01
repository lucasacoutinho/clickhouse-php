<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Exception;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception;

final class InvalidConfigurationException extends AbstractException implements Exception
{
    public static function forOption(string $message): self
    {
        return new self($message, '08001');
    }
}
