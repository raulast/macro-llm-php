<?php

declare(strict_types=1);

namespace MacroLLM\Provider;

use MacroLLM\Context\TokenCount;
use MacroLLM\Contract\EmbeddingProviderInterface;
use MacroLLM\Contract\ImageProviderInterface;
use MacroLLM\Contract\TokenCountingProviderInterface;
use MacroLLM\Message\ContentPart;
use MacroLLM\Message\ContentPartType;
use MacroLLM\Message\FinishReason;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\InternalResponse;
use MacroLLM\Message\ResponseFormat;
use MacroLLM\Exception\UnsupportedGenerationOptionException;
use MacroLLM\Message\Role;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Message\ToolCallDelta;
use MacroLLM\Message\Usage;
use MacroLLM\Schema\SchemaDialect;
use MacroLLM\Schema\SchemaNormalizer;
use MacroLLM\Tool\ToolCall;
use MacroLLM\Tool\ToolDefinition;
use MacroLLM\Tool\ToolWire;

final class GeminiProvider extends AbstractProvider implements
    EmbeddingProviderInterface,
    ImageProviderInterface,
    TokenCountingProviderInterface
{
    public function name(): string
    {
        return 'gemini';
    }

    protected function defaultBaseUrl(): string
    {
        return 'https://generativelanguage.googleapis.com/v1beta';
    }

    public function endpointPath(): string
    {
        return '/models/' . $this->config->defaultModel . ':generateContent';
    }

    /**
     * Gemini uses x-goog-api-key header for server-to-server auth.
     */
    public function headers(): array
    {
        return [
            'Content-Type' => 'application/json',
            'x-goog-api-key' => $this->requireApiKey(),
        ];
    }

    public function toPayload(InternalRequest $request): array
    {
        $systemInstruction = null;
        $contents = [];

        foreach ($request->messages as $message) {
            if ($message->role === Role::System) {
                $systemInstruction = ($systemInstruction ?? '') .
                    ($systemInstruction !== null ? "\n\n" : '') . $message->content;
                continue;
            }

            $contents[] = $this->mapMessage($message);
        }

        $payload = [
            'contents' => $contents,
        ];

        if ($systemInstruction !== null) {
            $payload['systemInstruction'] = [
                'parts' => [['text' => $systemInstruction]],
            ];
        }

        $tools = [];
        if (count($request->tools) > 0) {
            $tools[] = ['functionDeclarations' => $this->mapTools($request->tools)];
        }
        // google_search (S4/L4): kept alongside functionDeclarations when both are present — the reference
        // does not say that combination is forbidden, but it has not been verified live either.
        if ($request->options?->webSearch !== null) {
            $tools[] = ['google_search' => (object) []];
        }
        if ($tools !== []) {
            $payload['tools'] = $tools;
        }

        if ($request->responseFormat !== null) {
            $payload['generationConfig'] = $this->mapResponseFormat($request->responseFormat);
        }

        if ($request->options !== null) {
            $generationOptions = $this->mapGenerationOptions($request->options);
            if ($generationOptions !== []) {
                $payload['generationConfig'] = array_merge($payload['generationConfig'] ?? [], $generationOptions);
            }

            $toolConfig = $this->mapToolConfig($request->options, $request->tools);
            if ($toolConfig !== null) {
                $payload['toolConfig'] = $toolConfig;
            }
        }

        return $payload;
    }

    /**
     * S1: `toolConfig.functionCallingConfig.mode` AUTO|ANY|NONE, `allowedFunctionNames` for tool(name) (L2).
     * Gemini documents no parallel-calling flag, so any explicit {@see GenerationOptions::$parallelToolCalls}
     * value is refused rather than silently ignored.
     *
     * @param  \MacroLLM\Tool\ToolDefinition[]  $tools
     * @return array<string, mixed>|null
     */
    private function mapToolConfig(\MacroLLM\Message\GenerationOptions $options, array $tools): ?array
    {
        if ($options->parallelToolCalls !== null) {
            throw new UnsupportedGenerationOptionException('gemini', 'parallelToolCalls');
        }

        if ($options->toolChoice === null) {
            return null;
        }

        $tc = $options->toolChoice;

        if ($tc->type === 'tool') {
            $found = false;
            foreach ($tools as $tool) {
                if ($tool->name === $tc->toolName) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                throw new \MacroLLM\Exception\InvalidGenerationOptionsException(sprintf(
                    'toolChoice names tool "%s", which is not among the request\'s tools.',
                    $tc->toolName,
                ));
            }

            return ['functionCallingConfig' => ['mode' => 'ANY', 'allowedFunctionNames' => [$tc->toolName]]];
        }

        $mode = match ($tc->type) {
            'auto' => 'AUTO',
            'required' => 'ANY',
            'none' => 'NONE',
        };

        return ['functionCallingConfig' => ['mode' => $mode]];
    }

    /** @return array<string, mixed> */
    private function mapGenerationOptions(\MacroLLM\Message\GenerationOptions $options): array
    {
        $mapped = [];

        if ($options->temperature !== null) {
            $mapped['temperature'] = $options->temperature;
        }
        if ($options->maxTokens !== null) {
            $mapped['maxOutputTokens'] = $options->maxTokens;
        }
        if ($options->topP !== null) {
            $mapped['topP'] = $options->topP;
        }
        if (count($options->stop) > 0) {
            $mapped['stopSequences'] = $options->stop;
        }
        if ($options->seed !== null) {
            $mapped['seed'] = $options->seed;
        }
        if ($options->reasoningEffort !== null) {
            if ($options->reasoningEffort === 'none' || $options->reasoningEffort === 'max') {
                throw new UnsupportedGenerationOptionException('gemini', 'reasoningEffort');
            }
            $mapped['thinkingConfig']['thinkingLevel'] = strtoupper($options->reasoningEffort);
        }
        if ($options->includeReasoning === true) {
            $mapped['thinkingConfig']['includeThoughts'] = true;
        }

        return $mapped;
    }

    /**
     * Gemini's structured-output shape.
     *
     * `responseMimeType: application/json` is documented as required alongside a schema, and it is also the
     * whole of JSON mode when no schema is given.
     *
     * The schema travels on the **JSON-Schema channel**, chosen by the API reference rather than by
     * preference: the reference's own enumeration of supported properties is exactly what
     * `SchemaDialect::Gemini` models. Worth knowing before changing this: the reference marks the legacy
     * `responseSchema` and `_responseJsonSchema` fields deprecated in favour of `responseFormat`, and the older
     * OpenAPI-subset `Schema` proto is a DIFFERENT field list (it carries `nullable` and `minProperties`, and
     * names its references `ref`/`defs` without the `$`).
     *
     * `strict` is deliberately not forwarded: Gemini has no equivalent flag, and its structured output is
     * enforced by the schema itself, so there is nothing for a flag to change.
     *
     * @return array<string, mixed>
     */
    private function mapResponseFormat(ResponseFormat $format): array
    {
        $config = ['responseMimeType' => 'application/json'];

        if ($format->schema !== null) {
            $config['responseJsonSchema'] = (new SchemaNormalizer())
                ->normalize($format->schema, SchemaDialect::Gemini);
        }

        return $config;
    }

    public function toResponse(array $providerResponse): InternalResponse
    {
        $candidate = $providerResponse['candidates'][0] ?? [];
        $parts = $candidate['content']['parts'] ?? [];

        $content = null;
        $toolCalls = [];
        $reasoning = null;
        $textSignature = null;
        $functionCallSignatures = [];
        $functionCallPosition = 0;

        foreach ($parts as $part) {
            if (isset($part['text']) && ($part['thought'] ?? false) === true) {
                $reasoning = ($reasoning ?? '') . $part['text'];
                continue;
            }

            if (isset($part['text'])) {
                $content = ($content ?? '') . $part['text'];
                if (isset($part['thoughtSignature'])) {
                    $textSignature = $part['thoughtSignature'];
                }
            }

            if (isset($part['functionCall'])) {
                $toolCalls[] = new ToolCall(
                    id: $part['functionCall']['name'] . '_' . uniqid(),
                    name: $part['functionCall']['name'],
                    arguments: $part['functionCall']['args'] ?? [],
                );
                // Position here matches $toolCalls's index: both increment once per functionCall part, in order.
                if (isset($part['thoughtSignature'])) {
                    $functionCallSignatures[$functionCallPosition] = $part['thoughtSignature'];
                }
                $functionCallPosition++;
            }
        }

        $geminiState = ($functionCallSignatures !== [] || $textSignature !== null)
            ? ['gemini' => ['functionCalls' => $functionCallSignatures, 'text' => $textSignature]]
            : null;

        $finishReason = $this->mapFinishReason($candidate['finishReason'] ?? 'STOP');

        $usage = new Usage(reported: false, breakdownReported: false);
        if (isset($providerResponse['usageMetadata'])) {
            $usage = new Usage(
                promptTokens: $providerResponse['usageMetadata']['promptTokenCount'] ?? 0,
                completionTokens: $providerResponse['usageMetadata']['candidatesTokenCount'] ?? 0,
                totalTokens: $providerResponse['usageMetadata']['totalTokenCount'] ?? 0,
                cachedPromptTokens: $providerResponse['usageMetadata']['cachedContentTokenCount'] ?? 0,
            );
        }

        $knownKeys = ['candidates', 'usageMetadata', 'modelVersion'];
        $extra = array_diff_key($providerResponse, array_flip($knownKeys));

        [$citations, $grounding] = $this->parseGroundingMetadata($candidate['groundingMetadata'] ?? null);

        return new InternalResponse(
            content: $content,
            finishReason: $finishReason,
            toolCalls: $toolCalls,
            usage: $usage,
            extra: $extra,
            reasoning: $reasoning,
            providerState: $geminiState,
            citations: $citations,
            grounding: $grounding,
        );
    }

    /**
     * `google_search` grounding (S4/L4): one {@see \MacroLLM\Message\Citation} per (support, chunk) pair, type
     * `web_grounding`. `groundingSupports[].segment.{startIndex,endIndex}` are kept as-is in `$contentStart`/
     * `$contentEnd`: the reference does not say whether these are byte or char offsets, so they travel
     * unconverted — do not assume they line up with PHP's byte-based `strlen()` offsets used elsewhere in this
     * package for Anthropic citations. `webSearchQueries`/`searchEntryPoint.renderedContent` are returned
     * separately as `$grounding`: the ToS requires showing the rendered suggestions widget whenever grounded
     * results are displayed, so this package never drops `renderedContent` silently.
     *
     * @param  array<string, mixed>|null  $metadata
     * @return array{0: Citation[], 1: array{queries: list<string>, renderedContent: ?string}|null}
     */
    private function parseGroundingMetadata(?array $metadata): array
    {
        if ($metadata === null) {
            return [[], null];
        }

        $chunks = $metadata['groundingChunks'] ?? [];
        $citations = [];
        foreach ($metadata['groundingSupports'] ?? [] as $support) {
            $segment = $support['segment'] ?? [];
            foreach ($support['groundingChunkIndices'] ?? [] as $chunkIndex) {
                $web = $chunks[$chunkIndex]['web'] ?? [];
                $citations[] = new \MacroLLM\Message\Citation(
                    type: 'web_grounding',
                    contentStart: $segment['startIndex'] ?? 0,
                    contentEnd: $segment['endIndex'] ?? 0,
                    citedText: $segment['text'] ?? null,
                    url: $web['uri'] ?? null,
                    title: $web['title'] ?? null,
                    raw: $support,
                );
            }
        }

        $grounding = [
            'queries' => $metadata['webSearchQueries'] ?? [],
            'renderedContent' => $metadata['searchEntryPoint']['renderedContent'] ?? null,
        ];

        return [$citations, $grounding];
    }

    public function parseStreamEvent(string $rawEvent, int $index): ?StreamChunk
    {
        $rawEvent = trim($rawEvent);

        if ($rawEvent === '' || $rawEvent === '[' || $rawEvent === ']' || $rawEvent === ',') {
            return null;
        }

        // Gemini streaming uses newline-delimited JSON objects (or JSON array elements). MacroLLM::stream()
        // only calls this once a line is already known to start with "data: " (REST alt=sse), so that
        // prefix is stripped here rather than assumed away.
        $cleanedJson = ltrim(str_starts_with($rawEvent, 'data: ') ? substr($rawEvent, 6) : $rawEvent, ',');
        $data = json_decode($cleanedJson, true);

        if ($data === null) {
            return null;
        }

        $candidate = $data['candidates'][0] ?? [];
        $parts = $candidate['content']['parts'] ?? [];
        $text = '';
        $reasoningText = '';
        $toolCallDelta = null;
        $providerStateFragment = null;

        // Gemini sends the whole function call in one part, args already decoded. Each SSE event carries a
        // distinct $index (assigned by the caller, one per chunk), so `$index` combined with the part's
        // position is unique across the whole stream without this method holding any state of its own.
        foreach ($parts as $position => $part) {
            if (isset($part['text']) && ($part['thought'] ?? false) === true) {
                $reasoningText .= $part['text'];
                continue;
            }

            if (isset($part['text'])) {
                $text .= $part['text'];
                if (isset($part['thoughtSignature'])) {
                    $providerStateFragment = ['geminiTextSignature' => $part['thoughtSignature']];
                }
            }

            if (isset($part['functionCall'])) {
                $fc = $part['functionCall'];
                $name = $fc['name'] ?? '';
                $args = is_array($fc['args'] ?? null) ? $fc['args'] : [];
                $rawIndex = $index * 1000 + $position;
                $toolCallDelta = new ToolCallDelta(
                    index: $rawIndex,
                    id: $fc['id'] ?? null,
                    name: $name,
                    argumentsDelta: json_encode($args) ?: '',
                );
                if (isset($part['thoughtSignature'])) {
                    $providerStateFragment = ['geminiFunctionCallSignature' => ['index' => $rawIndex, 'signature' => $part['thoughtSignature']]];
                }
            }
        }

        $finishReason = $candidate['finishReason'] ?? null;
        $finished = $finishReason !== null && $finishReason !== 'STOP';

        // STOP with content is normal completion
        if ($finishReason === 'STOP') {
            $finished = true;
        }

        $usage = null;
        if (isset($data['usageMetadata'])) {
            $usage = new Usage(
                promptTokens: $data['usageMetadata']['promptTokenCount'] ?? 0,
                completionTokens: $data['usageMetadata']['candidatesTokenCount'] ?? 0,
                totalTokens: $data['usageMetadata']['totalTokenCount'] ?? 0,
                cachedPromptTokens: $data['usageMetadata']['cachedContentTokenCount'] ?? 0,
            );
        }

        return new StreamChunk(
            delta: $text,
            index: $index,
            finished: $finished,
            toolCallDeltas: $toolCallDelta === null ? [] : [$toolCallDelta],
            usage: $usage,
            reasoningDelta: $reasoningText,
            providerStateFragment: $providerStateFragment,
        );
    }

    /**
     * Fetches available models from Gemini's /models endpoint.
     * Strips the "models/" prefix from each model name.
     * Falls back to a curated static list if the endpoint is unavailable.
     *
     * @return string[]
     */
    public function getModels(): array
    {
        $response = $this->fetchRawModels('/models');
        $names = array_column($response['models'] ?? [], 'name');
        $models = array_values(array_filter(array_map(
            fn(string $name) => str_replace('models/', '', $name),
            $names,
        )));

        if (!empty($models)) {
            return $models;
        }

        // Fallback static list
        return [
            'gemini-2.0-flash',
            'gemini-2.0-flash-lite',
            'gemini-2.0-flash-thinking-exp-01-21',
            'gemini-1.5-pro',
            'gemini-1.5-pro-002',
            'gemini-1.5-flash',
            'gemini-1.5-flash-002',
            'gemini-1.5-flash-8b',
            'gemini-1.0-pro',
        ];
    }

    // ── EmbeddingProviderInterface ───────────────────────────────────────────

    public function embed(\MacroLLM\Message\EmbeddingRequest $request): \MacroLLM\Message\EmbeddingResponse
    {
        $model = $request->model ?? $this->config->defaultModel;

        // Use batchEmbedContents for multiple inputs, embedContent for single
        if (count($request->inputs) === 1) {
            $response = $this->fetchRaw("/models/{$model}:embedContent", [
                'model'   => "models/{$model}",
                'content' => ['parts' => [['text' => $request->inputs[0]]]],
            ]);
            $embeddings = [[$response['embedding']['values'] ?? []]];
            // flatten: embeddings is [[float[]]]
            $embeddings = [$response['embedding']['values'] ?? []];
        } else {
            $requests = array_map(
                fn(string $input) => [
                    'model'   => "models/{$model}",
                    'content' => ['parts' => [['text' => $input]]],
                ],
                $request->inputs,
            );

            if ($request->dimensions !== null) {
                foreach ($requests as &$req) {
                    $req['outputDimensionality'] = $request->dimensions;
                }
            }

            $response   = $this->fetchRaw("/models/{$model}:batchEmbedContents", ['requests' => $requests]);
            $embeddings = array_map(fn(array $e) => $e['values'], $response['embeddings'] ?? []);
        }

        return new \MacroLLM\Message\EmbeddingResponse($embeddings, new \MacroLLM\Message\Usage());
    }

    // ── ImageProviderInterface ───────────────────────────────────────────────

    public function generate(\MacroLLM\Message\ImageRequest $request): \MacroLLM\Message\ImageResponse
    {
        $model   = $request->model ?? $this->config->defaultModel;
        $payload = [
            'contents'            => [['parts' => [['text' => $request->prompt]]]],
            'generationConfig'    => ['responseModalities' => ['IMAGE', 'TEXT']],
        ];

        $response = $this->fetchRaw("/models/{$model}:generateContent", $payload);

        $images = [];
        foreach ($response['candidates'][0]['content']['parts'] ?? [] as $part) {
            if (isset($part['inlineData']['data'])) {
                $images[] = $part['inlineData']['data'];
            }
        }

        return new \MacroLLM\Message\ImageResponse($images);
    }

    /**
     * S6/L5: POST /v1beta/models/{model}:countTokens {"generateContentRequest": {<generateContent
     * body> + "model": "models/<model>"}} — mutually exclusive with a bare `{contents}` body, so the
     * whole request `toPayload()` builds for generateContent is reused, wrapped and model-prefixed.
     */
    public function countTokens(InternalRequest $request, array $providerFields = []): TokenCount
    {
        $model = $this->config->defaultModel;
        $generateContentRequest = ['model' => "models/{$model}", ...$this->toPayload($request)];

        $data = $this->fetchRaw("/models/{$model}:countTokens", ['generateContentRequest' => $generateContentRequest]);

        $details = $data['promptTokensDetails'] ?? null;

        return new TokenCount(
            inputTokens: $data['totalTokens'] ?? 0,
            // Provider fields (reasoning_effort, extra_body) have no verified equivalent on the count endpoint.
            source: $providerFields === [] ? 'provider' : 'provider-estimate',
            provider: $this->name(),
            model: $model,
            cachedTokens: $data['cachedContentTokenCount'] ?? 0,
            details: $details !== null ? ['promptTokensDetails' => $details] : null,
        );
    }

    private function fetchRaw(string $path, array $payload): array
    {
        return $this->httpClient($this->config->timeout ?? 60)->post($path, $payload);
    }

    // ── ProviderInterface ────────────────────────────────────────────────────

    private function mapMessage(InternalMessage $message): array
    {
        $role = match ($message->role) {
            Role::User      => 'user',
            Role::Assistant => 'model',
            Role::Tool      => 'user',
            default         => 'user',
        };

        // Tool result
        if ($message->role === Role::Tool) {
            return [
                'role'  => 'user',
                'parts' => [[
                    'functionResponse' => [
                        'name'     => $message->name ?? '',
                        'response' => ['result' => $message->content ?? ''],
                    ],
                ]],
            ];
        }

        // Assistant with tool calls. A thoughtSignature (T7b) must be resent exactly, attached to the same part
        // it arrived on: sibling to functionCall for a tool call, alongside the text part otherwise.
        if ($message->role === Role::Assistant && count($message->toolCalls) > 0) {
            $geminiState = $message->providerState['gemini'] ?? null;
            $parts = [];
            if ($message->content !== null) {
                $textPart = ['text' => $message->content];
                if (($geminiState['text'] ?? null) !== null) {
                    $textPart['thoughtSignature'] = $geminiState['text'];
                }
                $parts[] = $textPart;
            }
            foreach ($message->toolCalls as $i => $tc) {
                // Cast to object so an empty array serializes as {} not [].
                // Gemini's API requires a JSON object for the args field.
                $fcPart = ['functionCall' => ['name' => $tc->name, 'args' => (object) $tc->arguments]];
                if (isset($geminiState['functionCalls'][$i])) {
                    $fcPart['thoughtSignature'] = $geminiState['functionCalls'][$i];
                }
                $parts[] = $fcPart;
            }
            return ['role' => 'model', 'parts' => $parts];
        }

        // Assistant text-only turn that still carries a thoughtSignature (T7b) — no tool calls, but the signature
        // must still travel if it was issued.
        if ($message->role === Role::Assistant && isset($message->providerState['gemini']['text'])) {
            return ['role' => 'model', 'parts' => [[
                'text' => $message->content ?? '',
                'thoughtSignature' => $message->providerState['gemini']['text'],
            ]]];
        }

        // Multimodal user message (ContentPart[])
        if ($message->isMultimodal()) {
            $parts = array_map(function (ContentPart $part): array {
                return match ($part->type) {
                    ContentPartType::Text => ['text' => $part->value],
                    ContentPartType::ImageUrl => [
                        // Gemini supports fileData for URLs via File API; inline is base64 only
                        'fileData' => ['fileUri' => $part->value, 'mimeType' => 'image/jpeg'],
                    ],
                    ContentPartType::ImageBase64 => [
                        'inlineData' => [
                            'mimeType' => $part->mimeType ?? 'image/jpeg',
                            'data'     => $part->value,
                        ],
                    ],
                    // A MediaFile is always inlined, even when it wraps a URL: Gemini's fileData
                    // expects a File API URI, not an arbitrary remote URL, so URLs are fetched
                    // client-side instead.
                    ContentPartType::ImageMedia, ContentPartType::Audio => [
                        'inlineData' => ['mimeType' => $part->media->mimeType(), 'data' => $part->media->base64()],
                    ],
                    // Document (PDF) part (L3): no `Part.document` type exists on generateContent, so it is sent
                    // through the same generic inlineData Blob as images/audio — inferred from the API reference,
                    // not quoted verbatim for documents. No citations shape is documented for Gemini.
                    ContentPartType::Document => $part->citations
                        ? throw \MacroLLM\Exception\UnsupportedMediaException::forDocument($this->name())
                        : ['inlineData' => ['mimeType' => $part->media->mimeType(), 'data' => $part->media->base64()]],
                };
            }, $message->content);

            return ['role' => $role, 'parts' => $parts];
        }

        return ['role' => $role, 'parts' => [['text' => $message->content ?? '']]];
    }

    /**
     * @param ToolDefinition[] $tools
     * @return array<int, array<string, mixed>>
     */
    private function mapTools(array $tools): array
    {
        return array_map(
            fn(ToolDefinition $tool) => [
                'name' => $tool->name,
                'description' => $tool->description,
                'parameters' => ToolWire::schema($tool->parameters),
            ],
            $tools,
        );
    }

    private function mapFinishReason(?string $reason): FinishReason
    {
        return match ($reason) {
            'STOP' => FinishReason::Stop,
            'MAX_TOKENS' => FinishReason::Length,
            'SAFETY' => FinishReason::ContentFilter,
            'RECITATION' => FinishReason::ContentFilter,
            default => FinishReason::Stop,
        };
    }
}
