# Core Types

The value objects, enums, registries, and orchestration primitives that make up the
MacroLLM core domain, with their canonical namespace and purpose.

## Namespace root

`MacroLLM\` is the namespace root, PSR-4 mapped to `src/`. Every class below resolves
to a file under that tree (for example `MacroLLM\Message\InternalRequest` maps to
`src/Message/InternalRequest.php`).

## Type table

| Class | Namespace | Description |
|---|---|---|
| `MacroLLM` | `MacroLLM` | Main entry point |
| `InternalRequest` | `MacroLLM\Message` | Provider-agnostic request |
| `InternalResponse` | `MacroLLM\Message` | Provider-agnostic response |
| `InternalMessage` | `MacroLLM\Message` | Single conversation turn (text or `ContentPart[]` for multimodal); `$providerState` (`?array`, default `null`) carries opaque, provider-family-scoped reasoning state on an assistant message (Anthropic thinking/redacted_thinking blocks + signatures, Gemini thoughtSignature per part) — see `reasoning.md` T7b |
| `StreamChunk` | `MacroLLM\Message` | Streaming delta, optionally carrying `ToolCallDelta` fragments, `Usage` reported by that event, and/or a `providerStateFragment` (T7b) |
| `ToolCallDelta` | `MacroLLM\Message` | One tool-call fragment arriving mid-stream (`index`, `id`, `name`, `argumentsDelta`) |
| `StreamAccumulator` | `MacroLLM\Message` | Assembles `ToolCallDelta` fragments across one stream into complete `ToolCall`s |
| `ProviderStateAccumulator` | `MacroLLM\Message` | Assembles `StreamChunk::$providerStateFragment` fragments across one stream into `InternalResponse::$providerState` (T7b) |
| `Usage` | `MacroLLM\Message` | Token usage metadata; `$reported` (default `true`) is `false` when the provider response carried no usage at all, `$breakdownReported` (default `true`) is `false` when the provider gave only a total with no prompt/completion split (S5) |
| `Role` (enum) | `MacroLLM\Message` | system\|user\|assistant\|tool |
| `FinishReason` (enum) | `MacroLLM\Message` | Stop\|ToolCalls\|Length\|ContentFilter\|Error |
| `ContentPart` | `MacroLLM\Message` | Single part within a multimodal message |
| `ContentPartType` (enum) | `MacroLLM\Message` | Text\|ImageUrl\|ImageBase64\|ImageMedia\|Audio\|Document |
| `MediaFile` | `MacroLLM\Message` | File (image, audio, or PDF document) passed by path, base64, or URL; converted to whatever each provider accepts |
| `Citation` | `MacroLLM\Message` | A citation attached to a span of `InternalResponse::$content` (Anthropic document citations, T3) |
| `ResponseFormat` | `MacroLLM\Message` | Structured output — JSON or JSON Schema enforcement |
| `GenerationOptions` | `MacroLLM\Message` | Generation parameters: `temperature`, `maxTokens`, `topP`, `stop`, `seed`, `toolChoice`, `parallelToolCalls` |
| `ToolChoice` | `MacroLLM\Message` | Uniform tool-call forcing: `auto()`, `required()`, `none()`, `tool(name)` |
| `ToolDefinition` | `MacroLLM\Tool` | Tool name+schema+callable |
| `ToolCall` | `MacroLLM\Tool` | Model-issued tool invocation |
| `ToolWire` | `MacroLLM\Tool` | Wire shapes: empty schema maps (`properties`, `$defs`, ...) encode as `{}`; tool-call `arguments` accepted as JSON string or decoded object |
| `ToolResult` | `MacroLLM\Tool` | Tool execution output |
| `Config` | `MacroLLM\Config` | Package configuration |
| `ProviderConfig` | `MacroLLM\Config` | Per-provider settings (`timeout`/`retries` are `?int`) |
| `Skill` (abstract) | `MacroLLM\Skill` | Reusable prompt+tools bundle |
| `GenericSkill` | `MacroLLM\Skill` | Concrete Skill for inline/DB hydration |
| `AgentConfig` | `MacroLLM\Agent` | Agent configuration |
| `AgentStep` | `MacroLLM\Agent` | Value object for a single loop event |
| `AgentStepType` (enum) | `MacroLLM\Agent` | LlmResponse\|ToolCall\|ToolResult\|FinalResponse |
| `Agent` | `MacroLLM\Agent` | Autonomous tool-call loop |
| `NullMemory` | `MacroLLM\Agent\Memory` | Stateless memory (default) |
| `InMemoryMemory` | `MacroLLM\Agent\Memory` | Stateful in-process memory |
| `SqliteMemory` | `MacroLLM\Agent\Memory` | SQLite-backed persistent memory (PDO, no extra deps) |
| `RedisMemory` | `MacroLLM\Agent\Memory` | Redis-backed memory (phpredis or Predis) |
| `FileMemory` | `MacroLLM\Agent\Memory` | File-backed memory (JSON on disk) |
| `Orchestrator` | `MacroLLM\Orchestration` | Multi-agent coordinator |
| `OrchestratorResult` | `MacroLLM\Orchestration` | Aggregated agent outcomes |
| `AgentOutcome` | `MacroLLM\Orchestration` | Single agent result |
| `ConditionalRoute` | `MacroLLM\Orchestration` | Agent + condition pair for conditional routing |
| `RoutingStrategy` (enum) | `MacroLLM\Orchestration` | Sequential\|Parallel\|Conditional |
| `ErrorStrategy` (enum) | `MacroLLM\Orchestration` | Stop\|Continue |
| `MCPClient` | `MacroLLM\Mcp` | MCP server consumer |
| `MCPServer` | `MacroLLM\Mcp` | MCP server implementation |
| `MCPServerMiddleware` | `MacroLLM\Mcp` | PSR-15 MCP middleware |
| `HttpClient` | `MacroLLM\Http` | Thin Guzzle wrapper (retry/backoff built-in) |
 | `SseEventReader` | `MacroLLM\Http` | Splits a live response body into complete SSE events incrementally, as bytes arrive |

## Additional types

These types live in the same core domain but were missing from the earlier summary table.
They are documented here so the full surface is discoverable from one place.

| Class | Namespace | Description |
|---|---|---|
| `EnvResolver` | `MacroLLM\Config` | Expands `${VAR}` placeholders from the process environment (`$_ENV` then `getenv()`); unresolved placeholders are left untouched |
| `ToolStatus` (enum) | `MacroLLM\Tool` | Execution outcome of a tool call: ok\|error |
| `ImageSize` (enum) | `MacroLLM\Message` | Aspect ratio hint for image generation: square\|portrait\|landscape |
| `EmbeddingRequest` | `MacroLLM\Message` | Inputs plus optional dimensions and model |
| `EmbeddingResponse` | `MacroLLM\Message` | Vector list plus `Usage` |
| `ImageRequest` | `MacroLLM\Message` | Prompt, `ImageSize`, quality, count, and optional model |
| `ImageResponse` | `MacroLLM\Message` | Generated images (base64) with a `first()` helper |
| `AudioRequest` | `MacroLLM\Message` | Text-to-speech input: text, voice, instructions, format, model |
| `AudioResponse` | `MacroLLM\Message` | Raw binary audio plus format, with `store(string $path)` |
| `TranscriptionRequest` | `MacroLLM\Message` | Speech-to-text input: file path (or `::from(MediaFile\|string)`), optional language and model |
| `TranslationRequest` | `MacroLLM\Message` | Speech translation input: file path (or `::from(MediaFile\|string)`), optional target language, source language hint, and model |
| `TranscriptionResponse` | `MacroLLM\Message` | Transcribed text plus optional diarization segments |
| `RerankingRequest` | `MacroLLM\Message` | Query plus candidate documents, optional limit and model |
| `RerankingResponse` | `MacroLLM\Message` | Ranked results with a `first()` helper |
| `RankedDocument` | `MacroLLM\Message` | A document with its original index and relevance score |
| `ToolRegistry` | `MacroLLM\Registry` | Registers tool definitions and resolves them by name |
| `SkillRegistry` | `MacroLLM\Registry` | Registers skills after validating their referenced tools exist |
| `ProviderRegistry` | `MacroLLM\Registry` | Registers provider instances and resolves them by name |
| `FiberStrategy` | `MacroLLM\Orchestration\Strategy` | Secondary concurrency strategy using PHP Fibers for cooperative scheduling |
| `GuzzleConcurrentStrategy` | `MacroLLM\Orchestration\Strategy` | Primary concurrency strategy using Guzzle Promises (`Utils::settle`) |

## Enum values

Backing values are part of the wire contract with providers. Use these exact strings;
a case performed against the wrong backing value silently changes behavior.

- `Role` (string, `MacroLLM\Message`): `system`, `user`, `assistant`, `tool`
- `FinishReason` (string, `MacroLLM\Message`): `stop`, `tool_calls`, `length`,
  `content_filter`, `error`
- `ContentPartType` (string, `MacroLLM\Message`): `text`, `image_url`, `image_base64`,
  `image_media`, `audio`
- `AgentStepType` (string, `MacroLLM\Agent`): `llm_response`, `tool_call`,
  `tool_result`, `final_response`
- `ToolStatus` (string, `MacroLLM\Tool`): `ok`, `error`
- `ImageSize` (string, `MacroLLM\Message`): `square`, `portrait`, `landscape`
- `RoutingStrategy` (pure enum, `MacroLLM\Orchestration`): no backing value; cases are
  `Sequential`, `Parallel`, `Conditional`
- `ErrorStrategy` (pure enum, `MacroLLM\Orchestration`): no backing value; cases are
  `Stop`, `Continue`

### Correction: `FinishReason::Error` exists

Earlier documentation listed `FinishReason` as only `Stop|ToolCalls|Length|ContentFilter`.
That table was **stale**. The source declares a fifth case, `Error`, backed by `'error'`.
Code that switches over `FinishReason` must handle `Error` as well, or it will fall
through to an unhandled branch.

## Immutability and dependency boundaries

Request and response value objects are `readonly`: properties are set once in the
constructor and never mutated afterwards, so a request or response instance can be
safely shared, cached, or passed between layers without defensive copying. The core
domain — `Message`, `Contract`, and `Registry` — has zero framework dependencies. Nothing
in those namespaces imports Laravel, Slim, or any other integration package, which keeps
the domain layer portable and testable in isolation. Framework glue lives only in
`MacroLLM\Integration`.

## Passing files (images, audio, and documents)

`MediaFile` (`MacroLLM\Message`) accepts a file three ways — the package converts it to
whatever each provider needs on the wire:

- `MediaFile::fromPath(string $path, ?string $mimeType = null)` — local file; mime guessed
  from the extension when omitted.
- `MediaFile::fromBase64(string $base64, string $mimeType)` — raw base64, no data URI prefix.
- `MediaFile::fromUrl(string $url, ?string $mimeType = null, int $maxBytes = 20_971_520, ?MediaPolicy $policy = null)` —
  `http`/`https` only. **Lazy**: nothing is fetched until `base64()`/`bytes()` is called, and
  the fetch is cached (raw bytes, not a second base64 copy). The fetch uses a 10s connect / 30s
  total timeout, follows at most 3 redirects, enforces `$maxBytes` via `Content-Length` and the
  actual bytes read, and throws `MediaFileException` on a non-2xx response, a disallowed scheme,
  or an oversized body. `$maxBytes` passed here wins over `$policy->maxBytes`; omit it to use the
  policy's limit.
- `MediaFile::from(string $input, ?string $mimeType = null, ?MediaPolicy $policy = null)` —
  auto-detects, in order: a `data:<mime>;base64,<payload>` URI, an `http(s)://` URL, any other
  `scheme://` (rejected), a local file path (**only** when it resolves under one of
  `$policy->allowedPathRoots`; with the default policy a string is never read from the
  filesystem here), then strict base64 (mime given or sniffed from magic bytes; otherwise an
  exception asking for `$mimeType`). `MediaFile::fromPath()` is unaffected — it is explicit
  intent and never needs a root.

