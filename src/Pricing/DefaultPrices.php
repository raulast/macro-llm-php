<?php

declare(strict_types=1);

namespace MacroLLM\Pricing;

/**
 * Embedded price table (USD per 1M tokens), fetched 2026-12-23 from the providers' own pricing pages
 * (see SOURCES). Only the numbers listed here were verified; no other model or price may be added
 * without re-verifying against the source and bumping AS_OF.
 *
 * Google's "over 200,000 prompt tokens" tier for gemini-3.1-pro-preview is intentionally NOT embedded:
 * the output rate for that tier was not captured from the source page, and a missing half of a tier is
 * worse than no tier — the flat 2/12 rate below is therefore an underestimate for prompts over 200k on
 * that model.
 */
final class DefaultPrices
{
    public const AS_OF = '2026-12-23';

    /** @var array<string, string> provider => pricing page URL */
    public const SOURCES = [
        'anthropic' => 'https://platform.claude.com/docs/en/about-claude/pricing',
        'openai'    => 'https://platform.openai.com/docs/pricing',
        'gemini'    => 'https://ai.google.dev/gemini-api/docs/pricing',
    ];

    /**
     * @return array<string, array<string, list<ModelPrice>>> provider => model => list of ModelPrice
     *                                                         (more than one entry only for a dated rate change)
     */
    public static function entries(): array
    {
        $flashUntil2027 = new \DateTimeImmutable('2027-01-01');

        return [
            // Anthropic cache-read multipliers (L2, relative to inputPer1M): 0.1 default, 0.05 on
            // Opus/Sonnet 5.6/5.5, 0.025 on Fable 5.2. Write multipliers (1.25x 5m / 2x 1h) are uniform
            // across every model and live as constants on ModelPrice itself.
            'anthropic' => [
                'claude-fable-5-2'  => [new ModelPrice(8, 40, cacheReadMultiplier: 0.025)],
                'claude-opus-5-6'   => [new ModelPrice(4, 20, cacheReadMultiplier: 0.05)],
                'claude-opus-5-5'   => [new ModelPrice(4, 20, cacheReadMultiplier: 0.05)],
                'claude-sonnet-5-6' => [new ModelPrice(2, 10, cacheReadMultiplier: 0.05)],
                'claude-sonnet-5-5' => [new ModelPrice(2, 10, cacheReadMultiplier: 0.05)],
                'claude-haiku-5-5'  => [new ModelPrice(
                    inputPer1M: 0.10,
                    outputPer1M: 0.50,
                    promptTokensAbove: 100_000,
                    tierInputPer1M: 0.50,
                    tierOutputPer1M: 2.50,
                    cacheReadMultiplier: 0.1,
                )],
            ],
            // OpenAI cached-input rates (Standard, per 1M; fetched 2026-12-23, L2). `-pro` models have no
            // published cached rate, so `cachedInputPer1M` stays null and cached tokens bill at the full rate.
            'openai' => [
                'gpt-6.3-astra'  => [new ModelPrice(8, 40, 272_000, 16, 60, cachedInputPer1M: 0.40, tierCachedInputPer1M: 0.80)],
                'gpt-6.2-sol'    => [new ModelPrice(2, 10, 272_000, 4, 15, cachedInputPer1M: 0.10, tierCachedInputPer1M: 0.20)],
                'gpt-6.1-terra'  => [new ModelPrice(1, 5, 272_000, 2, 7.5, cachedInputPer1M: 0.05, tierCachedInputPer1M: 0.10)],
                'gpt-6-luna'     => [new ModelPrice(0.10, 0.50, 272_000, 0.20, 0.75, cachedInputPer1M: 0.01, tierCachedInputPer1M: 0.02)],
                'gpt-6.2-astra'  => [new ModelPrice(8, 40, 272_000, 16, 60, cachedInputPer1M: 0.40, tierCachedInputPer1M: 0.80)],
                'gpt-6-astra'    => [new ModelPrice(10, 50, 272_000, 20, 75, cachedInputPer1M: 1.00, tierCachedInputPer1M: 2.00)],
                'gpt-6.1-sol'    => [new ModelPrice(2, 10, 272_000, 4, 15, cachedInputPer1M: 0.10, tierCachedInputPer1M: 0.20)],
                'gpt-6-sol'      => [new ModelPrice(2, 10, 272_000, 4, 15, cachedInputPer1M: 0.20, tierCachedInputPer1M: 0.40)],
                'gpt-5.6-sol'    => [new ModelPrice(5, 30, 272_000, 10, 45, cachedInputPer1M: 0.50, tierCachedInputPer1M: 1.00)],
                'gpt-5.6-terra'  => [new ModelPrice(2, 12, 272_000, 4, 18, cachedInputPer1M: 0.20, tierCachedInputPer1M: 0.40)],
                'gpt-5.6-luna'   => [new ModelPrice(0.20, 1.20, 272_000, 0.40, 1.80, cachedInputPer1M: 0.02, tierCachedInputPer1M: 0.04)],
                'gpt-5.5'        => [new ModelPrice(5, 30, 272_000, 10, 45, cachedInputPer1M: 0.50, tierCachedInputPer1M: 1.00)],
                'gpt-5.5-pro'    => [new ModelPrice(30, 180, 272_000, 60, 270)],
                'gpt-5.4'        => [new ModelPrice(2.50, 15, 272_000, 5, 22.50, cachedInputPer1M: 0.25, tierCachedInputPer1M: 0.50)],
                'gpt-5.4-pro'    => [new ModelPrice(30, 180, 272_000, 60, 270)],
                'gpt-5.4-mini'   => [new ModelPrice(0.75, 4.50, cachedInputPer1M: 0.075)],
                'gpt-5.4-nano'   => [new ModelPrice(0.20, 1.25, cachedInputPer1M: 0.02)],
                'gpt-5.2'        => [new ModelPrice(1.75, 14, cachedInputPer1M: 0.175)],
                'gpt-5.2-pro'    => [new ModelPrice(21, 168)],
                'gpt-5.1'        => [new ModelPrice(1.25, 10, cachedInputPer1M: 0.125)],
                'gpt-4.1'        => [new ModelPrice(2, 8, cachedInputPer1M: 0.50)],
                'gpt-4.1-mini'   => [new ModelPrice(0.40, 1.60, cachedInputPer1M: 0.10)],
                'gpt-4o'         => [new ModelPrice(2.50, 10, cachedInputPer1M: 1.25)],
                'gpt-4o-mini'    => [new ModelPrice(0.15, 0.60, cachedInputPer1M: 0.075)],
            ],
            // Gemini's exact cached-token discount (90%, L2) is embedded ONLY for the 3 models the source
            // states it exactly for; "up to 90%" on Gemini 3 / 2.5 is not exact, so those stay null and
            // CostCalculator marks a response with cached tokens on them as an upper bound instead.
            'gemini' => [
                'gemini-3.8-flash'        => [
                    new ModelPrice(0.75, 3.75, cachedDiscount: 0.9),
                    new ModelPrice(1.50, 7.50, effectiveFrom: $flashUntil2027, cachedDiscount: 0.9),
                ],
                'gemini-3.6-flash'        => [
                    new ModelPrice(0.75, 3.75, cachedDiscount: 0.9),
                    new ModelPrice(1.50, 7.50, effectiveFrom: $flashUntil2027, cachedDiscount: 0.9),
                ],
                'gemini-3.5-flash-lite'   => [new ModelPrice(0.30, 2.50)],
                'gemini-3.1-flash-lite'   => [new ModelPrice(0.25, 1.50)],
                'gemini-3.1-pro-preview'  => [new ModelPrice(2, 12, cachedDiscount: 0.9)],
                'gemini-3-flash-preview'  => [new ModelPrice(0.50, 3)],
                'gemini-2.5-flash-lite'   => [new ModelPrice(0.10, 0.40)],
            ],
        ];
    }
}
