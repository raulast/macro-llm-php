<?php

declare(strict_types=1);

namespace MacroLLM\Context;

/**
 * S6/L5: no provider guarantees the billed count except via a response's own `usage`. `source` tells the
 * caller how far this number can be trusted: 'provider' (exact tokenizer, e.g. Gemini/OpenAI/Ollama),
 * 'provider-estimate' (the provider's own tokenizer but explicitly documented as approximate, e.g.
 * Anthropic), or 'local-estimate' (this package's byte-based {@see EstimatingTokenCounter}, used when the
 * provider has no counting endpoint or the request cannot be represented on it).
 */
final class TokenCount
{
    /**
     * @param  array<string, mixed>|null  $details  provider-specific extras (e.g. Gemini's promptTokensDetails)
     */
    public function __construct(
        public readonly int $inputTokens,
        public readonly string $source,
        public readonly string $provider,
        public readonly ?string $model = null,
        public readonly int $cachedTokens = 0,
        public readonly ?array $details = null,
    ) {
    }
}