### MediaPolicy (SSRF and local-file-read guard, S10)

Every call that may fetch a URL or read a local path from a string takes an optional
`?MediaPolicy $policy = null` (`MediaFile::fromUrl()`, `MediaFile::from()`,
`ContentPart::image()`/`audio()`, `TranscriptionRequest::from()`, `TranslationRequest::from()`).
`MediaPolicy` is immutable (`final`, `readonly` properties) and there is no global/static policy —
every call site decides its own.

```php
use MacroLLM\Message\MediaPolicy;

MediaPolicy::default(); // allowPrivateNetworks: false, allowedPathRoots: [], maxBytes: 20 MB

$policy = MediaPolicy::default()
    ->withAllowPrivateNetworks(true)   // opt in to fetching 127.x, 10.x, 192.168.x, etc. (e.g. a local test server)
    ->withAllowedPathRoots(['/var/app/uploads'])
    ->withMaxBytes(5 * 1024 * 1024);
```

**SSRF (default: blocked).** When `fromUrl()`/`from()` fetches a URL, the host is resolved
(A and AAAA records; an IP literal is used directly) and every resolved address is checked
against the private/reserved ranges: `0.0.0.0/8`, `127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`,
`192.168.0.0/16`, `169.254.0.0/16` (includes the cloud metadata address `169.254.169.254`),
`100.64.0.0/10`, `::1`, `::`, `fc00::/7`, `fe80::/10`, and an IPv4-mapped IPv6 address
(`::ffff:0:0/96`) whose mapped address is itself blocked. If **any** resolved address is
blocked, the fetch is rejected with a `MediaFileException` naming the host and pointing at
`allowPrivateNetworks`. Redirects are followed manually (Guzzle's automatic redirect-following
is disabled): **every hop** is resolved, validated, and pinned to its own validated IP
(`CURLOPT_RESOLVE`, scoped to that one request) before it is fetched, so a redirect can never
reuse a stale DNS pin from an earlier hop and a DNS-rebind between hops is closed. A redirect to
a private address, a non-http(s) scheme, or a 4th hop aborts the fetch. Set
`allowPrivateNetworks: true` to fetch from a local/private service on purpose (e.g.
`http://127.0.0.1:8768/file.wav` against a local Ollama).

