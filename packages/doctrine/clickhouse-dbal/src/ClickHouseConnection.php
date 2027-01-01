<?php

declare(strict_types=1);

namespace ClickHouse\DBAL;

use ClickHouse\DBAL\Driver\DsnBuilder;
use ClickHouse\DBAL\Exception\DriverException;
use ClickHouse\DBAL\Exception\TransactionsNotSupportedException;
use ClickHouse\DBAL\Query\ClickHouseQueryBuilder;
use ClickHouse\DBAL\Support\ClickHouseSql;
use ClickHouse\DBAL\Support\ClickHouseValue;
use ClickHouse\DBAL\Support\InsertRows;
use ClickHouse\Driver\Block;
use ClickHouse\Driver\Column;
use Closure;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException as DbalDriverException;
use Doctrine\DBAL\Exception\ParseError;
use Doctrine\DBAL\ExpandArrayParameters;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\SQL\Parser\Exception as ParserException;
use Doctrine\DBAL\Types\Type;
use Generator;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * ClickHouse DBAL connection wrapper with native streaming cursors, query IDs,
 * query statistics, native block inserts, and ClickHouse mutation helpers.
 *
 * @api
 *
 * @phpstan-import-type WrapperParameterTypeArray from Connection
 */
class ClickHouseConnection extends Connection
{
    /** @var array{retries: int, backoffMs: int, retryWrites: bool}|null */
    private ?array $retryConfigCache = null;

    private ?int $clusterNodeCountCache = null;

    public function createQueryBuilder(): ClickHouseQueryBuilder
    {
        return new ClickHouseQueryBuilder($this);
    }

    /**
     * Execute a query with optional retry and cluster failover on lost connections.
     *
     * @param  list<mixed>|array<string, mixed>  $params
     * @param  WrapperParameterTypeArray  $types
     */
    public function executeQuery(
        string $sql,
        array $params = [],
        array $types = [],
        ?QueryCacheProfile $qcp = null,
    ): Result {
        return $this->runWithRetries(
            $sql,
            fn (): Result => parent::executeQuery($sql, $params, $types, $qcp),
        );
    }

