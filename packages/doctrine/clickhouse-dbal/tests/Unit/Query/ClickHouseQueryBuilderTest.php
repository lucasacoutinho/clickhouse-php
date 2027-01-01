<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Query;

use ClickHouse\DBAL\Driver;
use ClickHouse\DBAL\Platforms\ClickHousePlatform;
use ClickHouse\DBAL\Query\ClickHouseQueryBuilder;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\Exception\NotSupported;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ClickHouseQueryBuilderTest extends TestCase
{
    private function builder(): ClickHouseQueryBuilder
    {
        $connection = new Connection(
            ['platform' => new ClickHousePlatform],
            new Driver,
            new Configuration,
        );

        return new ClickHouseQueryBuilder($connection);
    }

    public function test_builds_standard_select_without_click_house_clauses(): void
    {
        $qb = $this->builder()
            ->select('id', 'name')
            ->from('events', 'e')
            ->where('e.id > :id')
            ->orderBy('e.id', 'ASC')
            ->setMaxResults(10)
            ->setFirstResult(5);

        self::assertSame(
            'SELECT id, name FROM events e WHERE e.id > :id ORDER BY e.id ASC LIMIT 10 OFFSET 5',
            $qb->getSQL(),
        );
    }

    public function test_builds_full_click_house_select_pipeline(): void
    {
        $qb = $this->builder()
            ->withScalar('min_score', '100')
            ->select('e.user_id', 'tag', 'count() AS views')
            ->from('events', 'e')
            ->final()
            ->sample(0.1, 0.5)
            ->anyLeftJoin('e', 'users', 'u', using: 'user_id')
            ->leftArrayJoin('e.tags', 'tag')
            ->preWhere('e.occurred_on >= :start')
            ->andPreWhere('e.score >= min_score')
            ->where('u.active = 1')
            ->groupBy('e.user_id', 'tag')
            ->having('views > 5')
            ->orderBy('views', 'DESC')
            ->limitBy(3, ['e.user_id'], offset: 1)
            ->setMaxResults(100)
            ->format('JSONEachRow')
            ->settings(['max_threads' => 8, 'readonly' => 1]);

        self::assertSame(
            'WITH (100) AS min_score '
            .'SELECT e.user_id, tag, count() AS views '
            .'FROM events e FINAL SAMPLE 0.1 OFFSET 0.5 '
            .'ANY LEFT JOIN users u USING (user_id) '
            .'LEFT ARRAY JOIN e.tags AS `tag` '
            .'PREWHERE (e.occurred_on >= :start) AND (e.score >= min_score) '
            .'WHERE u.active = 1 '
            .'GROUP BY e.user_id, tag '
            .'HAVING views > 5 '
            .'ORDER BY views DESC '
            .'LIMIT 1, 3 BY e.user_id '
            .'LIMIT 100 '
            .'FORMAT JSONEachRow '
            .'SETTINGS max_threads = 8, readonly = 1',
            $qb->getSQL(),
        );
    }

    public function test_builds_with_fill_and_interpolate(): void
    {
        $qb = $this->builder()
            ->select('bucket', 'count() AS hits')
            ->from('metrics')
            ->groupBy('bucket')
            ->orderBy('bucket', 'ASC')
            ->withFill(
                from: '0',
                to: '10',
                step: '2',
                interpolate: ['hits' => '0'],
            );

        self::assertSame(
            'SELECT bucket, count() AS hits FROM metrics GROUP BY bucket ORDER BY bucket ASC WITH FILL FROM 0 TO 10 STEP 2 INTERPOLATE (hits AS 0)',
            $qb->getSQL(),
        );
    }

    public function test_builds_global_and_asof_joins_and_recursive_cte(): void
    {
        $qb = $this->builder()
            ->withRecursive('seq', 'SELECT 1 AS n UNION ALL SELECT n + 1 FROM seq WHERE n < 5')
            ->select('q.symbol', 'q.ts', 't.price')
            ->from('quotes', 'q')
            ->asofLeftJoin('q', 'trades', 't', 'q.symbol = t.symbol AND q.ts >= t.ts')
            ->globalInnerJoin('q', 'symbols', 's', 'q.symbol = s.code');

        self::assertSame(
            'WITH RECURSIVE seq AS (SELECT 1 AS n UNION ALL SELECT n + 1 FROM seq WHERE n < 5) '
            .'SELECT q.symbol, q.ts, t.price '
            .'FROM quotes q '
            .'ASOF LEFT JOIN trades t ON q.symbol = t.symbol AND q.ts >= t.ts '
            .'GLOBAL INNER JOIN symbols s ON q.symbol = s.code',
            $qb->getSQL(),
        );
    }

    public function test_insert_and_union_support_settings_and_format(): void
    {
        $insert = $this->builder()
            ->insert('events')
            ->values(['id' => '?', 'name' => '?'])
            ->setting('async_insert', 1)
            ->setting('wait_for_async_insert', 1);

        self::assertSame(
            'INSERT INTO events (id, name) SETTINGS async_insert = 1, wait_for_async_insert = 1 VALUES(?, ?)',
            $insert->getSQL(),
        );

        $union = $this->builder()
            ->union('SELECT 1 AS n')
            ->addUnion('SELECT 2 AS n')
            ->format('TabSeparated')
            ->setting('max_threads', 2);

        self::assertSame(
            '(SELECT 1 AS n) UNION DISTINCT (SELECT 2 AS n) FORMAT TabSeparated SETTINGS max_threads = 2',
            $union->getSQL(),
        );
    }

    public function test_for_update_throws_not_supported(): void
    {
        $qb = $this->builder()
            ->select('id')
            ->from('events')
            ->final()
            ->forUpdate();

        $this->expectException(NotSupported::class);
        $qb->getSQL();
    }

    public function test_with_fill_without_order_by_throws(): void
    {
        $qb = $this->builder()
            ->select('n')
            ->from('numbers(5)')
            ->withFill(from: '0', to: '5', step: '1');

        $this->expectException(InvalidArgumentException::class);
        $qb->getSQL();
    }

    public function test_rejects_invalid_click_house_clause_arguments(): void
    {
        try {
            $this->builder()->sample(0);
            self::fail('Expected InvalidArgumentException for zero sample factor.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            $this->builder()->joinWithModifier('INVALID', 'LEFT', 'a', 'b', 'b');
            self::fail('Expected InvalidArgumentException for invalid join modifier.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            $this->builder()->anyLeftJoin('a', 'b', 'b', 'a.id = b.id', using: 'id');
            self::fail('Expected InvalidArgumentException when specifying both ON and USING.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            $this->builder()->setting('bad;name', 1);
            self::fail('Expected InvalidArgumentException for invalid setting name.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->builder()->arrayJoin('tags; DROP TABLE events');
    }
}
