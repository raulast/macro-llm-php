<?php

declare(strict_types=1);

namespace MacroLLM\Pricing;

/**
 * Looks up the {@see ModelPrice} effective for a provider/model at a given moment. Built from the
 * embedded {@see DefaultPrices} by default; `withPrice()` and `fromArray()` let an app override or add
 * entries without editing package source.
 */
final class PriceTable
{
    /** @param array<string, list<ModelPrice>> $entries provider:model => list of ModelPrice */
    private function __construct(private readonly array $entries)
    {
    }

    public static function defaults(): self
    {
        $entries = [];
        foreach (DefaultPrices::entries() as $provider => $models) {
            foreach ($models as $model => $prices) {
                $entries[self::key($provider, $model)] = $prices;
            }
        }

        return new self($entries);
    }

    /**
     * App-config overrides, shaped like the `pricing` key in {@see \MacroLLM\Config\Config}:
     * `['openai' => ['gpt-4o' => ['input' => 2.5, 'output' => 10]]]`. A single-rate entry; the tier
     * fields below are optional and only needed to override a tiered model.
     *
     * @param array<string, array<string, array{input: float, output: float, prompt_tokens_above?: int, tier_input?: float, tier_output?: float}>> $pricing
     */
    public function withOverrides(array $pricing): self
    {
        $entries = $this->entries;

        foreach ($pricing as $provider => $models) {
            foreach ($models as $model => $price) {
                $entries[self::key($provider, $model)] = [new ModelPrice(
                    inputPer1M: (float) $price['input'],
                    outputPer1M: (float) $price['output'],
                    promptTokensAbove: isset($price['prompt_tokens_above']) ? (int) $price['prompt_tokens_above'] : null,
                    tierInputPer1M: isset($price['tier_input']) ? (float) $price['tier_input'] : null,
                    tierOutputPer1M: isset($price['tier_output']) ? (float) $price['tier_output'] : null,
                )];
            }
        }

        return new self($entries);
    }

    public function withPrice(string $provider, string $model, ModelPrice $price): self
    {
        $entries = $this->entries;
        $entries[self::key($provider, $model)] = [$price];

        return new self($entries);
    }

    public function lookup(string $provider, string $model, \DateTimeInterface $at): ?ModelPrice
    {
        $candidates = $this->entries[self::key($provider, $model)] ?? null;

        if ($candidates === null) {
            return null;
        }

        $best = null;

        foreach ($candidates as $candidate) {
            if ($candidate->effectiveFrom !== null && $candidate->effectiveFrom > $at) {
                continue;
            }

            // The entry with no $effectiveFrom is the base rate; the one with the LATEST $effectiveFrom
            // not after $at is the one in force (Gemini's 2027-01-01 rate change).
            if ($best === null || ($candidate->effectiveFrom !== null
                && ($best->effectiveFrom === null || $candidate->effectiveFrom > $best->effectiveFrom))) {
                $best = $candidate;
            }
        }

        return $best;
    }

    private static function key(string $provider, string $model): string
    {
        return strtolower($provider) . ':' . $model;
    }
}
