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
            'anthropic' => [
                'claude-fable-5-2'  => [new ModelPrice(8, 40)],
                'claude-opus-5-6'   => [new ModelPrice(4, 20)],
                'claude-opus-5-5'   => [new ModelPrice(4, 20)],
                'claude-sonnet-5-6' => [new ModelPrice(2, 10)],
                'claude-sonnet-5-5' => [new ModelPrice(2, 10)],
                'claude-haiku-5-5'  => [new ModelPrice(
                    inputPer1M: 0.10,
                    outputPer1M: 0.50,
                    promptTokensAbove: 100_000,
                    tierInputPer1M: 0.50,
                    tierOutputPer1M: 2.50,
                )],
            ],
            'openai' => [
                'gpt-6.3-astra'  => [new ModelPrice(8, 40, 272_000, 16, 60)],
                'gpt-6.2-sol'    => [new ModelPrice(2, 10, 272_000, 4, 15)],
                'gpt-6.1-terra'  => [new ModelPrice(1, 5, 272_000, 2, 7.5)],
                'gpt-6-luna'     => [new ModelPrice(0.10, 0.50, 272_000, 0.20, 0.75)],
                'gpt-6.2-astra'  => [new ModelPrice(8, 40, 272_000, 16, 60)],
                'gpt-6-astra'    => [new ModelPrice(10, 50, 272_000, 20, 75)],
                'gpt-6.1-sol'    => [new ModelPrice(2, 10, 272_000, 4, 15)],
                'gpt-6-sol'      => [new ModelPrice(2, 10, 272_000, 4, 15)],
                'gpt-5.6-sol'    => [new ModelPrice(5, 30, 272_000, 10, 45)],
                'gpt-5.6-terra'  => [new ModelPrice(2, 12, 272_000, 4, 18)],
                'gpt-5.6-luna'   => [new ModelPrice(0.20, 1.20, 272_000, 0.40, 1.80)],
                'gpt-5.5'        => [new ModelPrice(5, 30, 272_000, 10, 45)],
                'gpt-5.5-pro'    => [new ModelPrice(30, 180, 272_000, 60, 270)],
                'gpt-5.4'        => [new ModelPrice(2.50, 15, 272_000, 5, 22.50)],
                'gpt-5.4-pro'    => [new ModelPrice(30, 180, 272_000, 60, 270)],
                'gpt-5.4-mini'   => [new ModelPrice(0.75, 4.50)],
                'gpt-5.4-nano'   => [new ModelPrice(0.20, 1.25)],
                'gpt-5.2'        => [new ModelPrice(1.75, 14)],
                'gpt-5.2-pro'    => [new ModelPrice(21, 168)],
                'gpt-5.1'        => [new ModelPrice(1.25, 10)],
                'gpt-4.1'        => [new ModelPrice(2, 8)],
                'gpt-4.1-mini'   => [new ModelPrice(0.40, 1.60)],
                'gpt-4o'         => [new ModelPrice(2.50, 10)],
                'gpt-4o-mini'    => [new ModelPrice(0.15, 0.60)],
            ],
            'gemini' => [
                'gemini-3.8-flash'        => [
                    new ModelPrice(0.75, 3.75),
                    new ModelPrice(1.50, 7.50, effectiveFrom: $flashUntil2027),
                ],
                'gemini-3.6-flash'        => [
                    new ModelPrice(0.75, 3.75),
                    new ModelPrice(1.50, 7.50, effectiveFrom: $flashUntil2027),
                ],
                'gemini-3.5-flash-lite'   => [new ModelPrice(0.30, 2.50)],
                'gemini-3.1-flash-lite'   => [new ModelPrice(0.25, 1.50)],
                'gemini-3.1-pro-preview'  => [new ModelPrice(2, 12)],
                'gemini-3-flash-preview'  => [new ModelPrice(0.50, 3)],
                'gemini-2.5-flash-lite'   => [new ModelPrice(0.10, 0.40)],
            ],
        ];
    }
}
