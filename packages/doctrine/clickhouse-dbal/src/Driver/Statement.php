<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Driver;

use ClickHouse\DBAL\Exception\DriverException;
use Doctrine\DBAL\Driver\Statement as StatementInterface;
use Doctrine\DBAL\ParameterType;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;

final class Statement implements StatementInterface
{
    /** @param PDOStatement<mixed> $statement */
    public function __construct(private readonly PDOStatement $statement) {}

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $pdoType = $this->convertParameterType($type);

        try {
            $this->statement->bindValue($param, $value, $pdoType);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }
    }

    public function execute(): Result
    {
        try {
            $this->statement->execute();
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }

        return new Result($this->statement);
    }

    public function isStreaming(): bool
    {
        if (! defined('PDO::CLICKHOUSE_ATTR_STREAMING')) {
            return false;
        }

        /** @var int $attribute */
        $attribute = constant('PDO::CLICKHOUSE_ATTR_STREAMING');

        try {
            return (bool) $this->statement->getAttribute($attribute);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }
    }

    public function getQueryId(): string
    {
        if (! defined('PDO::CLICKHOUSE_ATTR_QUERY_ID')) {
            throw new LogicException(
                'Reading query IDs requires ext-pdo_clickhouse with PDO::CLICKHOUSE_ATTR_QUERY_ID support.'
            );
        }

        /** @var int $attribute */
        $attribute = constant('PDO::CLICKHOUSE_ATTR_QUERY_ID');

        try {
            /** @psalm-suppress MixedAssignment PDOStatement::getAttribute returns mixed. */
            $queryId = $this->statement->getAttribute($attribute);

            return is_string($queryId) ? $queryId : '';
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }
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

    /** @return PDO::PARAM_* */
    private function convertParameterType(ParameterType $type): int
    {
        return match ($type) {
            ParameterType::NULL => PDO::PARAM_NULL,
            ParameterType::INTEGER => PDO::PARAM_INT,
            ParameterType::STRING,
            ParameterType::ASCII => PDO::PARAM_STR,
            ParameterType::BINARY,
            ParameterType::LARGE_OBJECT => PDO::PARAM_LOB,
            ParameterType::BOOLEAN => PDO::PARAM_BOOL,
        };
    }
}
