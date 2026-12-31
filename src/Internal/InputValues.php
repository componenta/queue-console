<?php

declare(strict_types=1);

namespace Componenta\Queue\Console\Internal;

use function preg_match;

/** @internal */
final class InputValues
{
    public static function text(mixed $value): string
    {
        if (!is_string($value) || $value === '' || preg_match('//u', $value) !== 1 || preg_match('/\p{Cc}/u', $value) !== 0) {
            throw new \InvalidArgumentException('Expected non-empty UTF-8 text without control characters.');
        }
        return $value;
    }

    public static function token(mixed $value): string
    {
        if (!is_string($value) || $value === '' || preg_match('//u', $value) !== 1) {
            throw new \InvalidArgumentException('Expected a non-empty UTF-8 token.');
        }
        return $value;
    }

    public static function integer(mixed $value, int $minimum = 0, int $maximum = PHP_INT_MAX): int
    {
        if (!is_string($value) || preg_match('/\A[0-9]+\z/', $value) !== 1) {
            throw new \InvalidArgumentException('Expected a non-negative decimal integer without signs.');
        }
        $value = ltrim($value, '0');
        $value = $value === '' ? '0' : $value;
        $number = (int) $value;
        if ((string) $number !== $value || $number < $minimum || $number > $maximum) {
            throw new \InvalidArgumentException('The integer is outside the supported range.');
        }
        return $number;
    }

    public static function optionalInteger(mixed $value): ?int
    {
        return $value === null ? null : self::integer($value);
    }

    public static function flag(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new \InvalidArgumentException('Expected a boolean command flag.');
        }
        return $value;
    }
}
