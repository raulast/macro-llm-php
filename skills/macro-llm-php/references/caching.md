# Prompt caching

T2/S2. Wire formats verified against each provider's own docs on 2026-12-28 (see `cost.md` for the
cached-pricing numbers). No caching option set → payloads are byte-identical to before this unit.

## Reading cached tokens (`Usage`)

`MacroLLM\Message\Usage` carries four cache fields, all defaulting to 0:

- `cachedPromptTokens` — tokens served from cache (a read).
- `cacheWritePromptTokens` — tokens newly written to cache this request.
- `cacheWrite5mTokens` / `cacheWrite1hTokens` — Anthropic's TTL split of `cacheWritePromptTokens`
  (`cache_creation.ephemeral_5m_input_tokens` / `ephemeral_1h_input_tokens`); both 0 when the
  provider does not split by TTL (every non-Anthropic provider, and Anthropic responses that do not
  report the split).

`promptTokens` is always the request's TOTAL prompt size, including cached tokens. This matters for
Anthropic specifically: its own `input_tokens` field counts ONLY tokens after the last cache
breakpoint, so `AnthropicProvider` adds `cache_read_input_tokens` and `cache_creation_input_tokens`
into `promptTokens` itself — callers never need to do that arithmetic, and `promptTokens` means the
same thing across every provider.

Per-provider source fields:

- **OpenAI-compatible**: `usage.prompt_tokens_details.cached_tokens` (reads) and
  `.cache_write_tokens` (writes, where a server reports it) — both non-stream and stream.
- **Anthropic**: `cache_read_input_tokens`, `cache_creation_input_tokens`, and (if present)
  `cache_creation.ephemeral_5m_input_tokens`/`ephemeral_1h_input_tokens` — read on `message_start`
  for streaming (where Anthropic reports usage up front) and on the top-level `usage` object for a
  non-streamed response.
- **Gemini**: `usageMetadata.cachedContentTokenCount` (implicit caching; non-stream and stream).

## Cost

`MacroLLM\Pricing\CostCalculator`/`ModelPrice` apply cache pricing from the same sources as
`cost.md`'s base table — see that file for the embedded numbers and `isUpperBound` rules.

## Anthropic: requesting caching

Two opt-in, MUTUALLY EXCLUSIVE modes on `GenerationOptions` (combining them 400s on Anthropic, so
this package refuses the combination before sending):

**Automatic** — a single breakpoint that moves forward over the whole request:

```php
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Message\PromptCache;

new GenerationOptions(promptCache: PromptCache::auto(ttl: '5m')); // or '1h'
```

Wire: a top-level `"cache_control": {"type": "ephemeral"}` (`+ "ttl": "1h"` when not the 5m default).

**Explicit breakpoints** — mark up to 4 points total across the system prompt, the last tool
definition, and/or specific messages:

```php
new GenerationOptions(cacheSystemTtl: '1h', cacheToolsTtl: '5m');

$message = InternalMessage::user($longDocument)->withCacheBreakpoint(ttl: '5m');
```

Each marked point gets `"cache_control": {"type": "ephemeral"[, "ttl": "1h"]}` on the corresponding
block (the system block, the last tool, or the last content block of the marked message). This
package validates, before sending, Anthropic's two hard rules (both would otherwise be a 400 on the
wire): at most 4 explicit breakpoints total, and any `1h` breakpoint must be placed before every
`5m` breakpoint in request order.

Minimum cacheable size, model availability, and non-ephemeral breakpoint targets (thinking blocks,
empty text) are Anthropic-side rules this package does not duplicate — see L2 in
`odd/tasks/model-capabilities.md`.

## Other providers

- **OpenAI, Gemini**: cache implicitly; neither honors a manual breakpoint. `cacheSystemTtl`,
  `cacheToolsTtl`, and `InternalMessage::withCacheBreakpoint()` are Anthropic-only — a non-Anthropic
  provider silently ignores them rather than failing, since marking a breakpoint is a hint, not a
  contract the other two providers ever promised to honor.
- **OpenAI explicit `prompt_cache_breakpoint`** (documented on content parts in Chat Completions) is
  NOT implemented: OUT OF SCOPE for this unit, since OpenAI already caches and reports cached tokens
  without it.
- **Gemini explicit `cachedContents`** (create/reference a named cache ahead of time) is OUT OF
  SCOPE: it is a separate create/reference API, not a per-request flag, and implicit caching already
  covers the common case.