**ext-curl is required for safe fetching.** Pinning only works over curl's `CURLOPT_RESOLVE`;
when `allowPrivateNetworks` is `false` (the default), `MediaFile` always builds a `CurlHandler`
for the production transport and throws a `MediaFileException` up front if `ext-curl` is not
loaded, rather than silently fetching unpinned. There is no way to opt into an unpinned fetch
other than `allowPrivateNetworks: true`. `MediaPolicy::withHttpHandlerFactory()` /
`withDnsResolver()` are test-only seams for injecting a `MockHandler`; production code never
needs them.

**Local path reads (default: none).** `MediaFile::from(string)` only treats its argument as a
file path when the resolved real path (symlinks followed) falls under one of
`$policy->allowedPathRoots` (prefix match on the root's own real path plus a path separator, so
`/var/app-evil` never matches an allowed root `/var/app`, and `..` traversal or a symlink
escaping the root is rejected). With the default policy (no roots), `from()` never touches the
filesystem for a string argument and falls through to the base64 branch, ending in the same
"neither an http(s) URL, an existing file path, nor valid base64" error whether the path exists
or not — it never reveals which. `MediaFile::fromPath()` stays unrestricted: calling it directly
is explicit intent and does not need `allowedPathRoots`.

Used in chat via `ContentPart::image(MediaFile|string $file, ?MediaPolicy $policy = null)`,
`ContentPart::audio(MediaFile|string $file, ?MediaPolicy $policy = null)`, and
`ContentPart::document(MediaFile|string $file, ?string $title = null, ?string $context = null, bool $citations = false, ?MediaPolicy $policy = null)`
(a string argument is passed through `MediaFile::from($file, policy: $policy)`).

