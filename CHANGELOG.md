# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/) (in `0.x`, a minor release may change behaviour).

## [0.4.3] - unreleased

### Fixed

- **A streamed response keeps the provider's `total_tokens`** when the provider reports only the total: it
  was recomputed as prompt + completion and became 0, while the same response without streaming kept it.
- **`composer.json` now requires PHP `^8.2`.** The package has declared `readonly` classes since `0.1.0`,
  which `require 8.1` could never satisfy; a PHP 8.1 install failed at runtime instead of being blocked
  by Composer at install time. Reported by contextchatbot.
- **A connection failure is now `ProviderUnreachableException`, a `MacroLLMException` subclass, instead of a
  bare `\RuntimeException`.** `HttpClient::guard()` wrapped a Guzzle `ConnectException` as
  `new \RuntimeException('Connection failed: ...')`, so a caller doing `catch (MacroLLMException $e)` never
  caught a transport failure. The new exception still extends `\RuntimeException`, so an existing
  `catch (\RuntimeException $e)` keeps working, and it is still explicitly failoverable with reason
  `connection_failed` in `FailoverPolicy`, so a configured fallback chain hops on a connection failure exactly
  as before. Reported by contextchatbot.
- **"No provider configured", "Provider does not support X" and "No provider available" are now
  `UnsupportedCapabilityException`, a `MacroLLMException` subclass, instead of a bare `\RuntimeException`.**
  These are raised before any request is sent (embeddings, images, audio, transcription, translation,
  reranking, decisions, batch) and are never part of a failover chain, so this is a pure hierarchy change:
  message text is unchanged and `catch (\RuntimeException $e)` still catches them. Reported by contextchatbot.

### Exception hierarchy

Every exception the package throws for a provider, transport, capability or validation problem extends
`MacroLLMException`, which extends `\RuntimeException`. `catch (MacroLLMException $e)` now catches
everything the package throws for those problems, including connection failures and unsupported
capabilities. See `skills/macro-llm-php/references/exceptions.md` for the full catalog and the small,
deliberate set of programmer-error exceptions (`\InvalidArgumentException` / `\LogicException`) that stay
outside this hierarchy.

### Added

- **`Usage::$reported` and `Usage::$breakdownReported`** (both `bool`, default `true`) distinguish "0 tokens"
  from "not informed" (S5). `$reported` is `false` when a provider response carried no usage at all;
  `$breakdownReported` is `false` when a provider reported only a total (e.g. only `total_tokens`), with no
  prompt/completion split — in that case `promptTokens`/`completionTokens` stay `0` and `CostCalculator` still
  returns `null` rather than a cost computed from zeros. Reported by contextchatbot.

  ```php
  $r->usage->breakdownReported // false → the provider did not report it
  ```

## [0.4.2] - 2026-12-28

### Fixed

- **`chat()` and `stream()` honour a provider's own `timeout`, `retries` and `retry_delay_ms`.** They always used
  the global values, although the config documents these as per-provider overrides: with `timeout: 240` on the
  Ollama provider, calls to a slow CPU model were still cut at the global 30 s (cURL 28). A provider without its
  own value keeps the global one. Reported by contextchatbot.

## [0.4.1] - 2026-12-28

### Fixed

