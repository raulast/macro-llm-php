<?php

declare(strict_types=1);

namespace MacroLLM\Message;

/**
 * `cachedPromptTokens` counts prompt tokens served from a provider's cache (Anthropic cache reads,
 * Gemini implicit cache, OpenAI `prompt_tokens_details.cached_tokens`); `cacheWritePromptTokens` counts
 * tokens newly written to a cache this request (Anthropic `cache_creation_input_tokens`, OpenAI
 * `cache_write_tokens` where reported). `cacheWrite5mTokens`/`cacheWrite1hTokens` are Anthropic's TTL
 * split of `cacheWritePromptTokens` (`cache_creation.ephemeral_5m_input_tokens` /
 * `ephemeral_1h_input_tokens`); both 0 when the provider does not split by TTL. All default to 0 and are
 * additive to `promptTokens`, never double counted: `promptTokens` is always the TOTAL prompt size
 * (Anthropic's `input_tokens` alone excludes tokens before the last cache breakpoint, so callers of
 * {@see \MacroLLM\Provider\AnthropicProvider} add cache reads and cache writes into it).
 */
final class Usage
{
    public function __construct(
        public readonly int $promptTokens = 0,
        public readonly int $completionTokens = 0,
        public readonly int $totalTokens = 0,
        public readonly int $cachedPromptTokens = 0,
        public readonly int $cacheWritePromptTokens = 0,
        public readonly int $cacheWrite5mTokens = 0,
        public readonly int $cacheWrite1hTokens = 0,
        /** Anthropic server_tool_use.web_search_requests (S4/L4); billed at $10/1,000, failed searches excluded. */
        public readonly int $webSearchRequests = 0,
        /** False when the provider response carried no usage information at all (S5/L4). */
        public readonly bool $reported = true,
        /** False when the provider reported only a total, with no prompt/completion split (S5/L4). */
        public readonly bool $breakdownReported = true,
    ) {}
}
