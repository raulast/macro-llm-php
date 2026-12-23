# Reasoning: uniform control and visible text

S7 gap: thinking-model reasoning text was never exposed, and each provider controls it differently.
T7a closes both halves — control and visibility — for one turn. T7b preserves provider reasoning
state (Anthropic thinking/redacted_thinking blocks + signatures, Gemini thoughtSignature) across
Agent tool-loop turns and memory, below.

## Uniform control: `GenerationOptions`

```php
use MacroLLM\Message\GenerationOptions;

$options = new GenerationOptions(reasoningEffort: 'low', includeReasoning: true);
```

`reasoningEffort` accepts `none|minimal|low|medium|high|xhigh|max` (validated by
`GenerationOptions`'s constructor; an unrecognized value throws `InvalidGenerationOptionsException`
before anything is built). `includeReasoning` is a plain `?bool`. Both are optional and `null` means
"let the provider decide" — never sent.

Only a provider that actually supports the requested value is asked for it: an unsupported
combination throws `UnsupportedGenerationOptionException` before the request leaves the package,
the same contract `GenerationOptions`' other fields (e.g. Anthropic's `seed`) already follow.

### Mapping table

| Provider | `reasoningEffort` | `includeReasoning` |
| --- | --- | --- |
| OpenAI-compatible | `reasoning_effort` = value. A request-level value wins over the provider's `ProviderConfig::$reasoningEffort` default (both may be set; no conflict is raised, the request simply replaces the default). | Not mapped — these servers always return reasoning text when the model produces it. |
| Anthropic | `none` → `"thinking": {"type": "disabled"}`. `low\|medium\|high\|xhigh\|max` → `"thinking": {"type": "adaptive"}` + `"output_config": {"effort": value}`. `minimal` is not a valid Anthropic effort → `UnsupportedGenerationOptionException` before sending. **The legacy `thinking: {"type": "enabled", "budget_tokens": N}` form is deprecated and rejected with 400 by Claude 4.7+; this package never emits it.** | Thinking is ON by default in the Messages API, so `includeReasoning` alone changes nothing on Anthropic — documented here rather than silently ignored. |
| Gemini | `minimal\|low\|medium\|high\|xhigh` → `generationConfig.thinkingConfig.thinkingLevel` (uppercased). `none` and `max` have no verified wire value for this field → `UnsupportedGenerationOptionException` before sending. | `true` → `generationConfig.thinkingConfig.includeThoughts = true`. Merged into whatever `generationConfig` T1's options or structured output already built, never clobbering it. |
| Cohere | Any non-null value → `UnsupportedGenerationOptionException` before sending. | Any non-null value → `UnsupportedGenerationOptionException` before sending. |

No reasoning option set → every provider's payload is byte-identical to before T7a.

## Visible reasoning

`InternalResponse::$reasoning` (`?string`, default `null`) carries the model's reasoning text,
separate from `$content` so it never mixes into the answer a caller displays by default:

```php
$response = $llm->chat($request);
echo $response->reasoning;  // null when the model didn't reason, or the provider didn't return it
echo $response->content;
```

Parsed per provider:

- **OpenAI-compatible**: `message.reasoning` (seen live on Ollama) or `message.reasoning_content`
  (DeepSeek-style servers) on a non-stream response; `delta.reasoning` / `delta.reasoning_content`
  on each stream chunk.
- **Anthropic**: every non-empty `thinking` block's text, concatenated in order. `redacted_thinking`
  blocks carry no text (encrypted data only) and contribute nothing to `$reasoning`. On a stream,
  `thinking_delta` events carry the fragment; `signature_delta` is T7b's concern and is not surfaced
  here.
- **Gemini**: parts with `"thought": true` go to `$reasoning`, never to `$content` — a thought part's
  text is never mixed into the answer. The same separation applies to each stream chunk's text vs.
  `reasoningDelta`.
