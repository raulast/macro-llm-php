<?php

declare(strict_types=1);

namespace MacroLLM\Provider;

use MacroLLM\Batch\BatchJob;
use MacroLLM\Batch\BatchResult;
use MacroLLM\Batch\BatchStatus;
use MacroLLM\Exception\BatchValidationException;
use MacroLLM\Http\HttpClient;
use MacroLLM\Message\ContentPart;
use MacroLLM\Message\ContentPartType;
use MacroLLM\Message\FinishReason;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\InternalResponse;
use MacroLLM\Exception\UnsupportedGenerationOptionException;
use MacroLLM\Exception\UnsupportedMediaException;
use MacroLLM\Message\MediaFile;
use MacroLLM\Message\ResponseFormat;
use MacroLLM\Message\Role;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Message\ToolCallDelta;
use MacroLLM\Message\Usage;
use MacroLLM\Schema\SchemaDialect;
use MacroLLM\Schema\SchemaNormalizer;
use MacroLLM\Tool\ToolCall;
use MacroLLM\Tool\ToolDefinition;
use MacroLLM\Tool\ToolWire;

/**
 * Single normalizer shared by the 5 OpenAI-compatible providers.
 * Implements the /v1/chat/completions request/response contract.
 */
class OpenAICompatibleProvider extends AbstractProvider
{
    private const BATCH_MAX_REQUESTS = 50_000;
    private const BATCH_MAX_BODY_BYTES = 200 * 1024 * 1024;

    public function name(): string
    {
        return 'openai-compatible';
    }

    protected function defaultBaseUrl(): string
    {
        return 'https://api.openai.com/v1';
    }

    public function endpointPath(): string
    {
        return '/chat/completions';
    }

    public function toPayload(InternalRequest $request): array
    {
        $payload = [
            'model'    => $this->mapModel($this->config->defaultModel),
            'messages' => $this->mapMessages($request->messages),
        ];

        if ($request->stream) {
            $payload['stream'] = true;
            if ($this->requestStreamUsage()) {
                $payload['stream_options'] = ['include_usage' => true];
            }
        }

        if (count($request->tools) > 0) {
            $payload['tools'] = $this->mapTools($request->tools);
        }

        // F-10: Structured output / response format.
        //
        // The schema is normalized HERE, which is what turns the package's provider-interchangeability claim
        // into something true: an unsupported keyword now fails with a path instead of travelling to the
        // provider as a 400 the caller cannot explain.
        if ($request->responseFormat !== null) {
            $payload['response_format'] = $this->mapResponseFormat($request->responseFormat);
        }

        if ($request->options !== null) {
            $this->assertToolChoiceValid($request->options, $request->tools);
            // Web search is only reachable via specialized search models on Chat Completions, which always
            // search and take no tool configuration (S4/L4); not supported here, including on Ollama.
            if ($request->options->webSearch !== null) {
                throw new UnsupportedGenerationOptionException($this->name(), 'webSearch');
            }
            $payload = array_merge($payload, $this->mapGenerationOptions($request->options));
        }

        return $payload;
    }

    /**
     * `tool(name)` must name a tool present in the request's `tools`: validated before any wire shape is
     * built, shared by every provider's own `toPayload()`.
     *
     * @param  \MacroLLM\Tool\ToolDefinition[]  $tools
     */
    private function assertToolChoiceValid(\MacroLLM\Message\GenerationOptions $options, array $tools): void
    {
        $toolChoice = $options->toolChoice;
        if ($toolChoice === null || $toolChoice->type !== 'tool') {
            return;
        }

        foreach ($tools as $tool) {
            if ($tool->name === $toolChoice->toolName) {
                return;
            }
        }

        throw new \MacroLLM\Exception\InvalidGenerationOptionsException(sprintf(
            'toolChoice names tool "%s", which is not among the request\'s tools.',
            $toolChoice->toolName,
        ));
    }