### Documents (PDF)

`ContentPart::document()` carries a PDF (sniffed from the `%PDF-` magic bytes or a `.pdf`
extension). `$title`/`$context` are kept on the part for future use only — no provider has a
verified wire field for them yet (odd/tasks/model-capabilities.md L3) — and `$citations` requests
citation tracking where supported. Provider support:

| Provider | Document support | Citations |
|---|---|---|
| Anthropic | `{"type":"document","source":{...}}`, `application/pdf` only; other MIME types throw `UnsupportedMediaException` before sending | `citations: {"enabled": true}` on the document block; **incompatible with structured output** (`ResponseFormat`) — throws `StructuredOutputUnsupportedException` before sending rather than letting Anthropic's 400 happen |
| OpenAI, Azure OpenAI | `{"type":"file","file":{"filename":...,"file_data":"data:application/pdf;base64,..."}}`; a URL `MediaFile` is fetched locally first (`file_url` is not supported on Chat Completions) | not documented on Chat Completions; `$citations` throws `UnsupportedMediaException` |
| Ollama and every other OpenAI-compatible provider (Groq, DeepSeek, Mistral, xAI, OpenRouter, LlamaCpp, OpenCodeZenGo) | none — throws `UnsupportedMediaException` before sending (Ollama measured a 400) | n/a |
| Gemini | sent through the same generic `inlineData` Blob used for images/audio (inferred from the API reference, not a dedicated document part) | not documented — `$citations` throws `UnsupportedMediaException` |
| Cohere | none — throws `UnsupportedMediaException` before sending | n/a |

