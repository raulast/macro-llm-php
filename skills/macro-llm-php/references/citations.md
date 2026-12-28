# Citations (document/PDF parts)

odd/tasks/model-capabilities.md T3/S3. See `core-types.md` "Passing files" for `ContentPart::document()`
and the per-provider document support matrix.

## `Citation`

`MacroLLM\Message\Citation` — one citation attached to a span of `InternalResponse::$content`.
Response content is the concatenation of text blocks; `$contentStart`/`$contentEnd` locate the text
block a citation was attached to within that concatenation ([start, end), byte offsets). The citation
may additionally narrow that to a range of the **source document** via the optional fields below —
these come straight from Anthropic's wire shapes and are `null` when not present for a given
`$type`:

- `$type` — `char_location`\|`page_location`\|`content_block_location`\|`web_search_result_location`\|`search_result_location` (string; Anthropic's own citation type names, not an enum, since `search_result_location`/`web_search_result_location` shapes were not fully captured — see `$raw`)
- `$citedText`, `$documentIndex` (0-based across all document blocks in the request), `$documentTitle`
- `char_location`: `$startCharIndex`, `$endCharIndex`
- `page_location`: `$startPageNumber`, `$endPageNumber` (1-indexed, end exclusive)
- `content_block_location`: `$startBlockIndex`, `$endBlockIndex`
- web result citations: `$url`, `$title`
- `$raw` — the full provider array, so an unmapped/future field is never silently dropped

`InternalResponse::$citations` is a `Citation[]`, empty unless Anthropic returned document citations
(only possible when `ContentPart::document(..., citations: true)` was sent).

## Non-stream parsing

`AnthropicProvider::toResponse()` walks `content[]`; for each `text` block it tracks the block's
`[start, end)` in the content built so far, and wraps every entry in that block's `citations` array
(when present) as a `Citation::fromAnthropic($raw, $start, $end)`.

## Stream parsing

Citations stream as `content_block_delta` events of `delta.type == "citations_delta"`, appended to
whichever text block is currently open (`index`). `AnthropicProvider::parseStreamEvent()` surfaces
two pieces for the caller to reassemble: a text `content_block_start` event now returns a
`StreamChunk` with `textBlockIndex` set (marks where that block begins); every `text_delta` chunk also
carries its `textBlockIndex`; a `citations_delta` event returns a chunk with `citationFragment =
['blockIndex' => int, 'citation' => array]` and an empty `delta`.

`MacroLLM::stream()` reassembles these into `InternalResponse::$citations` once the stream finishes:
one pass over the collected chunks tracks each `textBlockIndex`'s `[start, end)` in the final
concatenated content (the running length before its first chunk and after its last), then maps every
collected `citationFragment` to a `Citation::fromAnthropic()` using its block's offsets.

## Incompatibilities

- Anthropic: citations and structured output (`ResponseFormat` / `output_config.format`) cannot be
  combined (400) — refused with `StructuredOutputUnsupportedException` before sending.
- Every other provider: requesting `citations: true` on a document part throws
  `UnsupportedMediaException` before sending (no documented citations shape).

## Frontend streaming

`UiMessageStream` does not synthesize a "source" part shape for citations — the Vercel AI SDK UI
message stream protocol's source-part shape was not captured in this package's research (L17), and
inventing one would commit to an unverified wire format. Citations remain available only on
`InternalResponse::$citations` after the stream finishes; a consumer that needs them in the UI
protocol must map them itself.