- **Cohere**: never populated (Cohere's Chat v2 reference documents no reasoning control or visible
  reasoning field).

### Streaming: `StreamChunk::$reasoningDelta`

`MacroLLM\Message\StreamChunk` carries a `string $reasoningDelta = ''` fragment, separate from
`$delta` (text). `MacroLLM::stream()` concatenates every `reasoningDelta` it sees into the final
chunk's `InternalResponse::$reasoning` (`null` when no provider ever sent one).

### Frontend: `UiMessageStream`

`MacroLLM\Frontend\UiMessageStream` emits the Vercel AI SDK UI message stream protocol's
`reasoning-start` / `reasoning-delta` / `reasoning-end` parts for every `reasoningDelta` it sees,
and always closes the open reasoning block (`reasoning-end`) before a `text-start` or
`tool-input-start` part begins — a reasoning block never straddles a text or tool part.

## Preserving reasoning state across tool-use turns (T7b)

Anthropic's rule for the Messages API is explicit: **"When you return a tool result, send the
assistant message whole, with every `thinking` and `redacted_thinking` block in its original
order."** Dropping all of them loses Claude's reasoning even when there's no error; editing,
reordering, or dropping only some of them can get the request rejected with a 400; keeping
`thinking` but dropping `redacted_thinking` can also 400. Gemini's analogous rule: a `thoughtSignature`
attached to a part (including a `functionCall` part) must be resent exactly on the next turn, or the
response can come back with `finishReason: MISSING_THOUGHT_SIGNATURE`.

This package carries that state opaquely on `InternalMessage::$providerState` (`?array`, default
`null`, last constructor/factory parameter — backward compatible), keyed by provider family:

```php
[
    'anthropic' => [ /* ordered content blocks, exactly as the API returned them */
        ['type' => 'thinking', 'thinking' => '...', 'signature' => '...'],
        ['type' => 'redacted_thinking', 'data' => '...'],
    ],
    'gemini' => [
        'functionCalls' => [0 => 'signature-for-first-call', 2 => 'signature-for-third-call'],
        'text' => 'signature-for-the-text-part-or-null',
    ],
]
```

`InternalResponse::$providerState` carries the same shape, populated by `toResponse()` on a
non-stream call and assembled incrementally during a stream by
`MacroLLM\Message\ProviderStateAccumulator` — from Anthropic's `content_block_start` (thinking
start, or a whole `redacted_thinking` block) + `thinking_delta` + `signature_delta` events, or from
Gemini's `thoughtSignature` field on each streamed part. `Agent::run()` and `Agent::stream()` both
copy `$response->providerState` onto the assistant `InternalMessage` they append to the request and
to memory, through `recordAssistantResponse()` / `runToolTurn()` — so the state a provider returned
on turn N is exactly what travels back on turn N+1.

On the way out, `AnthropicProvider::toPayload()`'s message mapping emits the carried blocks FIRST,
unmodified, in their original order — before any text or `tool_use` block — matching the API's own
example. `GeminiProvider` re-attaches each `thoughtSignature` to the part it belongs to: a
`functionCall` part by its position among that message's tool calls, or the text part.

A message with no `providerState` maps exactly as it did before T7b — this is purely additive. A
provider of a DIFFERENT family ignores a state it does not recognize (it only ever reads its own
key), so **a failover from Anthropic to Gemini (or to any OpenAI-compatible server) cannot carry
reasoning state across that hop**: the receiving provider has no opaque block to resend, and the
model starts that turn without the discarded provider's reasoning. This is accepted as a documented
limitation, not a bug — there is no shared encoding between providers for an opaque, provider-signed
block.

Every conversation memory driver (`InMemoryMemory`, `FileMemory`, `SqliteMemory`, `RedisMemory`)
persists `providerState` losslessly alongside the rest of the message; `NullMemory` discards
everything as always. Data written before T7b has no `provider_state` field/column and still loads
(treated as `null`).
