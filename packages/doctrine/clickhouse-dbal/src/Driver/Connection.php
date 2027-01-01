<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Driver;

use ClickHouse\DBAL\Exception\DriverException;
use ClickHouse\DBAL\Exception\TransactionsNotSupportedException;
use ClickHouse\Driver\Block;
use Doctrine\DBAL\Driver\Connection as ConnectionInterface;
use Doctrine\DBAL\Driver\Exception\IdentityColumnsNotSupported;
use LogicException;
use PDO;
use PDOException;

final class Connection implements ConnectionInterface
{
    public function __construct(
        private readonly PDO $connection,
        private readonly bool $passthroughTransactions = false,
    ) {
        $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function prepare(string $sql): Statement
    {
        try {
            $stmt = $this->connection->prepare($sql);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }

        return new Statement($stmt);
    }

    public function prepareStreaming(string $sql, ?string $queryId = null): Statement
    {
        $options = [
            self::nativeAttribute('PDO::CLICKHOUSE_ATTR_STREAMING') => true,
        ];

        if ($queryId !== null) {
            $options[self::nativeAttribute('PDO::CLICKHOUSE_ATTR_QUERY_ID')] = $queryId;
        }

        try {
            $stmt = $this->connection->prepare($sql, $options);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }

        return new Statement($stmt);
    }

    public function query(string $sql): Result
    {
        try {
            $stmt = $this->connection->query($sql);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }

        if ($stmt === false) {
            throw DriverException::create('Could not execute ClickHouse query.', 'HY000');
        }

        return new Result($stmt);
    }

    public function quote(string $value): string
    {
        return $this->connection->quote($value);
    }

    public function exec(string $sql): int
    {
        try {
            $affected = $this->connection->exec($sql);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }

        return $affected === false ? 0 : $affected;
    }

    public function lastInsertId(): never
    {
        /** @psalm-suppress InternalClass, InternalMethod DBAL expects IdentityColumnsNotSupported from drivers without identity columns. */
        throw IdentityColumnsNotSupported::new();
    }

    public function beginTransaction(): void
    {
        if ($this->passthroughTransactions) {
            return;
        }

        throw TransactionsNotSupportedException::make('Transactions');
    }

    public function commit(): void
    {
        if ($this->passthroughTransactions) {
            return;
        }

        throw TransactionsNotSupportedException::make('Transaction commits');
    }

    public function rollBack(): void
    {
        if ($this->passthroughTransactions) {
            return;
        }

        throw TransactionsNotSupportedException::make('Transaction rollbacks');
    }

    public function getServerVersion(): string
    {
        try {
            $version = $this->connection->getAttribute(PDO::ATTR_SERVER_VERSION);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }

        return is_string($version) ? $version : '';
    }

    public function getNativeConnection(): PDO
    {
        return $this->connection;
    }

    public function setQueryId(string $queryId): void
    {
        $attribute = self::nativeAttribute('PDO::CLICKHOUSE_ATTR_QUERY_ID');

        try {
            if (! $this->connection->setAttribute($attribute, $queryId)) {
                throw DriverException::create('Could not set the ClickHouse query ID.', 'HY000');
            }
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }
    }

    public function getQueryId(): string
    {
        $attribute = self::nativeAttribute('PDO::CLICKHOUSE_ATTR_QUERY_ID');

        try {
            $queryId = $this->connection->getAttribute($attribute);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }

        return is_string($queryId) ? $queryId : '';
    }

    /**
     * @return array{query_id: string, rows: int|string, bytes: int|string, total_rows: int|string, written_rows: int|string, written_bytes: int|string}
     */
    public function getLastQueryStats(): array
    {
        $attribute = self::nativeAttribute('PDO::CLICKHOUSE_ATTR_QUERY_STATS');

        try {
            /** @var array{query_id: string, rows: int|string, bytes: int|string, total_rows: int|string, written_rows: int|string, written_bytes: int|string} $stats */
            $stats = $this->connection->getAttribute($attribute);

            return $stats;
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }
    }

    /**
     * @param  array<string, bool|float|int|string|null>|null  $settings
     */
    public function insertBlock(string $table, Block $block, ?array $settings = null): int
    {
        if (! function_exists('pdo_clickhouse_insert_block')) {
            throw new LogicException(
                'Native block inserts require ext-pdo_clickhouse with pdo_clickhouse_insert_block() support.'
            );
        }

        try {
            return \pdo_clickhouse_insert_block($this->connection, $table, $block, $settings);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }
    }

    private static function nativeAttribute(string $name): int
    {
        if (! defined($name)) {
            throw new LogicException("This operation requires ext-pdo_clickhouse with {$name} support.");
        }

        /** @var int $attribute */
        $attribute = constant($name);

        return $attribute;
    }
}
