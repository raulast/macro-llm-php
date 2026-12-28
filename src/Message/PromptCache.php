<?php

declare(strict_types=1);

namespace MacroLLM\Message;

use MacroLLM\Exception\InvalidGenerationOptionsException;

/**
 * Anthropic's AUTOMATIC prompt caching mode (L2): a single top-level `cache_control` that moves
 * forward over the request, as opposed to the explicit breakpoints set via
 * {@see GenerationOptions::$cacheSystemTtl}/{@see GenerationOptions::$cacheToolsTtl}/
 * {@see InternalMessage::withCacheBreakpoint()}. Anthropic 400s if both are combined on one request,
 * so {@see \MacroLLM\Provider\AnthropicProvider} refuses that combination before sending.
 */
final readonly class PromptCache
{
    private function __construct(public string $ttl)
    {
    }

    public static function auto(string $ttl = '5m'): self
    {
        if ($ttl !== '5m' && $ttl !== '1h') {
            throw new InvalidGenerationOptionsException(sprintf('promptCache ttl must be "5m" or "1h", got "%s".', $ttl));
        }

        return new self($ttl);
    }
}
