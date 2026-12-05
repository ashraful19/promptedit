<?php

namespace Tests\Unit;

use App\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    #[DataProvider('amounts')]
    public function test_it_parses_and_formats_exact_amounts(string $usd, int $nanos, string $formatted): void
    {
        $this->assertSame($nanos, Money::toNanos($usd));
        $this->assertSame($formatted, Money::format($nanos));
    }

    public static function amounts(): array
    {
        return [
            ['0.169080000', 169_080_000, '0.16908'],
            ['12.50', 12_500_000_000, '12.50'],
            ['0.000000001', 1, '0.000000001'],
            ['0', 0, '0.00'],
            ['20', 20_000_000_000, '20.00'],
        ];
    }

    public function test_it_formats_negative_amounts(): void
    {
        $this->assertSame('-0.0125', Money::format(-12_500_000));
    }

    #[DataProvider('invalidAmounts')]
    public function test_it_rejects_inexact_or_malformed_amounts(string $usd): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::toNanos($usd);
    }

    public static function invalidAmounts(): array
    {
        return [['0.0000000001'], ['-1.00'], ['1e3'], ['abc'], ['']];
    }
}
