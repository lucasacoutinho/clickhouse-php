<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Fixtures\Symfony\Service;

use ClickHouse\DBAL\ClickHouseConnection;
use Doctrine\DBAL\ParameterType;

final readonly class EventAnalytics
{
    public function __construct(
        private ClickHouseConnection $clickhouse,
    ) {}

    /** @return list<array<string, mixed>> */
    public function topPaths(int $siteId, int $limit = 20, string $table = 'dbal_test_symfony_events'): array
    {
        return $this->clickhouse->createQueryBuilder()
            ->select('path', 'count() AS views')
            ->from($table)
            ->preWhere('site_id = :siteId')
            ->setParameter('siteId', $siteId, ParameterType::INTEGER)
            ->groupBy('path')
            ->orderBy('views', 'DESC')
            ->setMaxResults($limit)
            ->fetchAllAssociative();
    }

    /** @param iterable<array<string, mixed>> $rows */
    public function ingest(iterable $rows, string $table = 'dbal_test_symfony_events'): int
    {
        return $this->clickhouse->insertNativeBlock(
            $table,
            [
                'id' => 'UUID',
                'site_id' => 'UInt64',
                'path' => 'String',
                'occurred_at' => 'DateTime64(3)',
            ],
            $rows,
            chunkSize: 10_000,
        );
    }
}