- **Anthropic: results of parallel tool calls are sent in one user message.** They travelled as one user
  message per result; strict Anthropic-compatible servers (DeepSeek's `/anthropic` endpoint) answered
  HTTP 400 "tool_use ids were found without tool_result blocks immediately after", so an agent whose model
  called two tools at once failed. Found in a live check against DeepSeek.
- The 0.4.0 upgrade note named the cache fields `cachedTokens` / `cacheWriteTokens`; they are
  `Usage::$cachedPromptTokens` and `Usage::$cacheWritePromptTokens`.
- The agent recipe registered a tool without giving it to the agent: an agent only offers the tools in
  `AgentConfig::$tools` and its skills, not every tool in `$llm->tools()`.

## [0.4.0] - 2026-12-28

### Upgrading from 0.3.x

Read these before updating: each one can change what your code sees.

1. **Anthropic `Usage::$promptTokens` is now the total input**: uncached input plus cache reads plus
   cache writes. Before, it counted only the uncached part, so with prompt caching it was too low. The parts
   are available separately as `cachedPromptTokens` and `cacheWritePromptTokens`. Metrics or budgets built on
   `promptTokens` will show higher, correct numbers.
2. **Unsupported options and media now fail before sending.** A provider that cannot honour an option or a
   content part throws `UnsupportedGenerationOptionException` or `UnsupportedMediaException` instead of
   silently dropping it (for example, Cohere with an image, or a forced tool choice on a Claude model
   that rejects it). Code that relied on the silent drop must remove the option for that provider.
3. **SQLite memory migration failures are raised.** On a read-only, full or locked database the real
   error now surfaces when the memory is built, instead of being hidden and failing later in `getHistory()`
   with "no such column". An already migrated read-only database still opens and reads.
4. **HTTP errors name the provider** instead of showing its URL.
5. **Fetching media from a URL requires the curl extension.** Redirect pinning is a curl option, so the
   fetcher uses an explicit `CurlHandler` and refuses to fetch without curl rather than fetching unprotected.
6. **Streamed responses are read incrementally**: chunks arrive as the provider sends them instead of
   after the whole body has been received.
7. **Embeddings, images and audio calls no longer leak raw Guzzle exceptions.** They go through the same
   HTTP client as chat, with its base URL, headers, timeout, retry budget and error handling.

### Added

**Providers and transport**
- First-class Ollama support: chat, audio transcription and speech, speech translation to any target
  language, and typed `decide()` for Ollama SystemOne decision models.
- Provider failover: a failover policy and a configured fallback chain, handing over to the next provider
  when one fails in a survivable way (rate limit, outage).
- `extra_body` and `reasoning_effort` provider options; multipart and raw-response HTTP requests.

**Requests and responses**
- `GenerationOptions` for every provider (temperature, max tokens, top-p, stop, seed, reasoning effort),
  kept across appended turns.
- Structured output on every provider, with a schema normalizer per provider dialect that refuses what a
  provider cannot express, and a validator for decoded values. Anthropic uses native
  `output_config.format`.
- Unified media input: files as a path, base64 or URL, audio in chat; URL fetching blocks private networks,
  pins every redirect hop and fails closed without curl.
- Tool choice (`auto`, `none`, `required`, a named tool) and parallel tool call control.
- Prompt caching: cached and cache-write tokens in `Usage`, priced in `Cost`, and Anthropic
  `cache_control` (automatic or explicit breakpoints, 5-minute or 1-hour TTL).
- PDF documents (`ContentPart::document()`) and the citations models return
  (`InternalResponse::$citations`).
- Server-side web search on Anthropic and Gemini (`WebSearch`), with web citations and search cost.
- Batch API for Anthropic and OpenAI (`batchSubmit()`, `batchStatus()`, `batchResults()`,
  `batchCancel()`) at the 50% batch price.
- Token counting with each provider's tokenizer (`countTokens()`), reporting whether the number is
  `provider`, `provider-estimate` or `local-estimate`.
- Uniform reasoning control and its text in `InternalResponse::$reasoning`.

**Agents**
- Tool arguments are validated against their schema before the tool runs.
- Dangerous tools can wait for human approval.
- Streamed agent runs go through the full tool loop.
- Context window management fits each turn to a token budget.
- Input and output guardrails stop a run.
- Handoffs let the model pass the conversation to another agent.

**Streaming, cost and observability**
- Streamed tool calls are assembled for every provider; streamed responses report real usage and cost.
- Every response and agent run reports its cost.
- A PSR-3 logger adapter and a lightweight observer, covering chat, embeddings, images, audio, decisions,
  reranking, batch and token counting.
- Streaming to the Vercel AI SDK `useChat` client.

**Retrieval and testing**
- Vector retrieval with a dependency-free reference store, and a tool an agent calls to search it.
- A fake gateway that answers from a queue, with wire templates for Anthropic, Gemini and Cohere.

### Fixed

- Empty tool schema maps are sent as JSON objects, and decoded tool arguments are accepted.
- Reasoning blocks and thought signatures are resent with tool results.
- Streams keep reading after the finish event until `[DONE]`, so usage is not lost.
- PHP 8.1–8.3 compatibility in the streaming fallback.
- Long-context OpenAI cached input is priced at its own rate.

### Not covered yet

- Gemini batch and explicit `cachedContents`, OpenAI explicit cache breakpoints.
- Anthropic, Gemini and OpenAI paths added in this release were verified against official documentation
  and fixtures, not against live accounts; Ollama paths were verified live.

## [0.3.1]

See the Git history before this file was introduced.
