<?php

declare(strict_types=1);

namespace ClickHouse\DBAL;

use ClickHouse\DBAL\Driver\Connection;
use ClickHouse\DBAL\Driver\DsnBuilder;
use ClickHouse\DBAL\Driver\ExceptionConverter;
use ClickHouse\DBAL\Exception\DriverException;
use ClickHouse\DBAL\Exception\InvalidConfigurationException;
use ClickHouse\DBAL\Platforms\ClickHousePlatform;
use ClickHouse\DBAL\Support\ClickHouseSql;
use Doctrine\DBAL\Driver\API\ExceptionConverter as ExceptionConverterInterface;
use Doctrine\DBAL\Driver as DriverInterface;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\ServerVersionProvider;
use InvalidArgumentException;
use PDO;
use PDOException;
use SensitiveParameter;

final class Driver implements DriverInterface
{
    private int $clusterIndex = 0;

    /**
     * @param  array<string, mixed>  $params
     */
    public function connect(
        #[SensitiveParameter]
        array $params,
    ): Connection {
        $nodes = DsnBuilder::clusterNodes($params);
        if ($nodes === []) {
            return $this->connectNode($params);
        }

        $total = count($nodes);

        for ($attempt = 0; $attempt < $total; $attempt++) {
            $index = ($this->clusterIndex + $attempt) % $total;

            try {
                $connection = $this->connectNode($nodes[$index]);
                $this->clusterIndex = $index;

                return $connection;
            } catch (DriverException $exception) {
                if ($attempt === $total - 1) {
                    $this->clusterIndex = ($this->clusterIndex + 1) % $total;

                    throw $exception;
                }
            }
        }

        throw DriverException::create('All ClickHouse cluster nodes are unreachable.', '08001');
    }

    /**
     * Advance to the next configured cluster node for the next connect() attempt.
     */
    public function rotateClusterNode(): void
    {
        $this->clusterIndex++;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function connectNode(
        #[SensitiveParameter]
        array $params,
    ): Connection {
        $dsn = DsnBuilder::build($params);
        $merged = DsnBuilder::mergedOptions($params);
        $passthroughTransactions = DsnBuilder::transactionMode($params) === 'passthrough';

        $pdoOptions = $this->extractPdoOptions($params, $merged);
        $username = $this->credential($params['user'] ?? $merged['username'] ?? 'default', 'user');
        $password = $this->credential($params['password'] ?? '', 'password');

        try {
            $pdo = new PDO($dsn, $username, $password, $pdoOptions);
        } catch (PDOException $exception) {
            throw DriverException::fromPdoException($exception);
        }

        $connection = new Connection($pdo, $passthroughTransactions);

        $this->applyServerSettings($pdo, $merged);
        $this->applyInitialQueryId($connection, $merged);

        return $connection;
    }

    public function getDatabasePlatform(ServerVersionProvider $versionProvider): AbstractPlatform
    {
        return new ClickHousePlatform;
    }

    public function getExceptionConverter(): ExceptionConverterInterface
    {
        return new ExceptionConverter;
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $merged
     * @return array<int, mixed>
     */
    private function extractPdoOptions(array $params, array $merged): array
    {
        $configured = $params['driverOptions'] ?? [];
        if (! is_array($configured)) {
            throw InvalidConfigurationException::forOption('ClickHouse driverOptions must be an array.');
        }

        /** @var array<int, mixed> $pdoOptions */
        $pdoOptions = [];
        /** @psalm-suppress MixedAssignment Numeric PDO attributes are forwarded to PDO. */
        foreach ($configured as $key => $value) {
            if (is_int($key)) {
                $pdoOptions[$key] = $value;
            }
        }

        $pdoOptions[PDO::ATTR_ERRMODE] = PDO::ERRMODE_EXCEPTION;

        if (isset($merged['timeout']) && $merged['timeout'] !== '') {
            $pdoOptions[PDO::ATTR_TIMEOUT] = DsnBuilder::integer(
                $merged['timeout'],
                'timeout',
                0,
                PHP_INT_MAX,
            );
        }

        if (DsnBuilder::boolean($merged['persistent'] ?? false, 'persistent')) {
            $pdoOptions[PDO::ATTR_PERSISTENT] = true;
        }

        return $pdoOptions;
    }

    private function credential(mixed $value, string $label): string
    {
        if ($value === null) {
            return '';
        }

        if (! is_string($value)) {
            throw InvalidConfigurationException::forOption(
                "ClickHouse {$label} must be a string or null."
            );
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $merged
     *
     * @psalm-suppress MixedAssignment Each setting value is validated by ClickHouseSql::literal.
     */
    private function applyServerSettings(PDO $pdo, array $merged): void
    {
        if (! array_key_exists('settings', $merged) || $merged['settings'] === null) {
            return;
        }

        $settings = $merged['settings'];
        if (! is_array($settings)) {
            throw InvalidConfigurationException::forOption('ClickHouse settings must be an array.');
        }

        foreach ($settings as $name => $value) {
            if (! is_string($name)) {
                throw InvalidConfigurationException::forOption('ClickHouse setting names must be strings.');
            }

            try {
                $settingName = ClickHouseSql::settingName($name);
                ClickHouseSql::literal($value, "setting {$settingName}");
            } catch (InvalidArgumentException $exception) {
                throw InvalidConfigurationException::forOption($exception->getMessage());
            }

            try {
                $pdo->prepare("SET {$settingName} = ?")->execute([$value]);
            } catch (PDOException $exception) {
                throw DriverException::fromPdoException($exception);
            }
        }
    }

    /** @param array<string, mixed> $merged */
    private function applyInitialQueryId(Connection $connection, array $merged): void
    {
        if (! array_key_exists('query_id', $merged) || $merged['query_id'] === null || $merged['query_id'] === '') {
            return;
        }

        if (! is_string($merged['query_id'])) {
            throw InvalidConfigurationException::forOption('ClickHouse query_id must be a string.');
        }

        $connection->setQueryId($merged['query_id']);
    }
}
