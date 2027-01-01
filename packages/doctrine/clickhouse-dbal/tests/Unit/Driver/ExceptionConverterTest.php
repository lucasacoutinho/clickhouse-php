<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Driver;

use ClickHouse\DBAL\Driver\ExceptionConverter;
use ClickHouse\DBAL\Exception\DriverException as ClickHouseDriverException;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExceptionConverterTest extends TestCase
{
    /**
     * @param  class-string<DriverException>  $expectedClass
     */
    #[DataProvider('exceptionMappingProvider')]
    public function test_converts_click_house_errors(?string $sqlState, int $code, string $expectedClass): void
    {
        $converter = new ExceptionConverter;
        $driverException = ClickHouseDriverException::create('boom', $sqlState, $code);
        $query = new Query('SELECT 1', [], []);

        $converted = $converter->convert($driverException, $query);

        self::assertInstanceOf($expectedClass, $converted);
        self::assertSame($query, $converted->getQuery());
        self::assertSame($sqlState, $converted->getSQLState());
    }

    public function test_converts_type_mismatch_null_insert_to_not_null_violation(): void
    {
        $converter = new ExceptionConverter;
        $driverException = ClickHouseDriverException::create(
            "Cannot insert NULL value into a column of type 'String'",
            'HY000',
            53,
        );

        self::assertInstanceOf(
            NotNullConstraintViolationException::class,
            $converter->convert($driverException, new Query('INSERT INTO t VALUES (NULL)', [], [])),
        );
    }

    /**
     * @return iterable<string, array{0: ?string, 1: int, 2: class-string<DriverException>}>
     */
    public static function exceptionMappingProvider(): iterable
    {
        yield 'sqlstate 08S01 -> ConnectionLost' => ['08S01', -1, ConnectionLost::class];
        yield 'sqlstate 08001 -> ConnectionException' => ['08001', -1, ConnectionException::class];
        yield 'code 57 -> TableExistsException' => ['HY000', 57, TableExistsException::class];
        yield 'code 60 -> TableNotFoundException' => ['HY000', 60, TableNotFoundException::class];
        yield 'code 81 -> DatabaseDoesNotExist' => ['HY000', 81, DatabaseDoesNotExist::class];
        yield 'code 82 -> DatabaseObjectExistsException' => ['HY000', 82, DatabaseObjectExistsException::class];
        yield 'code 16 -> InvalidFieldNameException' => ['HY000', 16, InvalidFieldNameException::class];
        yield 'code 47 -> InvalidFieldNameException' => ['HY000', 47, InvalidFieldNameException::class];
        yield 'code 207 -> NonUniqueFieldNameException' => ['HY000', 207, NonUniqueFieldNameException::class];
        yield 'code 62 -> SyntaxErrorException' => ['HY000', 62, SyntaxErrorException::class];
        yield 'code 349 -> NotNullConstraintViolationException' => ['HY000', 349, NotNullConstraintViolationException::class];
        yield 'code 53 non-null -> DriverException' => ['HY000', 53, DriverException::class];
        yield 'code 164 -> ReadOnlyException' => ['HY000', 164, ReadOnlyException::class];
        yield 'code 159 -> LockWaitTimeoutException' => ['HY000', 159, LockWaitTimeoutException::class];
        yield 'code 209 -> ConnectionLost' => ['HY000', 209, ConnectionLost::class];
        yield 'code 516 -> ConnectionException' => ['HY000', 516, ConnectionException::class];
        yield 'unknown code -> DriverException' => ['HY000', 99999, DriverException::class];
    }
}
