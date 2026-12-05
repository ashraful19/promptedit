<?php

namespace Tests\Unit;

use App\Services\Pixelforge\Pricing;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\PixelforgeFixtures;

class PricingTest extends TestCase
{
    use PixelforgeFixtures;

    public function test_provider_cost_matches_the_docs_succeeded_example(): void
    {
        $generation = self::generationFixture();

        // 12×$5 + 765×$10 + 6,450×$40 + 3,184×$12.50 per 1M tokens = $0.305510
        $this->assertSame(305_510_000, Pricing::providerCost($generation['usage'], $generation['rates']));
    }

    public function test_provider_cost_matches_the_docs_usage_example(): void
    {
        $usage = ['input_text_tokens' => 41, 'input_image_tokens' => 0, 'output_tokens' => 3300, 'reasoning_tokens' => 2950];

        $this->assertSame(169_080_000, Pricing::providerCost($usage, self::ratesFixture())); // "0.169080000"
    }

    public function test_provider_cost_uses_the_generations_own_rates(): void
    {
        $usage = ['input_text_tokens' => 0, 'input_image_tokens' => 0, 'output_tokens' => 1000, 'reasoning_tokens' => 0];

        $this->assertSame(80_000_000, Pricing::providerCost($usage, [...self::ratesFixture(), 'output_tokens' => '80.00']));
    }

    public function test_user_price_adds_25_percent_and_rounds_up_to_the_nanodollar(): void
    {
        $this->assertSame(381_887_500, Pricing::userPrice(305_510_000));
        $this->assertSame(0, Pricing::userPrice(0));
        $this->assertSame(2, Pricing::userPrice(1)); // 1.25 nanodollars rounds up
    }

    public function test_quote_maximum_matches_the_docs_worked_example(): void
    {
        $pricing = new Pricing(self::pricingFixture());

        // Docs: high, 1536x1024, 400-char prompt, 2 reference images → at most $0.373875 from Pixelforge.
        $quote = $pricing->quote(400, '1536x1024', 'high', 2);

        $this->assertSame(Pricing::userPrice(373_875_000), $quote['max']);
        $this->assertSame(467_343_750, $quote['max']);
    }

    public function test_quote_estimate_uses_expected_text_and_mid_range_reasoning(): void
    {
        $pricing = new Pricing(self::pricingFixture());

        // 10 chars → 3 text tokens, medium 1024x1024 → 1,100 output, reasoning (200+2000)/2 = 1,100.
        $expected = Pricing::providerCost([
            'input_text_tokens' => 3, 'input_image_tokens' => 0, 'output_tokens' => 1100, 'reasoning_tokens' => 1100,
        ], self::ratesFixture());

        $this->assertSame(Pricing::userPrice($expected), $pricing->quote(10, '1024x1024', 'medium', 0)['estimate']);
    }

    public function test_quote_maximum_rounds_text_variance_up(): void
    {
        $pricing = new Pricing(self::pricingFixture());

        // 25 chars → 7 tokens; 7 × 1.15 = 8.05 → at most 9 tokens counted, so the hold is never too small.
        $worst = Pricing::providerCost([
            'input_text_tokens' => 9, 'input_image_tokens' => 0, 'output_tokens' => 280, 'reasoning_tokens' => 500,
        ], self::ratesFixture());

        $this->assertSame(Pricing::userPrice($worst), $pricing->quote(25, '1024x1024', 'low', 0)['max']);
    }

    public function test_it_refuses_rates_that_cannot_be_represented_exactly(): void
    {
        $this->expectException(RuntimeException::class);

        Pricing::providerCost(
            ['input_text_tokens' => 1, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0],
            [...self::ratesFixture(), 'input_text_tokens' => '5.0001'],
        );
    }
}
