<?php

declare(strict_types=1);

namespace MacroLLM\Provider;

use MacroLLM\Contract\EmbeddingProviderInterface;
use MacroLLM\Contract\RerankingProviderInterface;
use MacroLLM\Exception\StructuredOutputUnsupportedException;
use MacroLLM\Exception\UnsupportedGenerationOptionException;
use MacroLLM\Exception\UnsupportedMediaException;
use MacroLLM\Message\ContentPartType;
use MacroLLM\Message\EmbeddingRequest;
use MacroLLM\Message\EmbeddingResponse;
use MacroLLM\Message\RankedDocument;
use MacroLLM\Message\RerankingRequest;
use MacroLLM\Message\RerankingResponse;
use MacroLLM\Message\FinishReason;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\InternalResponse;
use MacroLLM\Message\ResponseFormat;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Message\ToolCallDelta;
use MacroLLM\Message\Usage;
use MacroLLM\Schema\SchemaDialect;
use MacroLLM\Schema\SchemaNormalizer;
use MacroLLM\Tool\ToolCall;
use MacroLLM\Tool\ToolDefinition;
use MacroLLM\Tool\ToolWire;

/**
 * Cohere provider — uses native /v2/chat endpoint (not OpenAI-compatible).
 * Supports streaming via SSE (event: text-generation / stream-end).
 */