See `citations.md` for how a citation comes back on the response.

`TranscriptionRequest::from(MediaFile|string $file, ?string $language = null, ?string $model = null, ?MediaPolicy $policy = null)`
and `TranslationRequest::from(MediaFile|string $file, ?string $toLanguage = null, ?string $language = null, ?string $model = null, ?MediaPolicy $policy = null)`
accept the same unified input as chat; a string goes through `MediaFile::from($file, policy: $policy)`
— they never check the filesystem themselves. The old constructors
(`new TranscriptionRequest($path, ...)`, `new TranslationRequest($path, ...)`) still work
unchanged. `$request->filePath` stays populated for a path-based `MediaFile` and is `''` for
base64/URL input; `$request->media()` always returns the `MediaFile` to transcribe or
translate, regardless of how the request was built:

```php
$llm->transcribe(TranscriptionRequest::from('https://x/a.wav', model: 'lfm3-omni:latest'), provider: 'ollama');
$llm->transcribe(TranscriptionRequest::from(MediaFile::fromBase64($b64, 'audio/wav')), provider: 'ollama');
$llm->translate(TranslationRequest::from('/tmp/a.wav', toLanguage: 'fr'), provider: 'ollama');
```

**Transport matrix** (odd/tasks/ollama-local-support.md S9/L12):

| Provider | Image | Audio |
|---|---|---|
| OpenAI-compatible (OpenAI, Groq, DeepSeek, Mistral, etc.) | URL passthrough, or base64 data URI | base64 `input_audio` |
| Ollama | always base64 data URI (Ollama 400s on image URLs) | base64 `input_audio` |
| Anthropic | `source` url or base64 | unsupported — throws `UnsupportedMediaException` before sending |
| Gemini | always base64 `inlineData` (URLs are fetched client-side, never sent as `fileData`) | always base64 `inlineData` |
| Cohere | unsupported — throws `UnsupportedMediaException` before sending | unsupported — throws `UnsupportedMediaException` before sending |

The legacy `ContentPart::imageUrl()` / `ContentPart::imageBase64()` and
`InternalMessage::userWithImage()` are unchanged and remain the simplest path for plain
images.

