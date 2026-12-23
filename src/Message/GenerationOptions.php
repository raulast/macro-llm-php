<?php

declare(strict_types=1);

namespace MacroLLM\Message;

use MacroLLM\Exception\InvalidGenerationOptionsException;

/**
 * Provider-agnostic generation parameters. A null/empty field means "let the provider decide", and is
 * never sent. `stop` is capped at 4 entries, OpenAI's documented limit — the strictest of the providers
 * this package maps to, applied uniformly so a request is never rejected only because of the provider
 * it ends up on.
 */
final class GenerationOptions
{
    /** @param list<string> $stop */
    public function __construct(
        public readonly ?float $temperature = null,
        public readonly ?int $maxTokens = null,
        public readonly ?float $topP = null,
        public readonly array $stop = [],
        public readonly ?int $seed = null,
    ) {
        if ($temperature !== null && ($temperature < 0.0 || $temperature > 2.0)) {
            throw new InvalidGenerationOptionsException(
                sprintf('temperature must be between 0 and 2, got %s.', $temperature),
            );
        }

        if ($topP !== null && ($topP <= 0.0 || $topP > 1.0)) {
            throw new InvalidGenerationOptionsException(
                sprintf('topP must be greater than 0 and at most 1, got %s.', $topP),
            );
        }

        if ($maxTokens !== null && $maxTokens < 1) {
            throw new InvalidGenerationOptionsException(
                sprintf('maxTokens must be at least 1, got %d.', $maxTokens),
            );
        }

        if (count($stop) > 4) {
            throw new InvalidGenerationOptionsException(
                sprintf('stop accepts at most 4 entries (OpenAI\'s limit), got %d.', count($stop)),
            );
        }

        foreach ($stop as $sequence) {
            if (!is_string($sequence) || $sequence === '') {
                throw new InvalidGenerationOptionsException('stop entries must be non-empty strings.');
            }
        }
    }
}
