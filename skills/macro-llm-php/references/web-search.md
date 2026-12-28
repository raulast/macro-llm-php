# Web search (server-side tool)

odd/tasks/model-capabilities.md T4/S4. Scope: web search only, per the task's recommendation
("empezando por la búsqueda web"); code execution, computer use, and Gemini `url_context` are not
covered.

## `WebSearch` / `GenerationOptions::$webSearch`

`MacroLLM\Message\WebSearch` offers the tool when set on `GenerationOptions::$webSearch` (null = not
offered, the default). Constructor validation, before anything is sent:

- `$maxUses` — `?int`, must be `>= 1`.
- `$allowedDomains` / `$blockedDomains` — mutually exclusive (Anthropic 400s if both are set).
- `$userLocation` — `?array` with at least one of `city`, `region`, `country`, `timezone`.

## Provider support matrix

| Provider | Support |
| --- | --- |
| Anthropic | `web_search_20250305` server tool, all models |
| Gemini | `google_search` tool |
| OpenAI (Chat Completions), Ollama | Unsupported — `UnsupportedGenerationOptionException`, zero requests sent |
| Cohere | Unsupported — `UnsupportedGenerationOptionException`, zero requests sent |

OpenAI's Chat Completions web search only exists through specialized always-search models
(`gpt-5-search-api`); the documented parameter for it belongs to the Responses API, not Chat
Completions, so it is never guessed here.

## Anthropic

### Request

`AnthropicProvider::toPayload()` appends one tool entry after any regular tools:

```json
{"type": "web_search_20250305", "name": "web_search", "max_uses": 5,
 "allowed_domains": ["example.com"], "user_location": {"type": "approximate", "city": "Rosario"}}
```

`max_uses`, `allowed_domains`/`blocked_domains`, `user_location` are only present when set.
`web_search_20250305` is used unconditionally — the newer `web_search_20260209`/`web_search_20260318`
versions (dynamic filtering, `response_inclusion`) are not implemented; the oldest version has the
widest platform support.

### Response — server tool blocks are not tool calls

`server_tool_use` (the query the model asked for) and `web_search_tool_result` (the results, carrying
`encrypted_content`) are emitted by Anthropic itself, never executed by this package's `Agent`:
`AnthropicProvider::toResponse()` never turns them into a `ToolCall`. They are kept unchanged, in
original order, inside `InternalResponse::$providerState['anthropic']` (the same mechanism
`caching.md`/`reasoning.md` describe for thinking blocks), so `InternalMessage::assistant(...,
providerState: ...)` carries them to the next turn and `AnthropicProvider::mapMessage()` re-emits them
byte-for-byte before any `tool_use`/text block — required because Anthropic 400s if
`encrypted_content` is modified on resend.

Citations of type `web_search_result_location` (`url`, `title`, `cited_text`, `encrypted_index`) are
parsed by the same `Citation::fromAnthropic()` path `citations.md` documents for document citations;
`encrypted_index` is not a dedicated `Citation` field and lives in `$raw`.

### Usage and cost

`server_tool_use.web_search_requests` → `Usage::$webSearchRequests` (default 0, failed searches are
not billed by Anthropic and are not reported here either). `ModelPrice::costFor()` adds
`$10 / 1,000 * webSearchRequests` as `Cost::$toolCost`, included in `Cost::$total`; every other
provider's `toolCost` stays `0.0`.

### Streaming — documented limitation

`server_tool_use`/`web_search_tool_result` blocks are reassembled from `content_block_start` the same
way `thinking`/`redacted_thinking` blocks are (T7b's `ProviderStateAccumulator::anthropicStart()`):
this only captures the block when it arrives **whole**. A `server_tool_use` block whose `input`
instead streams via `input_json_delta` events is **not** reassembled: `AnthropicProvider::
parseStreamEvent()` is stateless per call and has no way to tell that delta apart from an ordinary
`tool_use` argument delta at the same block index. Not verified live (no Anthropic key) whether
`server_tool_use` ever actually streams incrementally in practice.

## Gemini

`GeminiProvider::toPayload()` adds `{"google_search": {}}` to the `tools` array, alongside
`functionDeclarations` when the request also has ordinary tools — the reference does not say this
combination is forbidden, but it is **not verified live**.

`candidate.groundingMetadata` is parsed into:

- One `Citation` (`$type = 'web_grounding'`) per `(groundingSupports[i], groundingChunkIndices[j])`
  pair: `$url`/`$title` from `groundingChunks[j].web`, `$citedText` from the support's
  `segment.text`, `$contentStart`/`$contentEnd` from `segment.startIndex`/`endIndex` **unconverted**
  — the reference does not state whether these are byte or character offsets, so they are not assumed
  to line up with this package's byte-based (`strlen()`) offsets used for Anthropic citations.
- `InternalResponse::$grounding = ['queries' => webSearchQueries, 'renderedContent' =>
  searchEntryPoint.renderedContent]`, `null` when the response carries no `groundingMetadata`.

**ToS note**: Google's terms require showing `searchEntryPoint.renderedContent`'s search-suggestions
widget whenever grounded results are displayed to an end user. This package exposes
`renderedContent` on `$grounding` precisely so a caller can honour that; it is never dropped
silently.

### Pricing — not costed

Gemini 3+ bills web search per executed query with a 5,000/month free tier, then $14/1,000;
`webSearchQueries` on the response is explicitly **not** a billing count. `Usage` carries no
Gemini search-request count, so `ModelPrice::costFor()` never adds a tool cost for Gemini — this is
not "free", it is unknown, and is never guessed as $0 by this package.