**Known limit: peak memory for chat audio.** Sending a `MediaFile` as chat `input_audio` holds
several copies of the file in memory at once — the raw bytes, the base64 encoding, the JSON
payload, and the outgoing request body — measured at roughly 4-5x the file's size (e.g. ~90-100
MB peak for a 20 MB file). This is a pre-existing limit of the base64-over-JSON wire format, not
something `MediaPolicy` controls; keep `maxBytes` low enough for your deployment's memory
budget, or prefer a provider/transport that accepts the file as a URL or multipart upload
instead of base64 when the file is large.

## GenerationOptions — generation parameters

`GenerationOptions` (`MacroLLM\Message\GenerationOptions`) carries `temperature`, `maxTokens`, `topP`,
`stop` (list of up to 4 strings — OpenAI's documented limit, applied to every provider so a request
never fails only because of the provider it lands on), and `seed`. Construction validates ranges and
throws `InvalidGenerationOptionsException` on an out-of-range value: `temperature` in `[0, 2]`, `topP`
in `(0, 1]`, `maxTokens >= 1`, `stop` non-empty strings capped at 4 entries.

Pass it as `InternalRequest(..., options: $options)` or `AgentConfig(..., options: $options)` — the
request's own `options` wins when both are set. A field left `null` (or an empty `stop`) is never sent;
with no `GenerationOptions` at all, a provider payload is identical to one built without this feature.

| Provider | `temperature` | `maxTokens` | `topP` | `stop` | `seed` |
|---|---|---|---|---|---|
| OpenAI-compatible (all 10 subclasses, incl. Ollama) | `temperature` | `max_tokens` | `top_p` | `stop` | `seed` |
| Anthropic | `temperature` | `max_tokens` (default stays `4096` when unset) | `top_p` | `stop_sequences` | **unsupported** — throws `UnsupportedGenerationOptionException` before sending |
| Gemini | `generationConfig.temperature` | `generationConfig.maxOutputTokens` | `generationConfig.topP` | `generationConfig.stopSequences` | `generationConfig.seed` |
| Cohere | `temperature` | `max_tokens` | `p` | `stop_sequences` | `seed` |

Gemini merges these keys into whatever `generationConfig` the request already needed (e.g. a
`responseSchema` for structured output) rather than replacing it.

### `toolChoice` + `parallelToolCalls` (S1)

| Provider | `toolChoice` | `parallelToolCalls` |
|---|---|---|
| OpenAI-compatible | `tool_choice`: `"auto"`\|`"required"`\|`"none"`\|`{type:function,function:{name}}` | `parallel_tool_calls` (boolean) |
| Anthropic | `tool_choice`: `{type:auto}`\|`{type:any}`\|`{type:none}`\|`{type:tool,name}`. `required`/`tool` throw `InvalidGenerationOptionsException` before sending on Fable 5.2/5.1, Mythos 5.2/5.1, Opus 5.6/5.5, Sonnet 5.6/5.5 (model id prefix match) — these models 400 on forced tool use; use `auto()` instead | `false` sets `disable_parallel_tool_use: true` **inside** `tool_choice` (defaulting it to `{type:auto}` when no toolChoice was given); `true` adds nothing |
| Gemini | `toolConfig.functionCallingConfig.mode`: `AUTO`\|`ANY`\|`NONE`; `tool(name)` adds `mode: ANY, allowedFunctionNames: [name]` | **unsupported** — throws `UnsupportedGenerationOptionException` (no documented control) |
| Cohere | **unsupported** — throws `UnsupportedGenerationOptionException` (no verified mapping) | **unsupported** — throws `UnsupportedGenerationOptionException` |

`ToolChoice::tool($name)` must name a tool present in the request's `tools`, or every provider throws
`InvalidGenerationOptionsException` before sending. In an `Agent` run, `toolChoice` is applied only to the
first model turn: later turns strip it automatically so a forced tool call cannot make the tool loop run
forever; `parallelToolCalls` is unaffected and applies to every turn.

A provider `extra_body` field that names the same key `GenerationOptions` builds (e.g. `temperature`)
raises the existing `ExtraBodyConflictException` — the two are mutually exclusive per field, per request.
