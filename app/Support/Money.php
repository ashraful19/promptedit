<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Money is stored as integer nanodollars (1 USD = 1,000,000,000) so that
 * Pixelforge's nine-decimal amounts are represented exactly, without floats.
 */
final class Money
{
    public const NANOS_PER_DOLLAR = 1_000_000_000;

    /** Parse an exact decimal USD string such as "0.046125000" or "12.50". */
    public static function toNanos(string $usd): int
    {
        if (! preg_match('/^(\d+)(?:\.(\d{1,9}))?$/', $usd, $matches)) {
            throw new InvalidArgumentException("Not an exact USD amount: [{$usd}].");
        }

        return (int) $matches[1] * self::NANOS_PER_DOLLAR + (int) str_pad($matches[2] ?? '', 9, '0');
    }

    /** Format nanodollars exactly, dropping trailing zeros but keeping cents: 305510000 → "0.30551". */
    public static function format(int $nanos): string
    {
        $sign = $nanos < 0 ? '-' : '';
        $nanos = abs($nanos);
        $fraction = rtrim(str_pad((string) ($nanos % self::NANOS_PER_DOLLAR), 9, '0', STR_PAD_LEFT), '0');

        return $sign.intdiv($nanos, self::NANOS_PER_DOLLAR).'.'.str_pad($fraction, 2, '0');
    }
}
