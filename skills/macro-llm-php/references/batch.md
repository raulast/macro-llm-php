# Batch API

odd/tasks/model-capabilities.md T5/S5. Scope: Anthropic and OpenAI. Gemini batch was not fetched for
L5 and is out of scope. Only `OpenAIProvider` and `AnthropicProvider` implement
`BatchProviderInterface`. The other OpenAI-compatible servers (Ollama, Groq, DeepSeek, Mistral, xAI,
OpenRouter, llama.cpp, OpenCode Zen) have no `/v1/batches`, and Azure OpenAI's batch API uses a different,
unverified wire shape, so none of them advertises the capability.

## Flow

```php
$job = $llm->batchSubmit([
    'q1' => new InternalRequest(messages: [...]),
    'q2' => new InternalRequest(messages: [...]),
], provider: 'anthropic'); // or 'openai'

$job = $llm->batchStatus($job); // poll until $job->status === BatchStatus::Completed

foreach ($llm->batchResults($job) as $result) {
    if ($result->isSuccess()) {
        echo $result->response->content;      // InternalResponse, cost already at batch pricing
    } else {
        echo "{$result->customId}: {$result->errorType} {$result->errorMessage}";
    }
}

$llm->batchCancel($job);
```

`batchSubmit(array<string, InternalRequest> $requestsByCustomId, ?string $provider = null): BatchJob`
builds each request through the provider's own `toPayload()`, so every `chat()` option (caching,
documents, tool_choice, web search, etc.) maps identically and anything `chat()` would reject is
rejected here too, before a single byte is sent. `stream` is always rejected on a batch request.

`batchStatus(BatchJob|string $id, ?string $provider = null): BatchJob` and
`batchCancel(BatchJob|string $id, ?string $provider = null): BatchJob` accept either the job or its
raw id; `$provider` defaults to the job's own `provider` when a `BatchJob` is passed.

`batchResults(BatchJob $job): iterable<BatchResult>` is lazy over the provider's JSONL lines and
never assumes an order — results are matched purely by `BatchResult::$customId`.

A provider not implementing `MacroLLM\Contract\BatchProviderInterface` throws a `RuntimeException`
before any request, same pattern as `decide()`/`embed()`.

## Limits (validated before sending)

| | Anthropic | OpenAI |
| --- | --- | --- |
| Max requests | 100,000 | 50,000 |
| Max body/file size | 256 MB | 200 MB |
| `custom_id` | `^[a-zA-Z0-9_-]{1,64}$` | any string |
| Models per batch | mixed allowed | exactly one |
| Results window | 24h typical, retained 29 days | 24h `completion_window` |

Duplicate custom ids cannot occur: `$requestsByCustomId` is a PHP associative array, so the language
itself guarantees unique keys.

## Anthropic wire

- Submit: `POST /messages/batches {"requests":[{"custom_id","params": <toPayload() body>}]}`.
- Status: `GET /messages/batches/{id}` → `processing_status` (`in_progress`/`canceling`/`ended`),
  `request_counts`, `expires_at`.
- Results: `GET /messages/batches/{id}/results`, JSONL: `{"custom_id","result":{"type":
  "succeeded"|"errored"|"canceled"|"expired", "message"|"error": {...}}}`. A `succeeded` line is
  parsed through `AnthropicProvider::toResponse()`, exactly like `chat()`.
- Cancel: `POST /messages/batches/{id}/cancel`.

## OpenAI wire

- Submit: JSONL lines `{"custom_id","method":"POST","url":"/v1/chat/completions","body": <toPayload()
  body>}`, uploaded via `POST /files` (multipart, `purpose=batch`), then `POST /batches
  {"input_file_id","endpoint":"/v1/chat/completions","completion_window":"24h"}`.
- Status: `GET /batches/{id}` → `status` (`validating`/`in_progress`/`finalizing`/`completed`/
  `failed`/`expired`/`cancelling`/`cancelled`), `output_file_id`, `error_file_id`.
- Results: `GET /files/{output_file_id}/content` for successes (`{"custom_id","response":
  {"status_code","body"}}`) and `GET /files/{error_file_id}/content` for errors
  (`{"custom_id","error":{"code","message"}}`). A `status_code` 200 line is parsed through
  `OpenAICompatibleProvider::toResponse()`.
- Cancel: `POST /batches/{id}/cancel`.

## Pricing

Every successful `BatchResult::$response->cost` is 50% of standard pricing
(`CostCalculator::forResponse(..., batch: true)`, `Cost::asBatch()`), applied to input, output, and
tool cost alike; it stacks with Anthropic's cache discounts since both halve independent components.
`Cost::$batch` is `true` on every batch-priced `Cost`.

**Billing note (L5):** OpenAI bills every completed request even inside a batch that later expires or
is cancelled; Anthropic bills only `succeeded` requests. This package does not re-derive billing from
partial batch state — `batchResults()` only prices the lines it is handed.

## Out of scope

- Gemini batch (not fetched for L5).
- Azure OpenAI batch (wire format not verified; `AzureOpenAIProvider` throws on every batch method).
