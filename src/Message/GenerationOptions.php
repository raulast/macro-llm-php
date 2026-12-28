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
    /** Uniform reasoning-effort values across providers; each provider maps its own subset, see L20. */
    private const VALID_REASONING_EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

    /** @param list<string> $stop */
    public function __construct(
        public readonly ?float $temperature = null,
        public readonly ?int $maxTokens = null,
        public readonly ?float $topP = null,
        public readonly array $stop = [],
        public readonly ?int $seed = null,
        public readonly ?string $reasoningEffort = null,
        public readonly ?bool $includeReasoning = null,
        public readonly ?ToolChoice $toolChoice = null,
        public readonly ?bool $parallelToolCalls = null,
        /** Anthropic automatic caching (L2); mutually exclusive with explicit breakpoints below. */
        public readonly ?PromptCache $promptCache = null,
        /** Anthropic explicit breakpoint on the system prompt: '5m' or '1h', null = no breakpoint. */
        public readonly ?string $cacheSystemTtl = null,
        /** Anthropic explicit breakpoint on the last tool definition: '5m' or '1h'. */
        public readonly ?string $cacheToolsTtl = null,
        /** Server-side web search tool (Anthropic web_search / Gemini google_search); null = not offered. */
        public readonly ?WebSearch $webSearch = null,
    ) {
        foreach (['cacheSystemTtl' => $cacheSystemTtl, 'cacheToolsTtl' => $cacheToolsTtl] as $optionName => $ttl) {
            if ($ttl !== null && $ttl !== '5m' && $ttl !== '1h') {
                throw new InvalidGenerationOptionsException(sprintf('%s must be "5m" or "1h", got "%s".', $optionName, $ttl));
            }
        }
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

        if ($reasoningEffort !== null && !in_array($reasoningEffort, self::VALID_REASONING_EFFORTS, true)) {
            throw new InvalidGenerationOptionsException(sprintf(
                'reasoningEffort must be one of %s, got "%s".',
                implode('|', self::VALID_REASONING_EFFORTS),
                $reasoningEffort,
            ));
        }
    }

    /**
     * The same options without a tool choice (an Agent forces a tool on its first turn only). Built from every
     * property rather than a hand-written field list, so an option added later can never be dropped silently.
     */
    public function withoutToolChoice(): self
    {
        return new self(...[...get_object_vars($this), 'toolChoice' => null]);
    }
}
