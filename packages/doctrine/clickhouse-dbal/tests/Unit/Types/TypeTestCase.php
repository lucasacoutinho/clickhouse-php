<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Unit\Types;

use Closure;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\ConversionException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

abstract class TypeTestCase extends TestCase
{
    private static ?AbstractPlatform $clickHousePlatform = null;

    protected static function clickHousePlatform(): AbstractPlatform
    {
        if (self::$clickHousePlatform === null) {
            $class = 'ClickHouse\\DBAL\\Platforms\\ClickHousePlatform';

            if (! class_exists($class)) {
                class_alias(SQLitePlatform::class, $class);
                self::$clickHousePlatform = new SQLitePlatform;
            } else {
                $platform = (new ReflectionClass($class))->newInstanceWithoutConstructor();

                if (! $platform instanceof AbstractPlatform) {
                    throw new LogicException('ClickHousePlatform must extend AbstractPlatform.');
                }

                self::$clickHousePlatform = $platform;
            }
        }

        return self::$clickHousePlatform;
    }

    protected static function nonClickHousePlatform(): AbstractPlatform
    {
        return new MySQLPlatform;
    }

    protected static function assertConversionFails(Closure $conversion): void
    {
        try {
            $conversion();
        } catch (ConversionException) {
            self::assertTrue(true);

            return;
        }

        self::fail('Expected a ConversionException.');
    }

    protected static function assertInvalidArgumentFails(Closure $callback): void
    {
        try {
            $callback();
        } catch (InvalidArgumentException) {
            self::assertTrue(true);

            return;
        }

        self::fail('Expected an InvalidArgumentException.');
    }
}
