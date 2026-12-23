# Reasoning: uniform control and visible text

S7 gap: thinking-model reasoning text was never exposed, and each provider controls it differently.
T7a closes both halves — control and visibility — for one turn. T7b (preserving provider reasoning
state, e.g. Anthropic signatures, across Agent tool-loop turns) is a separate, later unit.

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
