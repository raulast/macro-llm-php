<?php

declare(strict_types=1);

namespace MacroLLM\Provider;

use MacroLLM\Batch\BatchJob;
use MacroLLM\Batch\BatchResult;
use MacroLLM\Batch\BatchStatus;
use MacroLLM\Context\TokenCount;
use MacroLLM\Contract\BatchProviderInterface;
use MacroLLM\Contract\TokenCountingProviderInterface;
use MacroLLM\Exception\BatchValidationException;
use MacroLLM\Exception\InvalidGenerationOptionsException;
use MacroLLM\Message\ContentPart;
use MacroLLM\Message\ContentPartType;
use MacroLLM\Exception\StructuredOutputUnsupportedException;
use MacroLLM\Exception\UnsupportedGenerationOptionException;
use MacroLLM\Exception\UnsupportedMediaException;
use MacroLLM\Message\FinishReason;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\InternalResponse;
use MacroLLM\Message\Citation;
use MacroLLM\Message\Role;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Message\ToolCallDelta;
use MacroLLM\Message\Usage;
use MacroLLM\Tool\ToolCall;
use MacroLLM\Tool\ToolDefinition;
use MacroLLM\Tool\ToolWire;

class AnthropicProvider extends AbstractProvider implements BatchProviderInterface, TokenCountingProviderInterface
{
    private const BATCH_MAX_REQUESTS = 100_000;
    private const BATCH_MAX_BODY_BYTES = 256 * 1024 * 1024;

    /**
     * Models that reject BOTH `any` and `tool` tool_choice with a 400, regardless of thinking settings
     * (L2). Matched by model id prefix against the configured default model.
     */
    private const FORCED_TOOL_CHOICE_REJECTING_PREFIXES = [
        'claude-fable-5-2',
        'claude-fable-5-1',
        'claude-mythos-5-2',
        'claude-mythos-5-1',
        'claude-opus-5-6',
        'claude-opus-5-5',
        'claude-sonnet-5-6',
        'claude-sonnet-5-5',
    ];

    public function name(): string
    {
        return 'anthropic';
    }

    protected function defaultBaseUrl(): string
    {
        return 'https://api.anthropic.com/v1';
    }

    public function endpointPath(): string
    {
        return '/messages';
    }

    public function headers(): array
    {
        return [
            'x-api-key' => $this->requireApiKey(),
            'anthropic-version' => '2023-06-01',
            'content-type' => 'application/json',
        ];
    }

    public function toPayload(InternalRequest $request): array
    {
        $systemPrompt = '';
        $messages = [];

        foreach ($request->messages as $message) {
            if ($message->role === Role::System) {
                $systemPrompt .= ($systemPrompt !== '' ? "\n\n" : '') . $message->content;
                continue;
            }

            $mapped = $this->mapMessage($message);
            if ($message->cacheBreakpoint) {
                $mapped = $this->withCacheControl($mapped, $message->cacheBreakpointTtl);
            }

            // Results of parallel tool calls must all be in the one user message right after the tool_use
            // blocks; strict servers (DeepSeek's Anthropic endpoint) reject them split across user messages.
            $previous = array_key_last($messages);
            if ($message->role === Role::Tool && $previous !== null && self::isToolResultTurn($messages[$previous])) {
                $messages[$previous]['content'] = [...$messages[$previous]['content'], ...$mapped['content']];
                continue;
            }

            $messages[] = $mapped;
        }

        $options = $request->options;

        if ($options !== null && $options->seed !== null) {
            throw new UnsupportedGenerationOptionException('anthropic', 'seed');
        }

        if ($options !== null && $options->reasoningEffort === 'minimal') {
            throw new UnsupportedGenerationOptionException('anthropic', 'reasoningEffort');
        }

        $payload = [
            'model' => $this->config->defaultModel,
            'max_tokens' => $options?->maxTokens ?? 4096,
            'messages' => $messages,
        ];

        if ($systemPrompt !== '') {
            $payload['system'] = $systemPrompt;
        }

        if ($request->stream) {
            $payload['stream'] = true;
        }

        $tools = count($request->tools) > 0 ? $this->mapTools($request->tools) : [];
        if ($options !== null && $options->webSearch !== null) {
            $tools[] = $this->mapWebSearchTool($options->webSearch);
        }
        if ($tools !== []) {
            $payload['tools'] = $tools;
        }

        if ($request->responseFormat !== null) {
            if ($this->requestHasCitations($request->messages)) {
                throw StructuredOutputUnsupportedException::conflictsWith(
                    'anthropic',
                    'citations',
                    'document citations and output_config.format cannot be combined (400)',
                );
            }
            $this->applyStructuredOutput($payload, $request);
        }

        if ($options !== null) {
            if ($options->temperature !== null) {
                $payload['temperature'] = $options->temperature;
            }
            if ($options->topP !== null) {
                $payload['top_p'] = $options->topP;
            }
            if (count($options->stop) > 0) {
                $payload['stop_sequences'] = $options->stop;
            }
            if ($options->reasoningEffort === 'none') {
                $payload['thinking'] = ['type' => 'disabled'];
            } elseif ($options->reasoningEffort !== null) {
                $payload['thinking'] = ['type' => 'adaptive'];
                $payload['output_config'] = ['effort' => $options->reasoningEffort, ...($payload['output_config'] ?? [])];
            }

            $this->applyToolChoice($payload, $options, $request->tools);
        }

        $this->applyPromptCache($payload, $options ?? new \MacroLLM\Message\GenerationOptions(), $request->messages);

        return $payload;
    }

