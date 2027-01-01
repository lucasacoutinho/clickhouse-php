<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Driver;

use ClickHouse\DBAL\Exception\DriverException;
use Doctrine\DBAL\Driver\Result as ResultInterface;
use Doctrine\DBAL\Exception\InvalidColumnIndex;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use ValueError;

final class Result implements ResultInterface
{
    /** @param PDOStatement<mixed> $statement */
    public function __construct(private readonly PDOStatement $statement) {}

    /** @return list<mixed>|false */
    public function fetchNumeric(): array|false
    {
        /** @var list<mixed>|false $row */
        $row = $this->fetch(PDO::FETCH_NUM);

        return $row;
    }

    /** @return array<string, mixed>|false */
    public function fetchAssociative(): array|false
    {
        /** @var array<string, mixed>|false $row */
        $row = $this->fetch(PDO::FETCH_ASSOC);

        return $row;
    }

    public function fetchOne(): mixed
    {
        return $this->fetch(PDO::FETCH_COLUMN);
    }

    /** @return list<list<mixed>> */
    public function fetchAllNumeric(): array
    {
        /** @var list<list<mixed>> $rows */
        $rows = $this->fetchAll(PDO::FETCH_NUM);

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function fetchAllAssociative(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /** @return list<mixed> */
    public function fetchFirstColumn(): array
    {
        return $this->fetchAll(PDO::FETCH_COLUMN);
    }

    public function rowCount(): int
    {
        try {
            return $this->statement->rowCount();
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }
    }

    public function columnCount(): int
    {
        try {
            return $this->statement->columnCount();
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }
    }

    public function getColumnName(int $index): string
    {
        $meta = $this->getColumnMeta($index);
        if (! isset($meta['name']) || ! is_string($meta['name'])) {
            throw InvalidColumnIndex::new($index);
        }

        return $meta['name'];
    }

    public function getColumnNativeType(int $index): ?string
    {
        $meta = $this->getColumnMeta($index);

        return isset($meta['native_type']) && is_string($meta['native_type'])
            ? $meta['native_type']
            : null;
    }

    /**
     * @return array{query_id: string, rows: int|string, bytes: int|string, total_rows: int|string, written_rows: int|string, written_bytes: int|string}
     */
    public function getQueryStats(): array
    {
        if (! defined('PDO::CLICKHOUSE_ATTR_QUERY_STATS')) {
            throw new LogicException(
                'Reading query stats requires ext-pdo_clickhouse with PDO::CLICKHOUSE_ATTR_QUERY_STATS support.'
            );
        }

        /** @var int $attribute */
        $attribute = constant('PDO::CLICKHOUSE_ATTR_QUERY_STATS');

        try {
            /** @var array{query_id: string, rows: int|string, bytes: int|string, total_rows: int|string, written_rows: int|string, written_bytes: int|string} $stats */
            $stats = $this->statement->getAttribute($attribute);

            return $stats;
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }
    }

    public function free(): void
    {
        $this->statement->closeCursor();
    }

    /** @return array<array-key, mixed> */
    private function getColumnMeta(int $index): array
    {
        try {
            $meta = $this->statement->getColumnMeta($index);
        } catch (ValueError $exception) {
            throw InvalidColumnIndex::new($index, $exception);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }

        if ($meta === false) {
            throw InvalidColumnIndex::new($index);
        }

        return $meta;
    }

    private function fetch(int $mode): mixed
    {
        try {
            return $this->statement->fetch($mode);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }
    }

    /** @return list<mixed> */
    private function fetchAll(int $mode): array
    {
        try {
            /** @var list<mixed> $rows */
            $rows = $this->statement->fetchAll($mode);

            return $rows;
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }
    }
}
