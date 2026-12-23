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

    public function forResponse(string $provider, ?string $model, Usage $usage, ?\DateTimeInterface $at = null): ?Cost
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

        // Cached-input discounts exist for OpenAI but `Usage` carries no cached-token count, so this
        // cost is an upper bound for that provider family (L13).
        return $price->costFor($usage, DefaultPrices::AS_OF, strtolower($provider) === 'openai');
    }
}
