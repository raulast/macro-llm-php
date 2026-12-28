<?php

declare(strict_types=1);

namespace MacroLLM\Pricing;

use MacroLLM\Message\Usage;

/**
 * USD price per 1M tokens for one provider/model, optionally effective only from a given date
 * (Gemini's 2027-01-01 rate change), and optionally carrying a tier: a prompt-token threshold above
 * which BOTH input and output of the whole request are billed at the tier rate instead of the base
 * rate (Anthropic claude-haiku-5-5 over 100,000 prompt tokens; OpenAI long context over 272,000).
 */
final readonly class ModelPrice
{
    public function __construct(
        public float $inputPer1M,
        public float $outputPer1M,
        public ?int $promptTokensAbove = null,
        public ?float $tierInputPer1M = null,
        public ?float $tierOutputPer1M = null,
        public ?\DateTimeImmutable $effectiveFrom = null,
        /** OpenAI exact cached-input rate per 1M tokens (L2); null = no published discount (the `-pro` models). */
        public ?float $cachedInputPer1M = null,
        /** Anthropic cache-READ rate as a multiplier of $inputPer1M (L2: 0.1 default, 0.05 or 0.025 on some models). */
        public ?float $cacheReadMultiplier = null,
        /** Gemini's exact cached-token discount (0.9 on the 3 models L2 states it for); null = not exact, billed full price. */
        public ?float $cachedDiscount = null,
        /** OpenAI cached-input rate above $promptTokensAbove (long context); null = no published long cached rate. */
        public ?float $tierCachedInputPer1M = null,
    ) {}

    /**
     * Anthropic cache-WRITE multipliers (L2): uniform across every priced model, so they are constants
     * rather than per-model fields like {@see $cacheReadMultiplier}.
     */
    private const ANTHROPIC_WRITE_5M_MULTIPLIER = 1.25;
    private const ANTHROPIC_WRITE_1H_MULTIPLIER = 2.0;

    /** Anthropic web search (S4/L4): $10 per 1,000 searches, failed searches not billed (not tracked here). */
    private const ANTHROPIC_WEB_SEARCH_PER_1000 = 10.0;

    public function costFor(Usage $usage, string $priceAsOf, bool $isUpperBound, string $provider = ''): Cost
    {
        $useTier = $this->promptTokensAbove !== null && $usage->promptTokens > $this->promptTokensAbove;

        $inputRate  = $useTier ? $this->tierInputPer1M : $this->inputPer1M;
        $outputRate = $useTier ? $this->tierOutputPer1M : $this->outputPer1M;

        $provider = strtolower($provider);
        $cacheRead  = $usage->cachedPromptTokens;
        $cacheWrite = $usage->cacheWritePromptTokens;
        $normalInput = max(0, $usage->promptTokens - $cacheRead - $cacheWrite);

        $cacheReadRate = match ($provider) {
            // Long context bills the long cached rate (L2); with no published one the full (tier) input rate applies.
            'openai'    => ($useTier ? $this->tierCachedInputPer1M : $this->cachedInputPer1M) ?? $inputRate,
            'anthropic' => $inputRate * ($this->cacheReadMultiplier ?? 0.1),
            'gemini'    => $inputRate * (1 - ($this->cachedDiscount ?? 0.0)),
            default     => $inputRate,
        };

        $writeCost = 0.0;
        if ($provider === 'anthropic') {
            $write5m = $usage->cacheWrite5mTokens;
            $write1h = $usage->cacheWrite1hTokens;
            $writeOther = max(0, $cacheWrite - $write5m - $write1h); // unsplit creation, Anthropic defaults to 5m TTL
            $writeCost = $write5m / 1_000_000 * $inputRate * self::ANTHROPIC_WRITE_5M_MULTIPLIER
                + $write1h / 1_000_000 * $inputRate * self::ANTHROPIC_WRITE_1H_MULTIPLIER
                + $writeOther / 1_000_000 * $inputRate * self::ANTHROPIC_WRITE_5M_MULTIPLIER;
        } else {
            // No published write-cache rate for OpenAI/Gemini/others: billed at the full input rate.
            $writeCost = $cacheWrite / 1_000_000 * $inputRate;
        }

        $inputCost = round(
            $normalInput / 1_000_000 * $inputRate
            + $cacheRead / 1_000_000 * $cacheReadRate
            + $writeCost,
            6,
        );
        $outputCost = round($usage->completionTokens / 1_000_000 * $outputRate, 6);

        // Gemini 3+ web search is billed per executed query with a monthly free tier (S4/L4): not an exact
        // per-request number this package can compute, so it is never costed (toolCost stays 0, no upper-bound
        // flag either — `webSearchRequests` is 0 for Gemini and would make this branch a no-op anyway).
        $toolCost = $provider === 'anthropic'
            ? round($usage->webSearchRequests / 1000 * self::ANTHROPIC_WEB_SEARCH_PER_1000, 6)
            : 0.0;

        return new Cost(
            inputCost: $inputCost,
            outputCost: $outputCost,
            total: round($inputCost + $outputCost + $toolCost, 6),
            priceAsOf: $priceAsOf,
            isUpperBound: $isUpperBound,
            toolCost: $toolCost,
        );
    }
}