    /** @return array<string, mixed> */
    private function mapGenerationOptions(\MacroLLM\Message\GenerationOptions $options): array
    {
        $mapped = [];

        if ($options->temperature !== null) {
            $mapped['temperature'] = $options->temperature;
        }
        if ($options->maxTokens !== null) {
            $mapped['max_tokens'] = $options->maxTokens;
        }
        if ($options->topP !== null) {
            $mapped['top_p'] = $options->topP;
        }
        if (count($options->stop) > 0) {
            $mapped['stop'] = $options->stop;
        }
        if ($options->seed !== null) {
            $mapped['seed'] = $options->seed;
        }
        if ($options->reasoningEffort !== null) {
            $mapped['reasoning_effort'] = $options->reasoningEffort;
        }
        if ($options->toolChoice !== null) {
            $mapped['tool_choice'] = match ($options->toolChoice->type) {
                'auto' => 'auto',
                'required' => 'required',
                'none' => 'none',
                'tool' => ['type' => 'function', 'function' => ['name' => $options->toolChoice->toolName]],
            };
        }
        if ($options->parallelToolCalls !== null) {
            $mapped['parallel_tool_calls'] = $options->parallelToolCalls;
        }

        return $mapped;
    }

    /**
     * Maps a ResponseFormat to this provider family's wire shape.
     *
     * @return array<string, mixed>
     */
    private function mapResponseFormat(ResponseFormat $format): array
    {
        if ($format->type === 'json_object') {
            return ['type' => 'json_object'];
        }

        // `type === 'json_schema'` implies BOTH a name and a schema: ResponseFormat's constructor is private
        // and jsonSchema() requires them. The invariant is stated rather than assumed, because the previous
        // shape of this method silently emitted a half-formed `response_format` when they were absent.
        if ($format->name === null || $format->schema === null) {
            throw new \LogicException('A json_schema ResponseFormat must carry both a name and a schema.');
        }

        $normalizer = new SchemaNormalizer();
        $schema = $normalizer->normalize($format->schema, SchemaDialect::OpenAi);

        // `strict: true` is a request for the shape strict mode requires, and completing it is a named
        // operation rather than a side effect. It strengthens the contract, so it is not the silent
        // degradation the rest of this engine refuses.
        if ($format->strict) {
            $schema = $normalizer->completeForStrictMode($schema);
        }

        return [
            'type'        => 'json_schema',
            'json_schema' => [
                'name'   => $format->name,
                'schema' => $schema,
                'strict' => $format->strict,
            ],
        ];
    }

    /**
     * Whether to request usage on the final stream chunk via `stream_options.include_usage`.
     * Override to false for an OpenAI-compatible server known to reject the field.
     */
    protected function requestStreamUsage(): bool
    {
        return true;
    }

    public function toResponse(array $providerResponse): InternalResponse
    {
        $choice = $providerResponse['choices'][0] ?? [];
        $message = $choice['message'] ?? [];

        $content = $message['content'] ?? null;
        $finishReason = $this->mapFinishReason($choice['finish_reason'] ?? 'stop');

        $toolCalls = [];
        if (isset($message['tool_calls']) && is_array($message['tool_calls'])) {
            foreach ($message['tool_calls'] as $tc) {
                $toolCalls[] = new ToolCall(
                    id: $tc['id'],
                    name: $tc['function']['name'],
                    arguments: ToolWire::arguments($tc['function']['arguments'] ?? null),
                );
            }
        }

        $usage = new Usage(reported: false, breakdownReported: false);
        if (isset($providerResponse['usage'])) {
            $details = $providerResponse['usage']['prompt_tokens_details'] ?? [];
            $breakdownReported = isset($providerResponse['usage']['prompt_tokens']) && isset($providerResponse['usage']['completion_tokens']);
            $usage = new Usage(
                promptTokens: $providerResponse['usage']['prompt_tokens'] ?? 0,
                completionTokens: $providerResponse['usage']['completion_tokens'] ?? 0,
                totalTokens: $providerResponse['usage']['total_tokens'] ?? 0,
                cachedPromptTokens: $details['cached_tokens'] ?? 0,
                cacheWritePromptTokens: $details['cache_write_tokens'] ?? 0,
                breakdownReported: $breakdownReported,
            );
        }

        // Preserve unmapped fields in extra
        $knownKeys = ['id', 'object', 'created', 'model', 'choices', 'usage', 'system_fingerprint'];
        $extra = array_diff_key($providerResponse, array_flip($knownKeys));

        // Ollama exposes `message.reasoning`, DeepSeek-style servers `message.reasoning_content` — both seen live.
        $reasoning = $message['reasoning'] ?? $message['reasoning_content'] ?? null;

        return new InternalResponse(
            content: $content,
            finishReason: $finishReason,
            toolCalls: $toolCalls,
            usage: $usage,
            extra: $extra,
            reasoning: $reasoning,
        );
    }

