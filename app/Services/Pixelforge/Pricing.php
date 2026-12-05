<?php

namespace App\Services\Pixelforge;

use App\Support\Money;
use RuntimeException;

/**
 * Turns Pixelforge token counts into money. All amounts are integer nanodollars.
 *
 * Provider cost is what Pixelforge charges us; the user price adds our markup.
 */
final class Pricing
{
    public const MARKUP_PERCENT = 25;

    /** @param  array  $pricing  The body of GET /v1/pricing. */
    public function __construct(private readonly array $pricing) {}

    /** Exact provider cost of a finished generation, from its own usage and the rates fixed when it was created. */
    public static function providerCost(array $usage, array $rates): int
    {
        $cost = 0;

        foreach (['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'] as $type) {
            $cost += self::tokenCost((int) $usage[$type], $rates[$type]);
        }

        return $cost;
    }

    /** Provider cost plus markup, rounded up to the next nanodollar so we never undercharge. */
    public static function userPrice(int $providerCost): int
    {
        $hundredths = $providerCost * (100 + self::MARKUP_PERCENT);

        return intdiv($hundredths + 99, 100);
    }

    /**
     * What a generation will probably cost the user, and the most it can cost.
     *
     * Output and reference-image tokens are known exactly up front. Text tokens are
     * estimated from the prompt length (±variance) and reasoning tokens vary within
     * a range per quality, so the estimate uses the expected values and the maximum
     * uses the worst case.
     *
     * @return array{estimate: int, max: int}
     */
    public function quote(int $promptCharacters, string $size, string $quality, int $referenceImages): array
    {
        $tokens = $this->pricing['tokens'];
        $rates = $this->pricing['rates'];

        $text = intdiv($promptCharacters + $tokens['characters_per_text_token'] - 1, $tokens['characters_per_text_token']);
        $variancePercent = (int) round($tokens['text_token_variance'] * 100);
        $reasoning = $tokens['reasoning'][$quality];

        $usage = fn (int $textTokens, int $reasoningTokens) => [
            'input_text_tokens' => $textTokens,
            'input_image_tokens' => $referenceImages * $tokens['per_reference_image'],
            'output_tokens' => $tokens['output'][$quality][$size],
            'reasoning_tokens' => $reasoningTokens,
        ];

        $expected = $usage($text, intdiv($reasoning['min'] + $reasoning['max'], 2));
        $worst = $usage(intdiv($text * (100 + $variancePercent) + 99, 100), $reasoning['max']);

        return [
            'estimate' => self::userPrice(self::providerCost($expected, $rates)),
            'max' => self::userPrice(self::providerCost($worst, $rates)),
        ];
    }

    /** Rates are USD per 1M tokens, so tokens × rate in nanodollars ÷ 1M is the exact cost in nanodollars. */
    private static function tokenCost(int $tokens, string $ratePerMillion): int
    {
        $scaled = $tokens * Money::toNanos($ratePerMillion);

        if ($scaled % 1_000_000 !== 0) {
            // Pixelforge reports costs to nine decimals; refuse to silently round if a rate ever breaks that.
            throw new RuntimeException("Cost of {$tokens} tokens at {$ratePerMillion}/1M is not a whole nanodollar.");
        }

        return intdiv($scaled, 1_000_000);
    }
}
