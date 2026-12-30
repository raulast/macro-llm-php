# Cost

`MacroLLM\Pricing\CostCalculator` turns a response's `Usage` into a `MacroLLM\Pricing\Cost` (USD),
using an embedded price table that an app can override. It never invents a price: an
unlisted provider/model gets `null`, never a guess.

## The embedded table

`MacroLLM\Pricing\DefaultPrices` holds USD-per-1M-token prices for the main Anthropic, OpenAI and
Google (Gemini) models, as of **`DefaultPrices::AS_OF = '2026-12-23'`**, fetched from:

- Anthropic: https://platform.claude.com/docs/en/about-claude/pricing
- OpenAI: https://platform.openai.com/docs/pricing (Standard tier)
- Google: https://ai.google.dev/gemini-api/docs/pricing (paid tier)

`MacroLLM\Pricing\PriceTable::defaults()` builds the table from that data; `MacroLLM\Pricing\ModelPrice`
is one entry (input/output rate per 1M tokens, an optional tier threshold, an optional
`effectiveFrom` date for a dated rate change — e.g. Gemini's `gemini-3.8-flash` /
`gemini-3.6-flash` rate increase on 2027-01-01).

`gemini-3.1-pro-preview`'s ">200,000 prompt tokens" tier is deliberately NOT embedded: the output
rate for that tier was not captured from the source page, so the flat rate below underestimates
cost for prompts over 200k on that model.

## Tiers

Two models apply their tier rate to **the whole request's input AND output**, not just the tokens
over the threshold:

- `claude-haiku-5-5` (Anthropic): base rate for prompts up to 100,000 tokens (inclusive); tier rate
  for prompts over 100,000.
- OpenAI's long-context models: standard rate up to 272,000 input tokens (inclusive); long rate for
  requests over 272,000.

## Local providers and unknown models

- `ollama` and `llamacpp` always cost `0` (a real `Cost`, not `null`) — they never go over the wire
  to a priced API.
- A provider/model this table does not know returns `null`, never a guessed number.
- A response with zero prompt AND zero completion tokens is treated as "no usage reported" and also
  returns `null`, rather than a misleading `$0`. This also covers `Usage::$breakdownReported === false`
  (the provider gave only a total, e.g. `total_tokens` with no prompt/completion split): `promptTokens`
  and `completionTokens` stay `0` in that case, so cost is `null`, never computed from the total.

## Streaming

Streaming carries real `Usage` too: every provider attaches it to whichever SSE event reports it
(OpenAI-compatible's final chunk, via `stream_options.include_usage`; Anthropic's `message_start`
for input tokens and `message_delta` for output tokens; Gemini's `usageMetadata` on each chunk, last
one wins; Cohere's `message-end`). `MacroLLM::stream()` keeps the last non-zero value per side across
the whole stream, so a provider that splits input/output across two events still ends up with both.
The final `InternalResponse` yielded on the `finished` chunk has that `Usage` and `Cost`, same as a
non-streamed `chat()` call — including in `Agent::stream()`, so `Agent::lastRunCost()` is non-null
for a streamed run exactly when it would be for `run()`.

## Cached-token pricing

See `caching.md` for how `Usage` reports cached tokens per provider. Once known, they are billed as:

- **OpenAI**: the model's own `cachedInputPer1M` rate (L2, fetched 2026-12-23) applies to
  `cachedPromptTokens`; `-pro` models publish no cached rate, so their cached tokens bill at the
  normal input rate (not a discount, the documented behavior for those models). `cacheWritePromptTokens`
  has no published rate for OpenAI and also bills at the normal input rate. A response with cached
  tokens is no longer an upper bound for OpenAI: both outcomes above are exact, known prices.
- **Anthropic**: cache READS bill at `inputPer1M * cacheReadMultiplier` — 0.1x by default, 0.05x on
  `claude-opus-5-6`/`5-5` and `claude-sonnet-5-6`/`5-5`, 0.025x on `claude-fable-5-2` (L2). Cache
  WRITES bill at `inputPer1M * 1.25` for a 5m breakpoint or `inputPer1M * 2.0` for a 1h breakpoint
  (uniform across every priced model); an unsplit write (no `ephemeral_5m`/`ephemeral_1h` figures)
  defaults to the 5m multiplier, since 5m is Anthropic's own default TTL.
- **Gemini**: a model's `cachedDiscount` (0.9, exact per L2) applies to `cachedPromptTokens` only
  for `gemini-3.8-flash`, `gemini-3.6-flash`, and `gemini-3.1-pro-preview` — the 3 models L2 states
  the discount for exactly. Every other Gemini model in the table has no `cachedDiscount` (L2's
  wording for them, "up to 90%", is not an exact number): their cached tokens bill at the FULL input
  rate, and `CostCalculator` marks the resulting `Cost` as `isUpperBound: true` whenever
  `cachedPromptTokens > 0` on one of those models — the real price may be lower, never higher.

## Where the cost shows up

- `InternalResponse::$cost` — set by `MacroLLM::chat()`/`stream()` after the call, using the provider
  name it already attaches and the model it sent.
- The `Response` observation's `context['cost']` (see `observability.md`).
- `Agent::lastRunCost()` — the sum of every turn's cost in the most recent `run()`/`stream()` call.
  If ANY turn's cost is `null`, the run total is `null` too: a partial sum would look like a complete
  total while silently missing a turn.

## Overriding or adding prices

Via `Config::fromArray()`:

```php
Config::fromArray([
    'pricing' => [
        'openai' => [
            'gpt-4o' => ['input' => 2.5, 'output' => 10], // USD per 1M tokens
        ],
    ],
    // ...
]);
```

A `pricing` entry fully replaces the default entry for that provider/model (tiers included) — it
does not merge field by field.

An app that maintains its own table end-to-end can build and inject a `PriceTable` directly instead:

```php
use MacroLLM\Pricing\PriceTable;

$prices = PriceTable::defaults()->withOverrides($myPricingArray);
$llm = new MacroLLM($config, $providers, priceTable: $prices);
// or: MacroLLM::standalone($config, priceTable: $prices);
```

## Maintenance

Prices drift. To update them: edit `src/Pricing/DefaultPrices.php` with the new verified numbers
and source URL, bump `DefaultPrices::AS_OF` to the date they were checked, and re-run the pricing
tests in `tests/Unit/Pricing/`. Never add a number that was not just re-verified against the
provider's own pricing page.
