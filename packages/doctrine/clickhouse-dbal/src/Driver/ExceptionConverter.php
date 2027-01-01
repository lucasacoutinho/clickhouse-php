<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Driver;

use Doctrine\DBAL\Driver\API\ExceptionConverter as ExceptionConverterInterface;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DatabaseDoesNotExist;
use Doctrine\DBAL\Exception\DatabaseObjectExistsException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\NonUniqueFieldNameException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\ReadOnlyException;
use Doctrine\DBAL\Exception\SyntaxErrorException;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Query;

final class ExceptionConverter implements ExceptionConverterInterface
{
    public function convert(Exception $exception, ?Query $query): DriverException
    {
        $sqlState = $exception->getSQLState();

        if ($sqlState === '08S01') {
            return new ConnectionLost($exception, $query);
        }

        if ($sqlState === '08001') {
            return new ConnectionException($exception, $query);
        }

        if (
            $exception->getCode() === 53
            && str_contains($exception->getMessage(), 'Cannot insert NULL value into a column')
        ) {
            return new NotNullConstraintViolationException($exception, $query);
        }

        return match ($exception->getCode()) {
            // Tables and databases
            57, // TABLE_ALREADY_EXISTS
            58 => new TableExistsException($exception, $query), // TABLE_METADATA_ALREADY_EXISTS

            60, // UNKNOWN_TABLE
            218 => new TableNotFoundException($exception, $query), // TABLE_IS_DROPPED

            81 => new DatabaseDoesNotExist($exception, $query), // UNKNOWN_DATABASE
            82 => new DatabaseObjectExistsException($exception, $query), // DATABASE_ALREADY_EXISTS

            // Columns and identifiers
            8, // THERE_IS_NO_COLUMN
            10, // NOT_FOUND_COLUMN_IN_BLOCK
            16, // NO_SUCH_COLUMN_IN_TABLE
            47 => new InvalidFieldNameException($exception, $query), // UNKNOWN_IDENTIFIER

            15, // DUPLICATE_COLUMN
            207, // AMBIGUOUS_IDENTIFIER
            352 => new NonUniqueFieldNameException($exception, $query), // AMBIGUOUS_COLUMN_NAME

            // Syntax and parsing
            62, // SYNTAX_ERROR
            80, // INCORRECT_QUERY
            211, // EMPTY_QUERY
            377 => new SyntaxErrorException($exception, $query), // ILLEGAL_SYNTAX_FOR_DATA_TYPE

            // Nullability
            349 => new NotNullConstraintViolationException($exception, $query), // CANNOT_INSERT_NULL_IN_ORDINARY_COLUMN

            // Read-only
            164, // READONLY
            242 => new ReadOnlyException($exception, $query), // TABLE_IS_READ_ONLY

            // Timeouts and temporary locks
            159, // TIMEOUT_EXCEEDED
            384 => new LockWaitTimeoutException($exception, $query), // PART_IS_TEMPORARILY_LOCKED

            // Lost transport / socket errors
            95, // CANNOT_READ_FROM_SOCKET
            96, // CANNOT_WRITE_TO_SOCKET
            209, // SOCKET_TIMEOUT
            210 => new ConnectionLost($exception, $query), // NETWORK_ERROR

            // Authentication and connection errors
            192, // UNKNOWN_USER
            193, // WRONG_PASSWORD
            194, // REQUIRED_PASSWORD
            195, // IP_ADDRESS_NOT_ALLOWED
            198, // DNS_ERROR
            203, // NO_FREE_CONNECTION
            217, // CLIENT_HAS_CONNECTED_TO_WRONG_PORT
            279, // ALL_CONNECTION_TRIES_FAILED
            291, // DATABASE_ACCESS_DENIED
            516 => new ConnectionException($exception, $query), // AUTHENTICATION_FAILED

            default => new DriverException($exception, $query),
        };
    }
}