    public function parseStreamEvent(string $rawEvent, int $index): ?StreamChunk
    {
        $rawEvent = trim($rawEvent);

        if ($rawEvent === '' || $rawEvent === 'data: [DONE]') {
            if ($rawEvent === 'data: [DONE]') {
                return new StreamChunk(delta: '', index: $index, finished: true);
            }
            return null;
        }

        if (!str_starts_with($rawEvent, 'data: ')) {
            return null;
        }

        $json = substr($rawEvent, 6);
        $data = json_decode($json, true);

        if ($data === null) {
            return null;
        }

        $delta = $data['choices'][0]['delta']['content'] ?? '';
        $finishReason = $data['choices'][0]['finish_reason'] ?? null;
        $reasoningDelta = $data['choices'][0]['delta']['reasoning']
            ?? $data['choices'][0]['delta']['reasoning_content']
            ?? '';

        $usage = null;
        if (isset($data['usage'])) {
            $details = $data['usage']['prompt_tokens_details'] ?? [];
            $breakdownReported = isset($data['usage']['prompt_tokens']) && isset($data['usage']['completion_tokens']);
            $usage = new Usage(
                promptTokens: $data['usage']['prompt_tokens'] ?? 0,
                completionTokens: $data['usage']['completion_tokens'] ?? 0,
                totalTokens: $data['usage']['total_tokens'] ?? 0,
                cachedPromptTokens: $details['cached_tokens'] ?? 0,
                cacheWritePromptTokens: $details['cache_write_tokens'] ?? 0,
                breakdownReported: $breakdownReported,
            );
        }

        $toolFragments = $data['choices'][0]['delta']['tool_calls'] ?? null;
        if (is_array($toolFragments) && $toolFragments !== []) {
            // One event can carry several fragments (Ollama sends parallel tool calls whole, in one event): every one
            // is reported. Arguments may already be a decoded object; they are re-encoded so the accumulator can
            // concatenate string pieces uniformly.
            $toolCallDeltas = [];
            foreach ($toolFragments as $position => $tc) {
                $args = $tc['function']['arguments'] ?? '';
                $toolCallDeltas[] = new ToolCallDelta(
                    index: (int) ($tc['index'] ?? $position),
                    id: $tc['id'] ?? null,
                    name: $tc['function']['name'] ?? null,
                    argumentsDelta: is_string($args) ? $args : json_encode((object) $args, JSON_THROW_ON_ERROR),
                );
            }

            return new StreamChunk(
                delta: is_string($delta) ? $delta : '',
                index: $index,
                finished: $finishReason !== null,
                toolCallDeltas: $toolCallDeltas,
                usage: $usage,
                reasoningDelta: is_string($reasoningDelta) ? $reasoningDelta : '',
            );
        }

        return new StreamChunk(
            delta: $delta,
            index: $index,
            finished: $finishReason !== null,
            usage: $usage,
            reasoningDelta: is_string($reasoningDelta) ? $reasoningDelta : '',
        );
    }

    /**
     * Hook for subclasses that must rewrite model names.
     */
    protected function mapModel(string $model): string
    {
        return $model;
    }