    /**
     * Execute a statement with optional retry and cluster failover on lost connections.
     *
     * @param  list<mixed>|array<string, mixed>  $params
     * @param  WrapperParameterTypeArray  $types
     * @return int|numeric-string
     */
    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        return $this->runWithRetries(
            $sql,
            fn (): int|string => parent::executeStatement($sql, $params, $types),
        );
    }

    /**
     * Insert a single row, honoring Type::convertToDatabaseValueSQL() for ClickHouse
     * types such as Point, Ring, Polygon, and MultiPolygon.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int<0, max>, string|ParameterType|Type>|array<string, string|ParameterType|Type>  $types
     * @return int|numeric-string
     */
    public function insert(string $table, array $data, array $types = []): int|string
    {
        if ($data === []) {
            return $this->executeStatement('INSERT INTO '.$table.' () VALUES ()');
        }

        $columns = [];
        $values = [];
        $placeholders = [];
        $platform = $this->getDatabasePlatform();
        $typeProvider = $this->getConfiguration()->getTypeProvider();
        $namedTypes = $types !== [] && is_string(array_key_first($types));
        $position = 0;

        /** @psalm-suppress MixedAssignment Row values are forwarded directly to executeStatement(). */
        foreach ($data as $columnName => $value) {
            $columns[] = $columnName;
            $values[] = $value;

            $type = $namedTypes ? ($types[$columnName] ?? null) : ($types[$position] ?? null);
            $placeholder = '?';

            if (is_string($type)) {
                $type = $typeProvider->get($type);
            }

            if ($type instanceof Type) {
                $placeholder = $type->convertToDatabaseValueSQL('?', $platform);
            }

            $placeholders[] = $placeholder;
            $position++;
        }

        return $this->executeStatement(
            'INSERT INTO '.$table.' ('.implode(', ', $columns).') VALUES ('.implode(', ', $placeholders).')',
            $values,
            $this->orderTypes($columns, $types),
        );
    }

    /**
     * Insert rows in chunked multi-row SQL VALUES batches, with optional ClickHouse
     * async_insert and per-query SETTINGS support.
     *
     * @param  iterable<array-key, mixed>  $rows  Single row or iterable of associative row arrays.
     * @param  array<string, bool|float|int|string|null>  $settings
     */
    public function insertBatch(
        string $table,
        iterable $rows,
        int $chunkSize = 10_000,
        bool $async = false,
        bool $waitForAsync = true,
        array $settings = [],
    ): int {
        $effectiveSettings = $settings;
        if ($async) {
            $effectiveSettings['async_insert'] = 1;
            $effectiveSettings['wait_for_async_insert'] = $waitForAsync ? 1 : 0;
        }

        $settingsSql = '';
        if ($effectiveSettings !== []) {
            $pairs = [];
            foreach ($effectiveSettings as $name => $value) {
                $validName = ClickHouseSql::settingName($name);
                $pairs[] = sprintf('%s = %s', $validName, ClickHouseSql::literal($value, "insert setting {$validName}"));
            }
            $settingsSql = ' SETTINGS '.implode(', ', $pairs);
        }

        $written = 0;
        foreach (InsertRows::batchChunks($rows, $chunkSize) as $chunk) {
            $columns = array_keys($chunk[0]);
            $quotedColumns = implode(
                ', ',
                array_map(
                    static fn (string $column): string => ClickHouseSql::quoteIdentifier($column, 'column name'),
                    $columns,
                ),
            );

            $tuples = '';
            foreach ($chunk as $row) {
                $tuple = '';
                foreach ($columns as $index => $column) {
                    /** @psalm-suppress MixedAssignment Cell value is encoded via fast scalar path or ClickHouseValue::literal(). */
                    $value = $row[$column];
                    if (is_int($value)) {
                        $literal = (string) $value;
                    } elseif (is_string($value)) {
                        $literal = ClickHouseSql::quoteString($value);
                    } elseif (is_float($value)) {
                        if (! is_finite($value)) {
                            throw new InvalidArgumentException(
                                'Invalid ClickHouse value: non-finite numbers are not supported.'
                            );
                        }
                        $literal = var_export($value, true);
                    } elseif (is_bool($value)) {
                        $literal = $value ? '1' : '0';
                    } elseif ($value === null) {
                        $literal = 'NULL';
                    } else {
                        $literal = ClickHouseValue::literal($value);
                    }
                    $tuple .= ($index === 0 ? '(' : ',').$literal;
                }
                $tuples .= ($tuples === '' ? '' : ',').$tuple.')';
            }

            $this->executeStatement(
                sprintf('INSERT INTO %s (%s)%s VALUES %s', $table, $quotedColumns, $settingsSql, $tuples),
            );

            $written += count($chunk);
        }

        return $written;
    }

    /**
     * Check ClickHouse server connectivity with a lightweight ping query.
     */
    public function ping(): bool
    {
        try {
            return in_array($this->fetchOne('SELECT 1'), [1, '1'], true);
        } catch (ConnectionException|ConnectionLost) {
            $this->close();

            return false;
        }
    }

    /**
     * Execute a callback with scoped ClickHouse session settings, restoring previous
     * setting values when the callback exits.
     *
     * @template TResult
     *
     * @param  array<string, bool|float|int|string|null>  $settings
     * @param  Closure(static): TResult  $callback
     * @return TResult
     */
    public function withSettings(array $settings, Closure $callback): mixed
    {
        if ($settings === []) {
            return $callback($this);
        }

        $validated = [];
        foreach ($settings as $name => $value) {
            $validName = ClickHouseSql::settingName($name);
            ClickHouseSql::literal($value, "setting {$validName}");
            $validated[$validName] = $value;
        }

        /** @var array<string, mixed> $previous */
        $previous = [];
        foreach (array_keys($validated) as $name) {
            /** @psalm-suppress MixedAssignment ClickHouse getSetting() returns the typed setting value. */
            $previous[$name] = $this->fetchOne('SELECT getSetting(?)', [$name]);
        }

        foreach ($validated as $name => $value) {
            $this->executeStatement("SET {$name} = ?", [$value]);
        }

        $restoreFailure = null;
        try {
            $result = $callback($this);
        } finally {
            try {
                if ($this->isConnected()) {
                    /** @psalm-suppress MixedAssignment Restore exact value read from ClickHouse getSetting(). */
                    foreach ($previous as $name => $oldValue) {
                        $this->executeStatement("SET {$name} = ?", [$oldValue]);
                    }
                }
            } catch (Throwable $exception) {
                $restoreFailure = $exception;
            }
        }

        if ($restoreFailure !== null) {
            throw $restoreFailure;
        }

        return $result;
    }

    /**
     * Run `OPTIMIZE TABLE` on a ClickHouse table.
     */
    public function optimizeTable(
        string $table,
        bool $final = false,
        bool $deduplicate = false,
        ?string $partition = null,
        ?string $onCluster = null,
    ): void {
        $sql = 'OPTIMIZE TABLE '.$table;

        if ($onCluster !== null && $onCluster !== '') {
            $sql .= ' ON CLUSTER '.ClickHouseSql::quoteIdentifier($onCluster, 'cluster name');
        }

        if ($partition !== null) {
            $sql .= ' PARTITION '.ClickHouseSql::quoteString($partition);
        }

        if ($final) {
            $sql .= ' FINAL';
        }

        if ($deduplicate) {
            $sql .= ' DEDUPLICATE';
        }

        $this->executeStatement($sql);
    }

    /**
     * Run `ALTER TABLE ... DROP PARTITION` on a ClickHouse table.
     */
    public function dropPartition(string $table, string $partition, ?string $onCluster = null): void
    {
        $sql = 'ALTER TABLE '.$table;

        if ($onCluster !== null && $onCluster !== '') {
            $sql .= ' ON CLUSTER '.ClickHouseSql::quoteIdentifier($onCluster, 'cluster name');
        }

        $sql .= ' DROP PARTITION '.ClickHouseSql::quoteString($partition);

        $this->executeStatement($sql);
    }

    /**
     * Stream result rows as associative arrays using pdo_clickhouse's native
     * single-block cursor mode, bypassing buffered result limits.
     *
     * @param  list<mixed>|array<string, mixed>  $params
     * @param  WrapperParameterTypeArray  $types
     * @return Generator<int, array<string, mixed>>
     */
    public function streamAssociative(
        string $sql,
        array $params = [],
        array $types = [],
        ?string $queryId = null,
    ): Generator {
        $statement = $this->executeStreamingStatement($sql, $params, $types, $queryId);

        try {
            while (true) {
                /** @var array<string, mixed>|false $row */
                $row = $statement->fetch(PDO::FETCH_ASSOC);
                if ($row === false) {
                    return;
                }

                yield $row;
            }
        } catch (PDOException $exception) {
            throw $this->convertClickHouseException(
                DriverException::fromPdoException($exception),
                new Query($sql, $params, $types),
            );
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * Stream result rows as numeric arrays using pdo_clickhouse's native
     * single-block cursor mode, bypassing buffered result limits.
     *
     * @param  list<mixed>|array<string, mixed>  $params
     * @param  WrapperParameterTypeArray  $types
     * @return Generator<int, list<mixed>>
     */
    public function streamNumeric(
        string $sql,
        array $params = [],
        array $types = [],
        ?string $queryId = null,
    ): Generator {
        $statement = $this->executeStreamingStatement($sql, $params, $types, $queryId);

        try {
            while (true) {
                /** @var list<mixed>|false $row */
                $row = $statement->fetch(PDO::FETCH_NUM);
                if ($row === false) {
                    return;
                }

                yield $row;
            }
        } catch (PDOException $exception) {
            throw $this->convertClickHouseException(
                DriverException::fromPdoException($exception),
                new Query($sql, $params, $types),
            );
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * Set a default ClickHouse query ID on the active native PDO handle.
     */
    public function setQueryId(string $queryId): void
    {
        $pdo = $this->getNativePdo();
        $attribute = self::nativeAttribute('PDO::CLICKHOUSE_ATTR_QUERY_ID');

        try {
            if (! $pdo->setAttribute($attribute, $queryId)) {
                throw $this->convertClickHouseException(
                    DriverException::create('Could not set the ClickHouse query ID.', 'HY000')
                );
            }
        } catch (PDOException $exception) {
            throw $this->convertClickHouseException(DriverException::fromPdoException($exception));
        }
    }

    /**
     * Get the current ClickHouse query ID configured on the native PDO handle.
     */
    public function getQueryId(): string
    {
        $pdo = $this->getNativePdo();
        $attribute = self::nativeAttribute('PDO::CLICKHOUSE_ATTR_QUERY_ID');

        try {
            $value = $pdo->getAttribute($attribute);
        } catch (PDOException $exception) {
            throw $this->convertClickHouseException(DriverException::fromPdoException($exception));
        }

        return is_string($value) ? $value : '';
    }

    /**
     * Execute a callback with a scoped ClickHouse query ID, restoring the
     * previous query ID when the callback exits.
     *
     * @template TResult
     *
     * @param  Closure(static): TResult  $callback
     * @return TResult
     */
    public function withQueryId(string $queryId, Closure $callback): mixed
    {
        $previous = $this->getQueryId();
        $this->setQueryId($queryId);

        $restoreFailure = null;

        try {
            $result = $callback($this);
        } finally {
            try {
                if ($this->isConnected()) {
                    $this->setQueryId($previous);
                }
            } catch (Throwable $exception) {
                $restoreFailure = $exception;
            }
        }

        if ($restoreFailure !== null) {
            throw $restoreFailure;
        }

        return $result;
    }

    /**
     * Read execution statistics for the most recent query on the native PDO handle.
     *
     * @return array{query_id: string, rows: int|string, bytes: int|string, total_rows: int|string, written_rows: int|string, written_bytes: int|string}
     */
    public function lastQueryStats(): array
    {
        $pdo = $this->getNativePdo();
        $attribute = self::nativeAttribute('PDO::CLICKHOUSE_ATTR_QUERY_STATS');

        try {
            /** @var array{query_id: string, rows: int|string, bytes: int|string, total_rows: int|string, written_rows: int|string, written_bytes: int|string} $stats */
            $stats = $pdo->getAttribute($attribute);

            return $stats;
        } catch (PDOException $exception) {
            throw $this->convertClickHouseException(DriverException::fromPdoException($exception));
        }
    }

    /**
     * Insert rows over the active PDO session using ext-clickhouse native binary blocks.
     *
     * @param  array<string, string>  $types  Map of column name => ClickHouse native type name.
     * @param  iterable<array-key, mixed>  $rows  Single row or iterable of row arrays.
     * @param  array<string, bool|float|int|string|null>|null  $settings
     */
    public function insertNativeBlock(
        string $table,
        array $types,
        iterable $rows,
        int $chunkSize = 10_000,
        ?array $settings = null,
    ): int {
        if (
            ! class_exists(Block::class)
            || ! class_exists(Column::class)
            || ! function_exists('pdo_clickhouse_insert_block')
        ) {
            throw new LogicException(
                'Native block inserts require ext-clickhouse and ext-pdo_clickhouse with pdo_clickhouse_insert_block() support.'
            );
        }

        $pdo = $this->getNativePdo();
        $written = 0;

        foreach (InsertRows::chunks($rows, $chunkSize, $types) as $chunk) {
            $block = new Block;
            foreach ($types as $name => $typeName) {
                $block->appendColumn($name, Column::create($typeName, array_column($chunk, $name)));
            }

            try {
                $written += \pdo_clickhouse_insert_block($pdo, $table, $block, $settings);
            } catch (PDOException $exception) {
                throw $this->convertClickHouseException(DriverException::fromPdoException($exception));
            }
        }

        return $written;
    }

    /**
     * Execute a ClickHouse mutation UPDATE (`ALTER TABLE ... UPDATE ... WHERE ...`).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $criteria
     * @param  array<int<0, max>, string|ParameterType|Type>|array<string, string|ParameterType|Type>  $types
     * @return int|numeric-string
     */
    public function update(string $table, array $data, array $criteria = [], array $types = []): int|string
    {
        return $this->updateMutation($table, $data, $criteria, $types, false);
    }

    /**
     * Execute a ClickHouse `ALTER TABLE ... UPDATE` mutation with optional synchronous wait.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $criteria
     * @param  array<int<0, max>, string|ParameterType|Type>|array<string, string|ParameterType|Type>  $types
     * @return int|numeric-string
     */
    public function updateMutation(
        string $table,
        array $data,
        array $criteria = [],
        array $types = [],
        bool $sync = false,
        ?string $partition = null,
    ): int|string {
        if ($data === []) {
            throw new InvalidArgumentException('ClickHouse UPDATE requires at least one column assignment.');
        }

        $columns = [];
        $values = [];
        $assignments = [];

        /** @psalm-suppress MixedAssignment Bound values are passed straight to executeStatement(). */
        foreach ($data as $columnName => $value) {
            $columns[] = $columnName;
            $values[] = $value;
            $assignments[] = $columnName.' = ?';
        }

        [$criteriaColumns, $criteriaValues, $conditions] = $this->buildCriteria($criteria);
        $columns = array_merge($columns, $criteriaColumns);
        $values = array_merge($values, $criteriaValues);

        $orderedTypes = $this->orderTypes($columns, $types);

        $sql = 'ALTER TABLE '.$table.' UPDATE '.implode(', ', $assignments);

        if ($partition !== null) {
            $sql .= ' IN PARTITION '.ClickHouseSql::quoteString($partition);
        }

        $sql .= ' WHERE '.($conditions !== [] ? implode(' AND ', $conditions) : '1');

        if ($sync) {
            $sql .= ' SETTINGS mutations_sync = 1';
        }

        return $this->executeStatement($sql, $values, $orderedTypes);
    }

    /**
     * Execute a ClickHouse lightweight `DELETE FROM ... WHERE ...`.
     *
     * @param  array<string, mixed>  $criteria
     * @param  array<int<0, max>, string|ParameterType|Type>|array<string, string|ParameterType|Type>  $types
     * @return int|numeric-string
     */
    public function delete(string $table, array $criteria = [], array $types = []): int|string
    {
        [$columns, $values, $conditions] = $this->buildCriteria($criteria);
        $orderedTypes = $this->orderTypes($columns, $types);

        $sql = 'DELETE FROM '.$table.' WHERE '.($conditions !== [] ? implode(' AND ', $conditions) : '1');

        return $this->executeStatement($sql, $values, $orderedTypes);
    }

    /**
     * Execute a classic ClickHouse `ALTER TABLE ... DELETE` mutation with optional synchronous wait.
     *
     * @param  array<string, mixed>  $criteria
     * @param  array<int<0, max>, string|ParameterType|Type>|array<string, string|ParameterType|Type>  $types
     * @return int|numeric-string
     */
    public function deleteMutation(
        string $table,
        array $criteria = [],
        array $types = [],
        bool $sync = false,
        ?string $partition = null,
    ): int|string {
        [$columns, $values, $conditions] = $this->buildCriteria($criteria);
        $orderedTypes = $this->orderTypes($columns, $types);

        $sql = 'ALTER TABLE '.$table.' DELETE';

        if ($partition !== null) {
            $sql .= ' IN PARTITION '.ClickHouseSql::quoteString($partition);
        }

        $sql .= ' WHERE '.($conditions !== [] ? implode(' AND ', $conditions) : '1');

        if ($sync) {
            $sql .= ' SETTINGS mutations_sync = 1';
        }

        return $this->executeStatement($sql, $values, $orderedTypes);
    }

    public function setAutoCommit(bool $autoCommit): void
    {
        if (! $autoCommit) {
            throw TransactionsNotSupportedException::make('Disabling auto-commit');
        }
    }

    public function beginTransaction(): void
    {
        $this->ensureTransactionPassthrough('Transactions');
    }

    public function commit(): void
    {
        $this->ensureTransactionPassthrough('Transaction commits');
    }

    public function rollBack(): void
    {
        $this->ensureTransactionPassthrough('Transaction rollbacks');
    }

    /**
     * ClickHouse has no SQL transactions. In passthrough mode, runs the
     * callback immediately without BEGIN, COMMIT, rollback, or atomicity.
     *
     * @template T
     *
     * @param  Closure(self): T  $func
     * @return T
     */
    public function transactional(Closure $func): mixed
    {
        $this->ensureTransactionPassthrough('Transactions');

        return $func($this);
    }

    private function ensureTransactionPassthrough(string $operation): void
    {
        /** @psalm-suppress InternalMethod Connection wrapper reads its configured params. */
        $params = $this->getParams();

        if (DsnBuilder::transactionMode($params) !== 'passthrough') {
            throw TransactionsNotSupportedException::make($operation);
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    private function runWithRetries(string $sql, Closure $operation): mixed
    {
        if ($this->retryConfigCache === null || $this->clusterNodeCountCache === null) {
            /** @psalm-suppress InternalMethod Connection wrapper reads its configured params. */
            $params = $this->getParams();
            $this->retryConfigCache = DsnBuilder::retryConfig($params);
            $this->clusterNodeCountCache = count(DsnBuilder::clusterNodes($params));
        }

        $retryConfig = $this->retryConfigCache;
        $maxRetries = $this->clusterNodeCountCache > 0
            ? max($retryConfig['retries'], $this->clusterNodeCountCache - 1)
            : $retryConfig['retries'];

        if ($maxRetries === 0) {
            return $operation();
        }

        $attempt = 0;

        while (true) {
            try {
                return $operation();
            } catch (ConnectionLost $exception) {
                $attempt++;
                if ($attempt > $maxRetries || ! self::queryMayBeRetried($sql, $retryConfig['retryWrites'])) {
                    throw $exception;
                }

                $this->close();
                $driver = $this->getDriver();
                if ($driver instanceof Driver) {
                    $driver->rotateClusterNode();
                }

                self::sleepBackoff($attempt, $retryConfig['backoffMs']);
            }
        }
    }

    private static function queryMayBeRetried(string $sql, bool $retryWrites): bool
    {
        if ($retryWrites) {
            return true;
        }

        $trimmed = self::stripLeadingSqlTrivia($sql);

        return preg_match('/\A(?:SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|EXISTS)\b/i', $trimmed) === 1;
    }

    private static function stripLeadingSqlTrivia(string $sql): string
    {
        do {
            $previous = $sql;
            $sql = ltrim($sql);
            $sql = preg_replace('/\A\/\*.*?\*\//s', '', $sql) ?? $sql;
            $sql = preg_replace('/\A(?:--|#)[^\r\n]*(?:\r\n|\r|\n|$)/', '', $sql) ?? $sql;
        } while ($sql !== $previous);

        return ltrim($sql, " \t\n\r\0\x0B(");
    }

    private static function sleepBackoff(int $attempt, int $baseBackoffMs): void
    {
        if ($baseBackoffMs <= 0) {
            return;
        }

        $delayMs = $baseBackoffMs;
        for ($i = 1; $i < $attempt && $delayMs < 5000; $i++) {
            $delayMs *= 2;
        }

        usleep(min(5000, $delayMs) * 1000);
    }

    /**
     * @param  list<mixed>|array<string, mixed>  $params
     * @param  WrapperParameterTypeArray  $types
     * @return PDOStatement<mixed>
     */
    private function executeStreamingStatement(
        string $sql,
        array $params,
        array $types,
        ?string $queryId,
    ): PDOStatement {
        $pdo = $this->getNativePdo();
        [$sql, $params, $types] = $this->expandStreamingParameters($sql, $params, $types);
        $options = [
            self::nativeAttribute('PDO::CLICKHOUSE_ATTR_STREAMING') => true,
        ];

        if ($queryId !== null) {
            $options[self::nativeAttribute('PDO::CLICKHOUSE_ATTR_QUERY_ID')] = $queryId;
        }

        try {
            $statement = $pdo->prepare($sql, $options);
            $this->bindPdoParameters($statement, $params, $types);
            $statement->execute();
        } catch (PDOException $exception) {
            throw $this->convertClickHouseException(
                DriverException::fromPdoException($exception),
                new Query($sql, $params, $types),
            );
        }

        return $statement;
    }

    /**
     * @param  list<mixed>|array<string, mixed>  $params
     * @param  WrapperParameterTypeArray  $types
     * @return array{0: string, 1: list<mixed>|array<string, mixed>, 2: WrapperParameterTypeArray}
     */
    private function expandStreamingParameters(string $sql, array $params, array $types): array
    {
        if ($params === []) {
            return [$sql, $params, $types];
        }

        $needsConversion = is_string(array_key_first($params));
        if (! $needsConversion) {
            foreach ($types as $type) {
                if ($type instanceof ArrayParameterType) {
                    $needsConversion = true;
                    break;
                }
            }
        }

        if (! $needsConversion) {
            return [$sql, $params, $types];
        }

        $visitor = new ExpandArrayParameters($params, $types);

        try {
            /** @psalm-suppress InternalMethod DBAL's SQL parser is the canonical ArrayParameterType expander. */
            $this->getDatabasePlatform()->createSQLParser()->parse($sql, $visitor);
        } catch (ParserException $exception) {
            /** @psalm-suppress InternalClass, InternalMethod Mirror Connection::expandArrayParameters(). */
            throw ParseError::fromParserException($exception);
        }

        return [
            $visitor->getSQL(),
            $visitor->getParameters(),
            $visitor->getTypes(),
        ];
    }

    /**
     * @param  PDOStatement<mixed>  $statement
     * @param  list<mixed>|array<string, mixed>  $params
     * @param  WrapperParameterTypeArray  $types
     *
     * @psalm-suppress MixedAssignment Bound values are passed straight to PDOStatement::bindValue().
     */
    private function bindPdoParameters(PDOStatement $statement, array $params, array $types): void
    {
        if ($params === []) {
            return;
        }

        $isPositional = is_int(array_key_first($params));
        $position = 1;

        foreach ($params as $key => $value) {
            $bindingType = ParameterType::STRING;

            if (array_key_exists($key, $types)) {
                $type = $types[$key];
                if (is_string($type)) {
                    $type = $this->getConfiguration()->getTypeProvider()->get($type);
                }

                if ($type instanceof Type) {
                    $value = $type->convertToDatabaseValue($value, $this->getDatabasePlatform());
                    $bindingType = $type->getBindingType();
                } elseif ($type instanceof ParameterType) {
                    $bindingType = $type;
                }
            }

            $pdoType = match ($bindingType) {
                ParameterType::NULL => PDO::PARAM_NULL,
                ParameterType::INTEGER => PDO::PARAM_INT,
                ParameterType::STRING,
                ParameterType::ASCII => PDO::PARAM_STR,
                ParameterType::BINARY,
                ParameterType::LARGE_OBJECT => PDO::PARAM_LOB,
                ParameterType::BOOLEAN => PDO::PARAM_BOOL,
            };

            $statement->bindValue($isPositional ? $position : (string) $key, $value, $pdoType);
            $position++;
        }
    }

    private function getNativePdo(): PDO
    {
        $native = $this->getNativeConnection();
        if (! $native instanceof PDO) {
            throw new LogicException('ClickHouseConnection requires a PDO native connection.');
        }

        return $native;
    }

    /**
     * @param  array<string, mixed>  $criteria
     * @return array{0: list<string>, 1: list<mixed>, 2: list<string>}
     *
     * @psalm-suppress MixedAssignment Criteria values are forwarded to executeStatement().
     */
    private function buildCriteria(array $criteria): array
    {
        $columns = [];
        $values = [];
        $conditions = [];

        foreach ($criteria as $columnName => $value) {
            if ($value === null) {
                $conditions[] = $columnName.' IS NULL';

                continue;
            }

            $columns[] = $columnName;
            $values[] = $value;
            $conditions[] = $columnName.' = ?';
        }

        return [$columns, $values, $conditions];
    }

    /**
     * @param  list<string>  $columns
     * @param  array<int<0, max>, string|ParameterType|Type>|array<string, string|ParameterType|Type>  $types
     * @return array<int<0, max>, string|ParameterType|Type>
     */
    private function orderTypes(array $columns, array $types): array
    {
        if ($types === [] || ! is_string(array_key_first($types))) {
            /** @var array<int<0, max>, string|ParameterType|Type> $types */
            return $types;
        }

        $ordered = [];
        foreach ($columns as $columnName) {
            $ordered[] = $types[$columnName] ?? ParameterType::STRING;
        }

        return $ordered;
    }

    private function convertClickHouseException(
        DriverExceptionInterface $driverException,
        ?Query $query = null,
    ): DbalDriverException {
        $converted = $this->getDriver()->getExceptionConverter()->convert($driverException, $query);

        if ($converted instanceof ConnectionLost) {
            $this->close();
        }

        return $converted;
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