    /** @param InternalMessage[] $messages */
    private function requestHasCitations(array $messages): bool
    {
        foreach ($messages as $message) {
            if (!$message->isMultimodal()) {
                continue;
            }
            foreach ($message->content as $part) {
                if ($part->type === ContentPartType::Document && $part->citations) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * S2 prompt caching (L2): either AUTOMATIC mode (a single top-level `cache_control` that moves
     * forward over the request) or up to 4 EXPLICIT breakpoints on the system prompt, the last tool
     * definition, and/or individual messages (marked via {@see InternalMessage::withCacheBreakpoint()}).
     * Anthropic 400s on either violation, so both are refused here before sending: combining automatic
     * with any explicit breakpoint, more than 4 explicit breakpoints, or a 1h breakpoint placed after a 5m one.
     *
     * @param  array<string, mixed>  $payload
     * @param  InternalMessage[]  $allMessages  the ORIGINAL request messages, in wire order (system included)
     */
    private function applyPromptCache(array &$payload, \MacroLLM\Message\GenerationOptions $options, array $allMessages): void
    {
        $explicitTtls = [];
        if ($options->cacheSystemTtl !== null) {
            $explicitTtls[] = $options->cacheSystemTtl;
        }
        if ($options->cacheToolsTtl !== null) {
            $explicitTtls[] = $options->cacheToolsTtl;
        }
        foreach ($allMessages as $message) {
            if ($message->cacheBreakpoint) {
                $explicitTtls[] = $message->cacheBreakpointTtl;
            }
        }

        if ($options->promptCache !== null) {
            if ($explicitTtls !== []) {
                throw new \MacroLLM\Exception\InvalidGenerationOptionsException(
                    'promptCache (automatic) cannot be combined with explicit cache breakpoints (Anthropic rejects this with a 400).',
                );
            }
            $ttl = $options->promptCache->ttl;
            $payload['cache_control'] = $ttl === '5m' ? ['type' => 'ephemeral'] : ['type' => 'ephemeral', 'ttl' => $ttl];
            return;
        }

        if ($explicitTtls === []) {
            return;
        }

        if (count($explicitTtls) > 4) {
            throw new \MacroLLM\Exception\InvalidGenerationOptionsException(sprintf(
                'Anthropic allows at most 4 explicit cache breakpoints, got %d.',
                count($explicitTtls),
            ));
        }

        $seen5m = false;
        foreach ($explicitTtls as $ttl) {
            if ($ttl === '5m') {
                $seen5m = true;
            } elseif ($seen5m) {
                throw new \MacroLLM\Exception\InvalidGenerationOptionsException(
                    'Anthropic requires 1h cache breakpoints to come before 5m breakpoints in the request.',
                );
            }
        }

        if ($options->cacheSystemTtl !== null && isset($payload['system'])) {
            $cc = $this->cacheControlFor($options->cacheSystemTtl);
            $payload['system'] = [['type' => 'text', 'text' => $payload['system'], 'cache_control' => $cc]];
        }

        if ($options->cacheToolsTtl !== null && !empty($payload['tools'])) {
            $lastIndex = array_key_last($payload['tools']);
            $payload['tools'][$lastIndex]['cache_control'] = $this->cacheControlFor($options->cacheToolsTtl);
        }
    }

    /** @return array{type: string, ttl?: string} */
    private function cacheControlFor(string $ttl): array
    {
        return $ttl === '5m' ? ['type' => 'ephemeral'] : ['type' => 'ephemeral', 'ttl' => $ttl];
    }

    /**
     * Adds `cache_control` to the LAST content block of an already-mapped message, normalizing a
     * plain-string `content` into a one-block array first (Anthropic requires a block to attach it to).
     *
     * @param  array<string, mixed>  $mapped
     * @return array<string, mixed>
     */
    private function withCacheControl(array $mapped, string $ttl): array
    {
        $cc = $this->cacheControlFor($ttl);

        if (is_string($mapped['content'])) {
            $mapped['content'] = [['type' => 'text', 'text' => $mapped['content'], 'cache_control' => $cc]];
            return $mapped;
        }

        $content = $mapped['content'];
        $lastIndex = array_key_last($content);
        $content[$lastIndex]['cache_control'] = $cc;
        $mapped['content'] = $content;

        return $mapped;
    }

    /**
     * S1 tool_choice + parallel_tool_calls mapping (L2). `disable_parallel_tool_use` travels INSIDE
     * `tool_choice`, defaulting it to `{type: auto}` when no explicit toolChoice was given. Forced choice
     * (`any`/`tool`) 400s on the models in {@see FORCED_TOOL_CHOICE_REJECTING_PREFIXES}, so it is refused
     * here before anything is sent.
     *
     * @param  array<string, mixed>  $payload
     * @param  \MacroLLM\Tool\ToolDefinition[]  $tools
     */
    private function applyToolChoice(array &$payload, \MacroLLM\Message\GenerationOptions $options, array $tools): void
    {
        $toolChoice = null;

        if ($options->toolChoice !== null) {
            $tc = $options->toolChoice;

            if ($tc->type === 'tool') {
                $this->assertToolExists($tc->toolName, $tools);
            }

            if (($tc->type === 'required' || $tc->type === 'tool') && $this->rejectsForcedToolChoice()) {
                throw new \MacroLLM\Exception\InvalidGenerationOptionsException(sprintf(
                    'Model "%s" rejects forced tool use (toolChoice required/tool) with a 400; use '
                    . 'ToolChoice::auto() instead.',
                    $this->config->defaultModel,
                ));
            }

            $toolChoice = match ($tc->type) {
                'auto' => ['type' => 'auto'],
                'required' => ['type' => 'any'],
                'none' => ['type' => 'none'],
                'tool' => ['type' => 'tool', 'name' => $tc->toolName],
            };
        }

        if ($options->parallelToolCalls === false) {
            $toolChoice = ($toolChoice ?? ['type' => 'auto']) + ['disable_parallel_tool_use' => true];
        }

        if ($toolChoice !== null) {
            $payload['tool_choice'] = $toolChoice;
        }
    }

    /** @param  \MacroLLM\Tool\ToolDefinition[]  $tools */
    private function assertToolExists(?string $name, array $tools): void
    {
        foreach ($tools as $tool) {
            if ($tool->name === $name) {
                return;
            }
        }

        throw new \MacroLLM\Exception\InvalidGenerationOptionsException(sprintf(
            'toolChoice names tool "%s", which is not among the request\'s tools.',
            $name,
        ));
    }

    private function rejectsForcedToolChoice(): bool
    {
        foreach (self::FORCED_TOOL_CHOICE_REJECTING_PREFIXES as $prefix) {
            if (str_starts_with($this->config->defaultModel, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Anthropic has a native `output_config.format` for structured output (no beta header, "All models"), so no
     * tool is forced and no `tool_choice` is set: the forced-tool approach this provider used before pinned
     * `tool_choice: {type: tool}`, which current Claude models (Fable/Mythos 5.x, Opus 5.6/5.5, Sonnet 5.6/5.5)
     * reject with a 400 regardless of thinking settings. The JSON answer arrives in the ordinary text content
     * block, so {@see toResponse()} needs no special unwrapping and {@see parseStreamEvent()} streams it as
     * ordinary `text_delta`.
     *
     * `output_config` may already carry `effort` (T7a's reasoning mapping, set earlier in {@see toPayload()}), so
     * `format` is merged into it rather than clobbering the key.
     *
     * The schema is NOT run through the dialect engine: Anthropic consumes it as plain JSON Schema, and this
     * package has not verified Anthropic's subset. Passing it through makes no claim; filtering it against a
     * guessed list would make a false one. Verifying that subset is a recorded follow-up.
     *
     * JSON outputs cannot be combined with citations (400) — relevant once citations are supported (T3).
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyStructuredOutput(array &$payload, InternalRequest $request): void
    {
        $format = $request->responseFormat;

        if ($format->type !== 'json_schema') {
            throw StructuredOutputUnsupportedException::noSuchMode(
                'anthropic',
                $format->type,
                'a schema is required, and Anthropic documents no schema-less JSON mode for output_config.format',
            );
        }

        if ($format->schema === null) {
            throw new \LogicException('A json_schema ResponseFormat must carry a schema.');
        }

        $payload['output_config'] = [
            ...($payload['output_config'] ?? []),
            'format' => ['type' => 'json_schema', 'schema' => $format->schema],
        ];
    }

    public function toResponse(array $providerResponse): InternalResponse
    {
        $content = null;
        $toolCalls = [];
        $reasoning = null;
        $reasoningBlocks = [];
        $citations = [];

        foreach ($providerResponse['content'] ?? [] as $block) {
            if ($block['type'] === 'text') {
                $start = strlen($content ?? '');
                $content = ($content ?? '') . $block['text'];
                $end = strlen($content);
                foreach ($block['citations'] ?? [] as $rawCitation) {
                    $citations[] = Citation::fromAnthropic($rawCitation, $start, $end);
                }
            }

            // An empty `thinking` string (summary/omitted per display settings) is not exposed as reasoning text,
            // but the block itself is still kept in $reasoningBlocks (T7b): the tool-use rule requires resending
            // every thinking/redacted_thinking block unchanged, even one Claude chose to summarize away.
            if ($block['type'] === 'thinking') {
                if (($block['thinking'] ?? '') !== '') {
                    $reasoning = ($reasoning ?? '') . $block['thinking'];
                }
                $reasoningBlocks[] = [
                    'type' => 'thinking',
                    'thinking' => $block['thinking'] ?? '',
                    'signature' => $block['signature'] ?? '',
                ];
            }

            if ($block['type'] === 'redacted_thinking') {
                $reasoningBlocks[] = ['type' => 'redacted_thinking', 'data' => $block['data'] ?? ''];
            }

            if ($block['type'] === 'tool_use') {
                $toolCalls[] = new ToolCall(
                    id: $block['id'],
                    name: $block['name'],
                    arguments: $block['input'] ?? [],
                );
            }

            // Server tool blocks (S4/L4) are NOT tool calls: `server_tool_use` (the query the model asked for)
            // and `web_search_tool_result` (the results) are executed server-side by Anthropic itself, never by
            // this package's Agent. Both are kept unchanged, in original order, in $reasoningBlocks so the next
            // turn re-sends them byte-for-byte (encrypted_content must travel back unmodified or 400).
            if ($block['type'] === 'server_tool_use' || $block['type'] === 'web_search_tool_result') {
                $reasoningBlocks[] = $block;
            }
        }

        $finishReason = $this->mapStopReason($providerResponse['stop_reason'] ?? 'end_turn');

        $usage = new Usage(reported: false, breakdownReported: false);
        if (isset($providerResponse['usage'])) {
            $usage = self::usageFromAnthropic($providerResponse['usage']);
        }

        $knownKeys = ['id', 'type', 'role', 'content', 'model', 'stop_reason', 'stop_sequence', 'usage'];
        $extra = array_diff_key($providerResponse, array_flip($knownKeys));

        return new InternalResponse(
            content: $content,
            finishReason: $finishReason,
            toolCalls: $toolCalls,
            usage: $usage,
            extra: $extra,
            reasoning: $reasoning,
            providerState: $reasoningBlocks !== [] ? ['anthropic' => $reasoningBlocks] : null,
            citations: $citations,
        );
    }

    public function parseStreamEvent(string $rawEvent, int $index): ?StreamChunk
    {
        $rawEvent = trim($rawEvent);

        if ($rawEvent === '') {
            return null;
        }

        // Anthropic sends "event: <type>" followed by "data: <json>"
        // We handle both formats: just data lines or event+data pairs
        if (str_starts_with($rawEvent, 'event: message_stop')) {
            return new StreamChunk(delta: '', index: $index, finished: true);
        }

        if (!str_starts_with($rawEvent, 'data: ')) {
            return null;
        }

        $json = substr($rawEvent, 6);
        $data = json_decode($json, true);

        if ($data === null) {
            return null;
        }

        // content_block_start event: the start of a tool_use block carries id + name, no arguments yet.
        if (($data['type'] ?? '') === 'content_block_start') {
            $block = $data['content_block'] ?? [];
            $blockIndex = $data['index'] ?? 0;

            if (($block['type'] ?? '') === 'tool_use') {
                $id = $block['id'] ?? null;
                $name = $block['name'] ?? null;
                return new StreamChunk(delta: '', index: $index, toolCallDeltas: [new ToolCallDelta(index: $blockIndex, id: $id, name: $name)]);
            }

            // server_tool_use/web_search_tool_result (S4/L4): common case, arrive whole at content_block_start
            // (the query/results are server-generated, not model-token-streamed). A server_tool_use block whose
            // `input` instead streams via input_json_delta is NOT reassembled here: parseStreamEvent is stateless
            // per call and cannot tell that delta apart from an ordinary tool_use argument delta at the same
            // index — documented limitation, see ProviderStateAccumulator::anthropicStart().
            if (($block['type'] ?? '') === 'server_tool_use' || ($block['type'] ?? '') === 'web_search_tool_result') {
                return new StreamChunk(
                    delta: '',
                    index: $index,
                    providerStateFragment: ['anthropicStart' => ['index' => $blockIndex, 'block' => $block]],
                );
            }

            // thinking (text streamed via deltas below) and redacted_thinking (arrives whole, here) — T7b.
            if (($block['type'] ?? '') === 'thinking' || ($block['type'] ?? '') === 'redacted_thinking') {
                return new StreamChunk(
                    delta: '',
                    index: $index,
                    providerStateFragment: ['anthropicStart' => ['index' => $blockIndex, 'block' => $block]],
                );
            }

            // text block start (T3): marks where this block begins in the concatenated response content,
            // so a later citations_delta on the same index can be located once the block finishes streaming.
            if (($block['type'] ?? '') === 'text') {
                return new StreamChunk(delta: '', index: $index, textBlockIndex: $blockIndex);
            }

            return null;
        }

        // content_block_delta event
        if (($data['type'] ?? '') === 'content_block_delta') {
            if (($data['delta']['type'] ?? '') === 'input_json_delta') {
                $blockIndex = $data['index'] ?? 0;
                $partial = $data['delta']['partial_json'] ?? '';
                return new StreamChunk(delta: '', index: $index, toolCallDeltas: [new ToolCallDelta(index: $blockIndex, argumentsDelta: $partial)]);
            }

            if (($data['delta']['type'] ?? '') === 'thinking_delta') {
                $thinking = $data['delta']['thinking'] ?? '';
                $blockIndex = $data['index'] ?? 0;
                return new StreamChunk(
                    delta: '',
                    index: $index,
                    reasoningDelta: $thinking,
                    providerStateFragment: ['anthropicThinkingDelta' => ['index' => $blockIndex, 'text' => $thinking]],
                );
            }

            if (($data['delta']['type'] ?? '') === 'signature_delta') {
                $blockIndex = $data['index'] ?? 0;
                $signature = $data['delta']['signature'] ?? '';
                return new StreamChunk(
                    delta: '',
                    index: $index,
                    providerStateFragment: ['anthropicSignatureDelta' => ['index' => $blockIndex, 'signature' => $signature]],
                );
            }

            if (($data['delta']['type'] ?? '') === 'citations_delta') {
                $blockIndex = $data['index'] ?? 0;
                $citation = $data['delta']['citation'] ?? [];
                return new StreamChunk(delta: '', index: $index, citationFragment: ['blockIndex' => $blockIndex, 'citation' => $citation]);
            }

            $text = $data['delta']['text'] ?? '';
            return new StreamChunk(delta: $text, index: $index, textBlockIndex: $data['index'] ?? 0);
        }

        // content_block_stop: nothing new to report, the tool_use block is already fully accumulated.
        if (($data['type'] ?? '') === 'content_block_stop') {
            return null;
        }

        // message_start carries the input token count (plus cache reads/writes, already known at this point)
        // up front; output tokens are not known yet.
        if (($data['type'] ?? '') === 'message_start') {
            $rawUsage = $data['message']['usage'] ?? null;
            if (($rawUsage['input_tokens'] ?? null) === null) {
                return null;
            }
            $usage = self::usageFromAnthropic(['output_tokens' => 0, ...$rawUsage]);
            return new StreamChunk(delta: '', index: $index, usage: $usage);
        }

        // message_delta event (contains stop_reason and, finally, output_tokens)
        if (($data['type'] ?? '') === 'message_delta') {
            $outputTokens = $data['usage']['output_tokens'] ?? null;
            return new StreamChunk(
                delta: '',
                index: $index,
                finished: true,
                usage: $outputTokens === null ? null : new Usage(completionTokens: $outputTokens),
            );
        }

        return null;
    }

    /**
     * Fetches available models from Anthropic's /models endpoint.
     * Falls back to a curated static list if the endpoint is unavailable.
     *
     * @return string[]
     */
    public function getModels(): array
    {
        $response = $this->fetchRawModels('/models');
        $models = array_values(array_filter(array_column($response['data'] ?? [], 'id')));

        if (!empty($models)) {
            return $models;
        }

        // Fallback static list
        return [
            'claude-opus-4-5',
            'claude-sonnet-4-5',
            'claude-haiku-4-5',
            'claude-3-7-sonnet-20250219',
            'claude-3-5-sonnet-20241022',
            'claude-3-5-sonnet-20240620',
            'claude-3-5-haiku-20241022',
            'claude-3-opus-20240229',
            'claude-3-sonnet-20240229',
            'claude-3-haiku-20240307',
        ];
    }

    /** @param array<string, mixed> $wireMessage */
    private static function isToolResultTurn(array $wireMessage): bool
    {
        if ($wireMessage['role'] !== 'user' || !is_array($wireMessage['content']) || $wireMessage['content'] === []) {
            return false;
        }
        foreach ($wireMessage['content'] as $block) {
            if (($block['type'] ?? null) !== 'tool_result') {
                return false;
            }
        }

        return true;
    }

    private function mapMessage(InternalMessage $message): array
    {
        $role = match ($message->role) {
            Role::User      => 'user',
            Role::Assistant => 'assistant',
            Role::Tool      => 'user',
            default         => 'user',
        };

        // Tool result
        if ($message->role === Role::Tool) {
            return [
                'role'    => 'user',
                'content' => [[
                    'type'        => 'tool_result',
                    'tool_use_id' => $message->toolCallId,
                    'content'     => $message->content ?? '',
                ]],
            ];
        }

        // Assistant message carrying reasoning state and/or tool calls. The tool-use rule (L20) requires the
        // thinking/redacted_thinking blocks FIRST, unmodified, in original order — before text or tool_use.
        $anthropicState = $message->providerState['anthropic'] ?? null;
        if ($message->role === Role::Assistant && ($anthropicState !== null || count($message->toolCalls) > 0)) {
            $content = [];

            foreach ($anthropicState ?? [] as $block) {
                $content[] = match ($block['type']) {
                    'redacted_thinking' => ['type' => 'redacted_thinking', 'data' => $block['data']],
                    'thinking' => ['type' => 'thinking', 'thinking' => $block['thinking'], 'signature' => $block['signature']],
                    // server_tool_use/web_search_tool_result (S4/L4): already in exact wire shape, re-sent
                    // unchanged — Anthropic requires encrypted_content to travel back byte-for-byte or 400s.
                    default => $block,
                };
            }

            if ($message->content !== null) {
                $content[] = ['type' => 'text', 'text' => $message->content];
            }
            foreach ($message->toolCalls as $tc) {
                $content[] = [
                    'type'  => 'tool_use',
                    'id'    => $tc->id,
                    'name'  => $tc->name,
                    // Cast to object so an empty array serializes as {} not [].
                    // Anthropic's API requires a JSON object for the input field.
                    'input' => (object) $tc->arguments,
                ];
            }
            return ['role' => 'assistant', 'content' => $content];
        }

        // Multimodal user message (ContentPart[])
        if ($message->isMultimodal()) {
            $content = array_map(function (ContentPart $part): array {
                return match ($part->type) {
                    ContentPartType::Text => [
                        'type' => 'text',
                        'text' => $part->value,
                    ],
                    ContentPartType::ImageUrl => [
                        'type'   => 'image',
                        'source' => ['type' => 'url', 'url' => $part->value],
                    ],
                    ContentPartType::ImageBase64 => [
                        'type'   => 'image',
                        'source' => [
                            'type'       => 'base64',
                            'media_type' => $part->mimeType ?? 'image/jpeg',
                            'data'       => $part->value,
                        ],
                    ],
                    ContentPartType::ImageMedia => $part->media->isUrl()
                        ? ['type' => 'image', 'source' => ['type' => 'url', 'url' => $part->media->url()]]
                        : ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $part->media->mimeType(), 'data' => $part->media->base64()]],
                    ContentPartType::Audio => throw UnsupportedMediaException::forAudio($this->name()),
                    ContentPartType::Document => $this->mapDocumentMedia($part),
                };
            }, $message->content);

            return ['role' => $role, 'content' => $content];
        }

        return ['role' => $role, 'content' => $message->content ?? ''];
    }

    /**
     * Anthropic's document part (L3): only `application/pdf` has a verified shape, so any other MIME
     * type is refused before sending. `citations: {enabled: true}` is sent only when requested; a
     * title/context are kept on the part for future use but never put on the wire (L3: not verified).
     *
     * @return array<string, mixed>
     */
    private function mapDocumentMedia(ContentPart $part): array
    {
        $media = $part->media;

        if ($media->mimeType() !== 'application/pdf') {
            throw UnsupportedMediaException::forMimeType($this->name(), $media->mimeType());
        }

        $document = [
            'type'   => 'document',
            'source' => $media->isUrl()
                ? ['type' => 'url', 'url' => $media->url()]
                : ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => $media->base64()],
        ];

        if ($part->citations) {
            $document['citations'] = ['enabled' => true];
        }

        return $document;
    }

    /**
     * Anthropic's web search server tool (S4/L4): `web_search_20250305` is used as the default version
     * (widest platform support) rather than the newer dynamic-filtering/response_inclusion versions.
     */
    private function mapWebSearchTool(\MacroLLM\Message\WebSearch $webSearch): array
    {
        $tool = ['type' => 'web_search_20250305', 'name' => 'web_search'];

        if ($webSearch->maxUses !== null) {
            $tool['max_uses'] = $webSearch->maxUses;
        }
        if ($webSearch->allowedDomains !== []) {
            $tool['allowed_domains'] = $webSearch->allowedDomains;
        }
        if ($webSearch->blockedDomains !== []) {
            $tool['blocked_domains'] = $webSearch->blockedDomains;
        }
        if ($webSearch->userLocation !== null) {
            $tool['user_location'] = ['type' => 'approximate', ...$webSearch->userLocation];
        }

        return $tool;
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
                'input_schema' => ToolWire::schema($tool->parameters),
            ],
            $tools,
        );
    }

    /**
     * Anthropic's `input_tokens` counts only tokens AFTER the last cache breakpoint (L2), so
     * {@see Usage::$promptTokens} is made the TOTAL here (input + cache read + cache creation),
     * consistent with every other provider this package maps.
     *
     * @param  array<string, mixed>  $raw
     */
    private static function usageFromAnthropic(array $raw): Usage
    {
        $input = $raw['input_tokens'] ?? 0;
        $output = $raw['output_tokens'] ?? 0;
        $cacheRead = $raw['cache_read_input_tokens'] ?? 0;
        $cacheWrite = $raw['cache_creation_input_tokens'] ?? 0;
        $write5m = $raw['cache_creation']['ephemeral_5m_input_tokens'] ?? 0;
        $write1h = $raw['cache_creation']['ephemeral_1h_input_tokens'] ?? 0;
        $webSearchRequests = $raw['server_tool_use']['web_search_requests'] ?? 0;
        $promptTotal = $input + $cacheRead + $cacheWrite;

        return new Usage(
            promptTokens: $promptTotal,
            completionTokens: $output,
            totalTokens: $promptTotal + $output,
            cachedPromptTokens: $cacheRead,
            cacheWritePromptTokens: $cacheWrite,
            cacheWrite5mTokens: $write5m,
            cacheWrite1hTokens: $write1h,
            webSearchRequests: $webSearchRequests,
        );
    }

    /**
     * S5/L5: each request is built through this provider's own {@see toPayload()}, so every chat() option
     * (caching, documents, tool_choice, etc.) maps identically here; whatever `toPayload()` would reject is
     * rejected the same way, before anything is sent. `stream` is removed; Anthropic rejects it async
     * otherwise, but this package refuses it up front instead.
     *
     * @param array<string, \MacroLLM\Message\InternalRequest> $requestsByCustomId
     */
    public function submitBatch(array $requestsByCustomId): BatchJob
    {
        if (count($requestsByCustomId) > self::BATCH_MAX_REQUESTS) {
            throw new BatchValidationException(sprintf(
                'Anthropic batches allow at most %d requests, got %d.',
                self::BATCH_MAX_REQUESTS,
                count($requestsByCustomId),
            ));
        }

        $requests = [];
        $model = null;

        foreach ($requestsByCustomId as $customId => $request) {
            $customId = (string) $customId;
            if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $customId)) {
                throw new BatchValidationException("Anthropic custom_id \"{$customId}\" must match ^[a-zA-Z0-9_-]{1,64}\$.");
            }
            if ($request->stream) {
                throw new BatchValidationException("Batch request \"{$customId}\" must not set stream.");
            }

            $params = $this->toPayload($request);
            unset($params['stream']);
            $model ??= $params['model'] ?? null;
            $requests[] = ['custom_id' => $customId, 'params' => $params];
        }

        if ($requests === []) {
            throw new BatchValidationException('A batch must contain at least one request.');
        }

        $body = ['requests' => $requests];
        if (strlen((string) json_encode($body)) > self::BATCH_MAX_BODY_BYTES) {
            throw new BatchValidationException('Anthropic batches allow at most 256 MB per request body.');
        }

        $data = $this->httpClient($this->config->timeout ?? 60)->post('/messages/batches', $body);

        return $this->toBatchJob($data, $model);
    }

    public function fetchBatchStatus(string $id): BatchJob
    {
        $data = $this->httpClient($this->config->timeout ?? 60)->getJson("/messages/batches/{$id}");

        return $this->toBatchJob($data, null);
    }

    public function cancelBatch(string $id): BatchJob
    {
        $data = $this->httpClient($this->config->timeout ?? 60)->post("/messages/batches/{$id}/cancel", []);

        return $this->toBatchJob($data, null);
    }

    /** @return iterable<BatchResult> */
    public function fetchBatchResults(BatchJob $job): iterable
    {
        $raw = $this->httpClient($this->config->timeout ?? 60)->getRaw("/messages/batches/{$job->id}/results");

        foreach (preg_split('/\r?\n/', trim($raw)) as $line) {
            if ($line === '') {
                continue;
            }
            yield $this->batchResultFromLine(json_decode($line, true) ?? []);
        }
    }

    /** @param array<string, mixed> $line */
    private function batchResultFromLine(array $line): BatchResult
    {
        $customId = $line['custom_id'] ?? '';
        $result = $line['result'] ?? [];
        $type = $result['type'] ?? 'errored';

        if ($type === 'succeeded') {
            $message = $result['message'] ?? [];

            return new BatchResult(
                $customId,
                response: $this->toResponse($message),
                model: $message['model'] ?? null,
                raw: $line,
            );
        }

        if ($type === 'errored') {
            $error = $result['error'] ?? [];

            return new BatchResult($customId, errorType: $error['type'] ?? 'error', errorMessage: $error['message'] ?? null, raw: $line);
        }

        // canceled / expired: no message body, no structured error (L5).
        return new BatchResult($customId, errorType: $type, errorMessage: "Request {$type}.", raw: $line);
    }

    /** @param array<string, mixed> $data */
    private function toBatchJob(array $data, ?string $fallbackModel): BatchJob
    {
        $raw = $data['processing_status'] ?? 'in_progress';

        return new BatchJob(
            id: $data['id'] ?? '',
            provider: $this->name(),
            model: $fallbackModel,
            status: BatchStatus::fromAnthropic($raw),
            rawStatus: $raw,
            requestCounts: $data['request_counts'] ?? [],
            createdAt: isset($data['created_at']) ? new \DateTimeImmutable($data['created_at']) : null,
            expiresAt: isset($data['expires_at']) ? new \DateTimeImmutable($data['expires_at']) : null,
            raw: $data,
        );
    }

    /**
     * S6/L5: POST /v1/messages/count_tokens with the same fields `toPayload()` builds for a real request
     * (model, system, messages, tools, thinking), since count_tokens is validated as if it were a real
     * Messages call. Rejected up front, before sending (both become `invalid_request_error` on the wire,
     * but this package never gives Anthropic the chance to say so): document parts sourced from a `url`
     * (base64 only is accepted) and server tools (web search). The response is an ESTIMATE with the
     * model's own tokenizer (L5: "might differ by a small amount"), never the billed count.
     */
    public function countTokens(InternalRequest $request, array $providerFields = []): TokenCount
    {
        foreach ($request->messages as $message) {
            if (!$message->isMultimodal()) {
                continue;
            }
            foreach ($message->content as $part) {
                if ($part->type === ContentPartType::Document && $part->media->isUrl()) {
                    throw new InvalidGenerationOptionsException(
                        'Anthropic count_tokens rejects document sources other than base64 (url sources are an invalid_request_error).',
                    );
                }
            }
        }

        if ($request->options?->webSearch !== null) {
            throw new InvalidGenerationOptionsException('Anthropic count_tokens rejects server tools (web search).');
        }

        $payload = $this->toPayload($request);
        $body = array_intersect_key($payload, array_flip(['model', 'system', 'messages', 'tools', 'thinking']));

        $data = $this->httpClient($this->config->timeout ?? 60)->post('/messages/count_tokens', $body);

        return new TokenCount(
            inputTokens: $data['input_tokens'] ?? 0,
            source: 'provider-estimate',
            provider: $this->name(),
            model: $this->config->defaultModel,
        );
    }

    private function mapStopReason(?string $reason): FinishReason
    {
        return match ($reason) {
            'end_turn' => FinishReason::Stop,
            'tool_use' => FinishReason::ToolCalls,
            'max_tokens' => FinishReason::Length,
            'stop_sequence' => FinishReason::Stop,
            default => FinishReason::Stop,
        };
    }
}