    /**
     * Fetches available models from the provider's /models endpoint.
     * Returns model IDs from the OpenAI-format response (data[].id).
     * Returns [] if the endpoint is unavailable or returns an error.
     *
     * @return string[]
     */
    public function getModels(): array
    {
        $response = $this->fetchRawModels('/models');
        return array_values(array_filter(array_column($response['data'] ?? [], 'id')));
    }

    /**
     * Maps InternalMessage[] to OpenAI messages format.
     *
     * @param InternalMessage[] $messages
     * @return array<int, array<string, mixed>>
     */
    /**
     * Whether a {@see ContentPartType::ImageMedia} backed by a URL may be sent as `image_url` with a
     * remote URL instead of base64. Ollama rejects image URLs on the wire (L12), so it overrides this
     * to false.
     */
    protected function imageUrlAllowed(): bool
    {
        return true;
    }

    /**
     * Whether this provider accepts a `file` content part on Chat Completions (T3/L3). Verified only for
     * OpenAI proper and Azure OpenAI (same endpoint contract); every other OpenAI-compatible server
     * (Ollama measured 400, Groq/DeepSeek/Mistral/xAI/OpenRouter/LlamaCpp/OpenCodeZenGo undocumented)
     * rejects document parts before sending rather than guessing.
     */
    protected function supportsFileParts(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    private function mapImageMedia(MediaFile $media): array
    {
        if ($media->isUrl() && $this->imageUrlAllowed()) {
            return ['type' => 'image_url', 'image_url' => ['url' => $media->url(), 'detail' => 'auto']];
        }

        return [
            'type'      => 'image_url',
            'image_url' => ['url' => 'data:' . $media->mimeType() . ';base64,' . $media->base64(), 'detail' => 'auto'],
        ];
    }

    /**
     * OpenAI Chat Completions file part (L3): PDF only, `file_data` as a data URL — `file_url` is not
     * supported on this endpoint, so a URL MediaFile is fetched locally (under its {@see MediaPolicy})
     * and sent as base64 like any other source. Citations have no documented shape on Chat Completions.
     *
     * @return array<string, mixed>
     */
    private function mapDocumentMedia(ContentPart $part): array
    {
        if (!$this->supportsFileParts()) {
            throw UnsupportedMediaException::forDocument($this->name());
        }

        $media = $part->media;

        if ($media->mimeType() !== 'application/pdf') {
            throw UnsupportedMediaException::forMimeType($this->name(), $media->mimeType());
        }

        if ($part->citations) {
            throw UnsupportedMediaException::forDocument($this->name());
        }

        return [
            'type' => 'file',
            'file' => [
                'filename'  => $media->filename(),
                'file_data' => 'data:application/pdf;base64,' . $media->base64(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function mapAudioMedia(MediaFile $media): array
    {
        return [
            'type'        => 'input_audio',
            'input_audio' => ['data' => $media->base64(), 'format' => self::audioFormatFromMime($media->mimeType())],
        ];
    }

    private static function audioFormatFromMime(string $mime): string
    {
        $subtype = strtolower(trim(explode('/', $mime)[1] ?? 'wav'));

        return match ($subtype) {
            'mpeg', 'mp3'  => 'mp3',
            'x-wav', 'wave' => 'wav',
            default        => $subtype,
        };
    }

    private function mapMessages(array $messages): array
    {
        $mapped = [];

        foreach ($messages as $message) {
            $mapped[] = $this->mapMessage($message);
        }

        return $mapped;
    }

    private function mapMessage(InternalMessage $message): array
    {
        $result = [
            'role' => $message->role->value,
        ];

        // Multimodal content (ContentPart[])
        if ($message->isMultimodal()) {
            $result['content'] = array_map(
                fn(ContentPart $part) => match ($part->type) {
                    ContentPartType::Text => [
                        'type' => 'text',
                        'text' => $part->value,
                    ],
                    ContentPartType::ImageUrl => [
                        'type'      => 'image_url',
                        'image_url' => ['url' => $part->value, 'detail' => $part->detail],
                    ],
                    ContentPartType::ImageBase64 => [
                        'type'      => 'image_url',
                        'image_url' => [
                            'url'    => 'data:' . $part->mimeType . ';base64,' . $part->value,
                            'detail' => $part->detail,
                        ],
                    ],
                    ContentPartType::ImageMedia => $this->mapImageMedia($part->media),
                    ContentPartType::Audio      => $this->mapAudioMedia($part->media),
                    ContentPartType::Document   => $this->mapDocumentMedia($part),
                },
                $message->content,
            );

            return $result;
        }

        if ($message->content !== null) {
            $result['content'] = $message->content;
        }

        // Assistant messages with tool calls
        if ($message->role === Role::Assistant && count($message->toolCalls) > 0) {
            $result['tool_calls'] = array_map(
                fn(ToolCall $tc) => [
                    'id'       => $tc->id,
                    'type'     => 'function',
                    'function' => [
                        'name'      => $tc->name,
                        // Cast to object so an empty array serializes as {} not [].
                        // All providers require a JSON object for the arguments field,
                        // even when the tool takes no parameters.
                        'arguments' => json_encode((object) $tc->arguments),
                    ],
                ],
                $message->toolCalls,
            );
        }

        // Tool result messages
        if ($message->role === Role::Tool) {
            $result['tool_call_id'] = $message->toolCallId;
            if ($message->name !== null) {
                $result['name'] = $message->name;
            }
        }

        return $result;
    }

    /**
     * Maps ToolDefinition[] to OpenAI tools format.
     *
     * @param ToolDefinition[] $tools
     * @return array<int, array<string, mixed>>
     */
    private function mapTools(array $tools): array
    {
        return array_map(
            fn(ToolDefinition $tool) => [
                'type' => 'function',
                'function' => [
                    'name' => $tool->name,
                    'description' => $tool->description,
                    'parameters' => ToolWire::schema($tool->parameters),
                ],
            ],
            $tools,
        );
    }

    private function mapFinishReason(?string $reason): FinishReason
    {
        return match ($reason) {
            'stop' => FinishReason::Stop,
            'tool_calls' => FinishReason::ToolCalls,
            'length' => FinishReason::Length,
            'content_filter' => FinishReason::ContentFilter,
            default => FinishReason::Stop,
        };
    }

    /**
     * S5/L5: one JSONL line per request, each body built through this provider's own {@see toPayload()} so
     * every chat() option maps identically; `stream`/`stream_options` are removed (batches reject streaming).
     * OpenAI allows only one model per file (L5), enforced here rather than left for the API to reject.
     *
     * @param array<string, \MacroLLM\Message\InternalRequest> $requestsByCustomId
     */
    public function submitBatch(array $requestsByCustomId): BatchJob
    {
        if (count($requestsByCustomId) > self::BATCH_MAX_REQUESTS) {
            throw new BatchValidationException(sprintf(
                'OpenAI batches allow at most %d requests, got %d.',
                self::BATCH_MAX_REQUESTS,
                count($requestsByCustomId),
            ));
        }

        $lines = [];
        $model = null;

        foreach ($requestsByCustomId as $customId => $request) {
            $customId = (string) $customId;
            if ($request->stream) {
                throw new BatchValidationException("Batch request \"{$customId}\" must not set stream.");
            }

            $payload = $this->toPayload($request);
            unset($payload['stream'], $payload['stream_options']);

            $model ??= $payload['model'];
            if ($payload['model'] !== $model) {
                throw new BatchValidationException('OpenAI batch files may contain only one model per file.');
            }

            $lines[] = json_encode(['custom_id' => $customId, 'method' => 'POST', 'url' => '/v1/chat/completions', 'body' => $payload]);
        }

        if ($lines === []) {
            throw new BatchValidationException('A batch must contain at least one request.');
        }

        $jsonl = implode("\n", $lines) . "\n";
        if (strlen($jsonl) > self::BATCH_MAX_BODY_BYTES) {
            throw new BatchValidationException('OpenAI batch files allow at most 200 MB.');
        }

        $http = $this->httpClient($this->config->timeout ?? 60);
        $uploaded = $http->postMultipart('/files', [
            ['name' => 'purpose', 'contents' => 'batch'],
            ['name' => 'file', 'contents' => $jsonl, 'filename' => 'batch.jsonl'],
        ]);

        $data = $http->post('/batches', [
            'input_file_id' => $uploaded['id'] ?? null,
            'endpoint' => '/v1/chat/completions',
            'completion_window' => '24h',
        ]);

        return $this->toBatchJob($data, $model);
    }

    public function fetchBatchStatus(string $id): BatchJob
    {
        $data = $this->httpClient($this->config->timeout ?? 60)->getJson("/batches/{$id}");

        return $this->toBatchJob($data, null);
    }

    public function cancelBatch(string $id): BatchJob
    {
        $data = $this->httpClient($this->config->timeout ?? 60)->post("/batches/{$id}/cancel", []);

        return $this->toBatchJob($data, null);
    }

    /** @return iterable<BatchResult> */
    public function fetchBatchResults(BatchJob $job): iterable
    {
        $http = $this->httpClient($this->config->timeout ?? 60);

        $outputFileId = $job->raw['output_file_id'] ?? null;
        if ($outputFileId !== null) {
            foreach ($this->batchFileLines($http, $outputFileId) as $line) {
                yield $this->batchResultFromOutputLine($line);
            }
        }

        $errorFileId = $job->raw['error_file_id'] ?? null;
        if ($errorFileId !== null) {
            foreach ($this->batchFileLines($http, $errorFileId) as $line) {
                yield $this->batchResultFromErrorLine($line);
            }
        }
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function batchFileLines(HttpClient $http, string $fileId): \Generator
    {
        $raw = $http->getRaw("/files/{$fileId}/content");

        foreach (preg_split('/\r?\n/', trim($raw)) as $line) {
            if ($line === '') {
                continue;
            }
            yield json_decode($line, true) ?? [];
        }
    }

    /** @param array<string, mixed> $line */
    private function batchResultFromOutputLine(array $line): BatchResult
    {
        $customId = $line['custom_id'] ?? '';
        $response = $line['response'] ?? null;

        if ($response !== null && ($response['status_code'] ?? null) === 200) {
            $body = $response['body'] ?? [];

            return new BatchResult($customId, response: $this->toResponse($body), model: $body['model'] ?? null, raw: $line);
        }

        $error = $line['error'] ?? ($response['body']['error'] ?? null) ?? [];

        return new BatchResult($customId, errorType: $error['code'] ?? $error['type'] ?? 'error', errorMessage: $error['message'] ?? null, raw: $line);
    }

    /** @param array<string, mixed> $line */
    private function batchResultFromErrorLine(array $line): BatchResult
    {
        $error = $line['error'] ?? [];

        return new BatchResult($line['custom_id'] ?? '', errorType: $error['code'] ?? 'error', errorMessage: $error['message'] ?? null, raw: $line);
    }

    /** @param array<string, mixed> $data */
    private function toBatchJob(array $data, ?string $fallbackModel): BatchJob
    {
        $raw = $data['status'] ?? 'validating';

        return new BatchJob(
            id: $data['id'] ?? '',
            provider: $this->name(),
            model: $fallbackModel,
            status: BatchStatus::fromOpenAI($raw),
            rawStatus: $raw,
            requestCounts: $data['request_counts'] ?? [],
            createdAt: isset($data['created_at']) ? (new \DateTimeImmutable())->setTimestamp((int) $data['created_at']) : null,
            expiresAt: isset($data['expires_at']) ? (new \DateTimeImmutable())->setTimestamp((int) $data['expires_at']) : null,
            raw: $data,
        );
    }
}
