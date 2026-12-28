<?php

declare(strict_types=1);

namespace MacroLLM\Pricing;

use MacroLLM\Message\Usage;

/**
 * Turns a response's {@see Usage} into a {@see Cost}, per L2/L13: local providers always cost 0, an
 * unlisted provider/model is never guessed and returns null instead.
 */
final class CostCalculator
{
    /** Providers that run locally and are never billed by token. */
    private const LOCAL_PROVIDERS = ['ollama', 'llamacpp'];

    public function __construct(private readonly PriceTable $prices)
    {
    }

    public function forResponse(string $provider, ?string $model, Usage $usage, ?\DateTimeInterface $at = null, bool $batch = false): ?Cost
    {
        if (in_array(strtolower($provider), self::LOCAL_PROVIDERS, true)) {
            return Cost::zero(DefaultPrices::AS_OF);
        }

        if ($model === null) {
            return null;
        }

        // Zero tokens on both sides means the provider reported no usage at all (e.g. a streaming
        // response assembled without a usage field) rather than a genuinely free call: cost is unknown,
        // never guessed as $0.
        if ($usage->promptTokens === 0 && $usage->completionTokens === 0) {
            return null;
        }

        $price = $this->prices->lookup($provider, $model, $at ?? new \DateTimeImmutable());

        if ($price === null) {
            return null;
        }

        // Cached-token discounts are now applied exactly for OpenAI (L2 cached-input rates) and Anthropic
        // (read/write multipliers): neither needs the upper-bound flag any more. Gemini's "up to 90%" wording
        // for most models (3, 2.5) is not an exact number, so a response with cached tokens on a model whose
        // $cachedDiscount is not embedded (not one of the 3 models L2 states it exactly for) stays an upper
        // bound: those cached tokens are billed at full price, which may overstate the real cost.
        $providerLower = strtolower($provider);
        $isUpperBound = $providerLower === 'gemini' && $price->cachedDiscount === null && $usage->cachedPromptTokens > 0;
        // Gemini 3+ web search bills per executed query with a monthly free tier (S4/L4); `Usage` carries no
        // search-request count for Gemini (webSearchQueries is explicitly NOT a billing count), so its cost is
        // never computed here (toolCost stays 0 for every provider but Anthropic in costFor()) — documented in
        // references/web-search.md, not silently guessed as free.

        $cost = $price->costFor($usage, DefaultPrices::AS_OF, $isUpperBound, $providerLower);

        // Batch API (S5/L5): 50% of standard pricing, stacks with caching.
        return $batch ? $cost->asBatch() : $cost;
    }
}
