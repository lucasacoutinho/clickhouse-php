<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use InvalidArgumentException;

use function is_a;
use function preg_match;
use function sprintf;
use function str_contains;
use function trim;

/** @internal */
final class ClickHouseTypeSupport
{
    /** @var list<string> */
    private const FORBIDDEN_SEQUENCES = [';', '--', '#', '/*', '*/'];

    private function __construct() {}

    public static function isClickHousePlatform(AbstractPlatform $platform): bool
    {
        /** @var class-string $platformClass */
        $platformClass = 'ClickHouse\\DBAL\\Platforms\\ClickHousePlatform';

        return is_a($platform, $platformClass);
    }

    public static function safeTypeExpression(string $value, string $label): string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            throw new InvalidArgumentException(sprintf('%s must not be empty.', $label));
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException(sprintf('%s must not contain control characters.', $label));
        }

        foreach (self::FORBIDDEN_SEQUENCES as $sequence) {
            if (str_contains($trimmed, $sequence)) {
                throw new InvalidArgumentException(sprintf(
                    '%s contains forbidden sequence "%s".',
                    $label,
                    $sequence,
                ));
            }
        }

        return $trimmed;
    }
}
