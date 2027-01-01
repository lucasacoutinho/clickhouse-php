<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Exception;

use Doctrine\DBAL\Driver\AbstractException;
use PDOException;

final class DriverException extends AbstractException
{
    public static function fromPdoException(PDOException $exception): self
    {
        $sqlState = null;
        $code = 0;

        if (is_array($exception->errorInfo)) {
            if (isset($exception->errorInfo[0]) && is_string($exception->errorInfo[0])) {
                $sqlState = $exception->errorInfo[0];
            }

            if (isset($exception->errorInfo[1]) && is_int($exception->errorInfo[1])) {
                $code = $exception->errorInfo[1];
            }
        } else {
            $rawCode = (string) $exception->getCode();
            if (preg_match('/\A\d+\z/', $rawCode) === 1) {
                $code = (int) $rawCode;
            }
        }

        return new self($exception->getMessage(), $sqlState, $code, $exception);
    }

    public static function create(string $message, ?string $sqlState = null, int $code = 0): self
    {
        return new self($message, $sqlState, $code);
    }
}