final class CohereProvider extends AbstractProvider implements
    EmbeddingProviderInterface,
    RerankingProviderInterface
{
    public function name(): string
    {
        return 'cohere';
    }

    protected function defaultBaseUrl(): string
    {
        return 'https://api.cohere.com/v2';
    }

    public function endpointPath(): string
    {
        return '/chat';
    }

    public function toPayload(InternalRequest $request): array
    {
        foreach ($request->messages as $m) {
            $this->assertNoMedia($m);
        }

        $payload = [
            'model'    => $this->config->defaultModel,
            'messages' => array_map(
                fn(InternalMessage $m) => [
                    'role'    => $m->role->value === 'assistant' ? 'assistant' : 'user',
                    'content' => $m->content ?? '',
                ],
                array_filter($request->messages, fn($m) => $m->role->value !== 'tool'),
            ),
        ];

        if ($request->stream) {
            $payload['stream'] = true;
        }

        if (count($request->tools) > 0) {
            $payload['tools'] = array_map(
                fn(ToolDefinition $t) => [
                    'type'     => 'function',
                    'function' => [
                        'name'        => $t->name,
                        'description' => $t->description,
                        'parameters'  => ToolWire::schema($t->parameters),
                    ],
                ],
                $request->tools,
            );
        }

        if ($request->responseFormat !== null) {
            // The Chat v2 reference documents response_format as unsupported "when used in combinations with the
            // documents or tools parameters". Only `tools` is reachable from this payload builder, and a refusal
            // beats a request that either fails unexplained or returns unconstrained output.
            if (count($request->tools) > 0) {
                throw StructuredOutputUnsupportedException::conflictsWith(
                    'cohere',
                    'tools',
                    'the Chat v2 reference documents response_format as not supported in combination with the '
                    . 'documents or tools parameters',
                );
            }

            $payload['response_format'] = $this->mapResponseFormat($request->responseFormat);
        }

        if ($request->options !== null) {
            if ($request->options->reasoningEffort !== null) {
                throw new UnsupportedGenerationOptionException('cohere', 'reasoningEffort');
            }
            if ($request->options->includeReasoning !== null) {
                throw new UnsupportedGenerationOptionException('cohere', 'includeReasoning');
            }
            // No verified mapping for tool_choice/parallel_tool_calls on Chat v2 (S1, L2): refused rather
            // than guessed.
            if ($request->options->toolChoice !== null) {
                throw new UnsupportedGenerationOptionException('cohere', 'toolChoice');
            }
            if ($request->options->parallelToolCalls !== null) {
                throw new UnsupportedGenerationOptionException('cohere', 'parallelToolCalls');
            }
            if ($request->options->webSearch !== null) {
                throw new UnsupportedGenerationOptionException('cohere', 'webSearch');
            }
            $payload = array_merge($payload, $this->mapGenerationOptions($request->options));
        }

        return $payload;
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
            $mapped['p'] = $options->topP;
        }
        if (count($options->stop) > 0) {
            $mapped['stop_sequences'] = $options->stop;
        }
        if ($options->seed !== null) {
            $mapped['seed'] = $options->seed;
        }

        return $mapped;
    }

    /**
     * Cohere's structured-output shape: a `json_object` type with an optional `json_schema` beside it — the field
     * name is verified, not assumed, and it is `json_schema` rather than the `json_schema`-inside-`json_schema`
     * nesting other providers use.
     *
     * Two constraints from the same reference that this method does not enforce, recorded so they are not
     * rediscovered as surprises: every object in the schema must declare at least one `required` field, and
     * `format` accepts only `date-time`, `uuid`, `date` and `time`. Both fail loudly at the provider.
     *
     * @return array<string, mixed>
     */
    /**
     * Cohere has no wire mapping for image/audio MediaFile parts; unsupported media must never be
     * silently dropped from the payload, so it is refused up front instead.
     */
    private function assertNoMedia(InternalMessage $message): void
    {
        if (!$message->isMultimodal()) {
            return;
        }

        foreach ($message->content as $part) {
            if ($part->type === ContentPartType::Audio) {
                throw UnsupportedMediaException::forAudio($this->name());
            }
            if ($part->type === ContentPartType::ImageMedia) {
                throw UnsupportedMediaException::forImage($this->name());
            }
            if ($part->type === ContentPartType::Document) {
                throw UnsupportedMediaException::forDocument($this->name());
            }
        }
    }

    private function mapResponseFormat(ResponseFormat $format): array
    {
        $responseFormat = ['type' => 'json_object'];

        if ($format->schema !== null) {
            $responseFormat['json_schema'] = (new SchemaNormalizer())
                ->normalize($format->schema, SchemaDialect::Cohere);
        }

        return $responseFormat;
    }

    public function toResponse(array $providerResponse): InternalResponse
    {
        // Cohere v2: {message: {role, content: [{type: 'text', text: ...}]}, usage: {...}}
        $message = $providerResponse['message'] ?? [];
        $parts   = $message['content'] ?? [];
        $content = null;

        foreach ($parts as $part) {
            if (($part['type'] ?? '') === 'text') {
                $content = ($content ?? '') . $part['text'];
            }
        }

        $toolCalls = [];
        foreach ($message['tool_calls'] ?? [] as $tc) {
            $toolCalls[] = new ToolCall(
                id:        $tc['id'] ?? uniqid(),
                name:      $tc['function']['name'] ?? '',
                arguments: ToolWire::arguments($tc['function']['arguments'] ?? null),
            );
        }

        $usage = new Usage(reported: false, breakdownReported: false);
        if (isset($providerResponse['usage']['billed_units'])) {
            $b = $providerResponse['usage']['billed_units'];
            $usage = new Usage(
                promptTokens:     $b['input_tokens'] ?? 0,
                completionTokens: $b['output_tokens'] ?? 0,
                totalTokens:      ($b['input_tokens'] ?? 0) + ($b['output_tokens'] ?? 0),
            );
        }

        return new InternalResponse(
            content:      $content,
            finishReason: FinishReason::Stop,
            toolCalls:    $toolCalls,
            usage:        $usage,
        );
    }

    public function parseStreamEvent(string $rawEvent, int $index): ?StreamChunk
    {
        // Cohere's own SSE wire format has no "data: " prefix, but MacroLLM::stream() only recognizes lines
        // starting with it and passes the line through unmodified otherwise — strip it here if present so a
        // real "data: {...}" event (and this provider's own tests passing the bare JSON) both parse.
        $rawEvent = str_starts_with($rawEvent, 'data: ') ? substr($rawEvent, 6) : $rawEvent;
        $data = json_decode($rawEvent, true);
        if ($data === null) {
            return null;
        }

        $type = $data['type'] ?? '';

        if ($type === 'content-delta') {
            $delta = $data['delta']['message']['content']['text'] ?? '';
            return new StreamChunk(delta: $delta, index: $index, finished: false);
        }

        if ($type === 'tool-call-start' || $type === 'tool-call-delta') {
            $tcIndex = $data['index'] ?? 0;
            $tc = $data['delta']['message']['tool_calls'] ?? [];
            $id = $tc['id'] ?? null;
            $name = $tc['function']['name'] ?? null;
            $argsDelta = $tc['function']['arguments'] ?? '';

            return new StreamChunk(delta: '', index: $index, toolCallDeltas: [new ToolCallDelta(index: $tcIndex, id: $id, name: $name, argumentsDelta: $argsDelta)]);
        }

        if ($type === 'tool-call-end') {
            return null;
        }

        if ($type === 'message-end') {
            $usage = null;
            $b = $data['delta']['usage']['billed_units'] ?? null;
            if ($b !== null) {
                $usage = new Usage(
                    promptTokens: $b['input_tokens'] ?? 0,
                    completionTokens: $b['output_tokens'] ?? 0,
                    totalTokens: ($b['input_tokens'] ?? 0) + ($b['output_tokens'] ?? 0),
                );
            }
            return new StreamChunk(delta: '', index: $index, finished: true, usage: $usage);
        }

        return null;
    }

    public function getModels(): array
    {
        $response = $this->fetchRawModels('/models?endpoint=chat');
        return array_column($response['models'] ?? [], 'name');
    }

    // ── EmbeddingProviderInterface ──────────────────────────────────────────

    public function embed(EmbeddingRequest $request): EmbeddingResponse
    {
        $response = $this->httpClient($this->config->timeout ?? 30)->post('/embed', [
            'model'           => $request->model ?? $this->config->defaultModel,
            'texts'           => $request->inputs,
            'input_type'      => 'search_document',
            'embedding_types' => ['float'],
        ]);

        return new EmbeddingResponse(
            $response['embeddings']['float'] ?? [],
            new \MacroLLM\Message\Usage(),
        );
    }

    // ── RerankingProviderInterface ──────────────────────────────────────────

    public function rerank(RerankingRequest $request): RerankingResponse
    {
        $payload = [
            'model'     => $request->model ?? $this->config->defaultModel,
            'query'     => $request->query,
            'documents' => $request->documents,
        ];
        if ($request->limit !== null) {
            $payload['top_n'] = $request->limit;
        }

        $response = $this->httpClient($this->config->timeout ?? 30)->post('/rerank', $payload);

        $results = array_map(
            fn(array $r) => new RankedDocument(
                index:    $r['index'],
                document: $request->documents[$r['index']] ?? '',
                score:    (float) $r['relevance_score'],
            ),
            $response['results'] ?? [],
        );

        return new RerankingResponse($results);
    }
}
