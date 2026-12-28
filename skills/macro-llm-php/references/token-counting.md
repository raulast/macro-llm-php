# Counting tokens

`MacroLLM::countTokens(InternalRequest $request, ?string $provider = null): TokenCount` answers "how many
input tokens will this request cost?" **before** sending it. It uses the provider's own counting wire
route when the resolved provider implements `MacroLLM\Contract\TokenCountingProviderInterface`; otherwise
it falls back to the local byte-based estimate (`MacroLLM\Context\EstimatingTokenCounter`). It never
throws for a provider with no counting endpoint.

`TokenCount` carries:

- `inputTokens` (int)
- `source`: `'provider'` | `'provider-estimate'` | `'local-estimate'`
- `provider`, `model`
- `cachedTokens` (Gemini only, 0 otherwise)
- `details` (provider-specific extras, e.g. Gemini's `promptTokensDetails`)

**Be honest about `source`**: the user asked for "conteo exacto", but no provider guarantees the count it
*bills* except via a response's own `usage` field. `'provider'` means the real tokenizer ran and the
number is as exact as that endpoint gets; `'provider-estimate'` means the provider itself documents the
number as approximate; `'local-estimate'` means no provider tokenizer ran at all.

| Provider | Method | `source` | Cost |
| --- | --- | --- | --- |
| Anthropic | `POST /v1/messages/count_tokens` | `provider-estimate` (Anthropic: "might differ by a small amount") | Free, separate RPM limits |
| Gemini | `POST /v1beta/models/{model}:countTokens` | `provider` | Free |
| OpenAI (`OpenAIProvider` only) | `POST /v1/responses/input_tokens` | `provider` for plain-text messages; `local-estimate` if any message is multimodal or carries a tool call/result (not representable as a Responses `EasyInputMessage`) | Free |
| Ollama | A real chat completion with `max_tokens: 1`, `stream: false` | `provider` (its real tokenizer) | Runs the model for one output token (local, so effectively free, but not instantaneous) |
| Other OpenAI-compatible servers (Groq, Azure, etc.), Cohere | No counting endpoint implemented | `local-estimate` | Free |

Anthropic's `countTokens()` rejects, before sending anything: document parts sourced from a `url` (only
base64 is accepted by `count_tokens`) and server tools (web search) — both are an `invalid_request_error`
on the wire, so this package never gives Anthropic the chance to say so.

## Provider fields are counted too

`chat()` adds the provider's own body fields (`reasoning_effort`, `extra_body`) after building the payload, and
they can change the prompt: on Ollama `qwen3:0.6b`, `reasoning_effort: none` turned a 23-token prompt into 29
(measured 2026-12-28). `countTokens()` computes those fields exactly as `chat()` does, so on Ollama, where the
count is the chat request itself, the number matches the real call (`source: 'provider'`). Gemini's and OpenAI's
count endpoints have a different shape with no verified equivalent for those fields: when any are configured the
result is reported as `'provider-estimate'` rather than claiming an exactness it does not have. Anthropic is always
`'provider-estimate'`.

