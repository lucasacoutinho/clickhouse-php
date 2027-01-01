<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Platforms;

use ClickHouse\DBAL\Platforms\Keywords\ClickHouseKeywords;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class ClickHouseKeywordsTest extends TestCase
{
    public function test_recognizes_click_house_keywords_case_insensitively(): void
    {
        $keywords = new ClickHouseKeywords;

        foreach (['SELECT', 'select', 'Select', 'FROM', 'WHERE', 'PREWHERE', 'SETTINGS', 'FINAL', 'ARRAY', 'JOIN'] as $keyword) {
            self::assertTrue($keywords->isKeyword($keyword), sprintf('Expected %s to be a keyword.', $keyword));
        }

        foreach (['FORMAT', 'SAMPLE', 'UNION', 'ALL', 'DISTINCT', 'GROUP', 'BY', 'ORDER', 'LIMIT', 'WITH', 'ENGINE', 'TTL'] as $keyword) {
            self::assertTrue($keywords->isKeyword($keyword), sprintf('Expected %s to be a keyword.', $keyword));
        }
    }

    public function test_rejects_non_keywords(): void
    {
        $keywords = new ClickHouseKeywords;

        foreach (['users', 'clickhouse', 'customer_id', 'not_a_keyword', ''] as $word) {
            self::assertFalse($keywords->isKeyword($word), sprintf('Expected %s not to be a keyword.', $word));
        }
    }

    public function test_keyword_list_is_uppercase_and_unique(): void
    {
        $keywords = new ClickHouseKeywords;
        $method = new ReflectionMethod(ClickHouseKeywords::class, 'getKeywords');
        $list = $method->invoke($keywords);

        self::assertIsArray($list);
        self::assertNotEmpty($list);
        self::assertSame($list, array_values(array_unique($list)));

        foreach ($list as $keyword) {
            self::assertIsString($keyword);
            self::assertSame(strtoupper($keyword), $keyword);
        }
    }
}
