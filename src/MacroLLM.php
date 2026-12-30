<?php

declare(strict_types=1);

namespace MacroLLM;

use Generator;
use MacroLLM\Agent\Agent;
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Config\Config;
use MacroLLM\Contract\ProviderInterface;
use MacroLLM\Exception\ExtraBodyConflictException;
use MacroLLM\Exception\MacroLLMException;
use MacroLLM\Exception\MissingApiKeyException;
use MacroLLM\Exception\ProviderFailoverException;
use MacroLLM\Exception\ProviderRequestException;
use MacroLLM\Exception\StreamInterruptedException;
use MacroLLM\Exception\UnsupportedCapabilityException;
use MacroLLM\Http\HttpClient;
use MacroLLM\Message\FinishReason;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\InternalResponse;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Message\Usage;
use MacroLLM\Observability\NullObserver;
use MacroLLM\Observability\Observation;
use MacroLLM\Observability\ObserverInterface;
use MacroLLM\Orchestration\Orchestrator;
use MacroLLM\Pricing\CostCalculator;
use MacroLLM\Pricing\PriceTable;
use MacroLLM\Provider\FailoverPolicy;
use MacroLLM\Provider\ProviderFactory;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;

final class MacroLLM
{
    private readonly ToolRegistry $tools;
    private readonly SkillRegistry $skills;
    private readonly ObserverInterface $observer;
    private readonly CostCalculator $costCalculator;

    public function __construct(
        private readonly Config $config,
        private readonly ProviderRegistry $providers,
        ?ToolRegistry $tools = null,
        ?SkillRegistry $skills = null,
        /**
         * Optional Guzzle handler stack factory for testing.
         * When non-null, the callable is invoked before each HTTP request and
         * its return value is passed as the handler to HttpClient, bypassing
         * the real cURL transport. Production callers must never set this.
         *
         * @internal
         * @var (\Closure(): callable)|null
         */
        private readonly ?\Closure $httpHandlerFactory = null,
        ?ObserverInterface $observer = null,
        ?PriceTable $priceTable = null,
    ) {
        $this->tools = $tools ?? new ToolRegistry();
        $this->skills = $skills ?? new SkillRegistry($this->tools);
        $this->observer = $observer ?? new NullObserver();
        $this->costCalculator = new CostCalculator($priceTable ?? PriceTable::defaults()->withOverrides($config->pricing()));
    }

    /**
     * Standalone bootstrap without a DI container.
     */
    public static function standalone(Config $config, ?ObserverInterface $observer = null, ?PriceTable $priceTable = null): self
    {
        $tools = new ToolRegistry();
        $skills = new SkillRegistry($tools);
        $providers = new ProviderRegistry();

        // Register providers from config
        $configArray = self::extractProviderNames($config);
        foreach ($configArray as $name) {
            $providerConfig = $config->provider($name);
            if ($providerConfig !== null && ProviderFactory::supports($name)) {
                $providers->register(ProviderFactory::make($name, $providerConfig));
            }
        }

        return new self($config, $providers, $tools, $skills, observer: $observer, priceTable: $priceTable);
    }

    /** Observer failures never break the call: every `observe()` is wrapped here (L7). */
    private function emit(Observation $observation): void
    {
        try {
            $this->observer->observe($observation);
        } catch (\Throwable) {
        }
    }

    private static function newRequestId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * Shared Request/Response/Error wrapper for the non-chat capabilities (embed/image/audio/transcribe/
     * translate/decide/rerank). Emitted only once the provider has actually been resolved and type-checked
     * by the caller (T3b, L9): the unsupported-provider RuntimeException path never reaches here, so it never
     * emits a Request for a call that was never attempted.
     *
     * @template T
     * @param  callable(): T       $call
     * @param  (callable(T): ?Usage)|null  $usageOf
     * @return T
     */
    private function observeCapability(string $capability, string $providerName, ?string $model, callable $call, ?callable $usageOf = null): mixed
    {
        $requestId = self::newRequestId();
        $context = ['capability' => $capability];
        $this->emit(Observation::request($requestId, $providerName, $model, $context));
        $start = microtime(true);

        try {
            $result = $call();
            $durationMs = (microtime(true) - $start) * 1000;
            $usage = $usageOf !== null ? $usageOf($result) : null;
            $this->emit(Observation::response($requestId, $providerName, $model, $durationMs, $usage, context: $context));

            return $result;
        } catch (\Throwable $e) {
            $durationMs = (microtime(true) - $start) * 1000;
            $this->emit(Observation::error($requestId, $providerName, $model, $durationMs, $e, context: $context));
            throw $e;
        }
    }

    /**
     * Registers one PendingRequest macro per provider.
     */
    public function registerMacros(): void
    {
        foreach ($this->providers->all() as $name => $provider) {
            $this->registerMacro($name);
        }
    }

    /**
     * Send a chat completion request.
     */
    public function chat(InternalRequest $request, ?string $provider = null): InternalResponse
    {
        $primary = $this->resolveProviderName($provider, $request);
        $requestId = self::newRequestId();

        return $this->throughChain(
            $this->providerChain($primary),
            $request,
            function (string $name, ProviderInterface $instance, Config $mergedConfig) use ($request, $requestId): InternalResponse {
                $model = $mergedConfig->provider($name)?->defaultModel;
                $this->emit(Observation::request($requestId, $name, $model));
                $start = microtime(true);

                try {
                    $payload = self::withProviderFields($name, $instance->toPayload($request), $mergedConfig);

                    $data = $this->send($name, fn (): array => (new HttpClient(
                        $instance->baseUrl(),
                        $instance->headers(),
                        // A provider's own timeout/retries/delay win (documented as per-provider overrides; a slow
                        // local model needs more than the global default).
                        $mergedConfig->provider($name)?->timeout ?? $mergedConfig->timeout(),
                        $mergedConfig->provider($name)?->retries ?? $mergedConfig->retries(),
                        $mergedConfig->provider($name)?->retryDelayMs ?? $mergedConfig->retryDelayMs(),
                        $this->httpHandlerFactory !== null ? ($this->httpHandlerFactory)() : null,
                        connectTimeout: null,
                        observer: $this->observer,
                        requestId: $requestId,
                        providerName: $name,
                    ))->post($instance->endpointPath(), $payload));

                    $response = $instance->toResponse($data)->withProviderName($name);
                    $cost = $this->costCalculator->forResponse($name, $model, $response->usage);
                    $response = $response->withCost($cost);
                    $durationMs = (microtime(true) - $start) * 1000;
                    $this->emit(Observation::response($requestId, $name, $model, $durationMs, $response->usage, $response->finishReason->value, ['cost' => $cost]));

                    return $response;
                } catch (\Throwable $e) {
                    $durationMs = (microtime(true) - $start) * 1000;
                    $this->emit(Observation::error($requestId, $name, $model, $durationMs, $e));
                    throw $e;
                }
            },
            $requestId
        );
    }

    /**
     * SSE streaming; yields StreamChunk objects.
     * Falls back to single chat() if provider doesn't support streaming.
     *
     * @return Generator<int, StreamChunk>
     */
    public function stream(InternalRequest $request, ?string $provider = null): Generator
    {
        $primary = $this->resolveProviderName($provider, $request);
        $requestId = self::newRequestId();
        $streamStart = microtime(true);

        if (!$this->providers->get($primary)->supportsStreaming()) {
            $response = $this->chat($request, $primary);
            yield new StreamChunk(
                delta: $response->content ?? '',
                index: 0,
                finished: true,
                response: $response,
            );
            return;
        }

        $streamRequest = new InternalRequest(
            messages: $request->messages,
            tools: $request->tools,
            configOverride: $request->configOverride,
            stream: true,
            // Carried, not dropped: this method rebuilds the request, and a rebuild that silently loses the
            // response format makes structured output unreachable from the streaming path even where the
            // provider supports it.
            responseFormat: $request->responseFormat,
            options: $request->options,
        );

        $answeredBy = $primary;

        // The hop covers only the request that STARTS the stream. Once bytes are flowing, switching providers would
        // splice two different responses into one, which would be worse than the failure it hid.
        $streamModel = null;

        try {
            $events = $this->throughChain(
                $this->streamingChain($primary),
                $request,
                function (string $name, ProviderInterface $instance, Config $mergedConfig) use ($streamRequest, &$answeredBy, &$streamModel, $requestId): \Generator {
                    $answeredBy = $name;
                    $streamModel = $mergedConfig->provider($name)?->defaultModel;
                    $this->emit(Observation::request($requestId, $name, $streamModel));

                    $payload = self::withProviderFields($name, $instance->toPayload($streamRequest), $mergedConfig);

                    return $this->send($name, fn (): \Generator => (new HttpClient(
                        $instance->baseUrl(),
                        $instance->headers(),
                        // A provider's own timeout/retries/delay win (documented as per-provider overrides; a slow
                        // local model needs more than the global default).
                        $mergedConfig->provider($name)?->timeout ?? $mergedConfig->timeout(),
                        $mergedConfig->provider($name)?->retries ?? $mergedConfig->retries(),
                        $mergedConfig->provider($name)?->retryDelayMs ?? $mergedConfig->retryDelayMs(),
                        // The same `@internal` seam `chat()` passes. Its absence was why this path had no offline test
                        // at all: without it every attempt is a real network call, so nothing could stub a stream.
                        $this->httpHandlerFactory !== null ? ($this->httpHandlerFactory)() : null,
                        connectTimeout: null,
                        observer: $this->observer,
                        requestId: $requestId,
                        providerName: $name,
                    ))->streamEvents($instance->endpointPath(), $payload));
                },
                $requestId
            );
        } catch (\Throwable $e) {
            $durationMs = (microtime(true) - $streamStart) * 1000;
            $this->emit(Observation::error($requestId, $answeredBy, $streamModel, $durationMs, $e));
            throw $e;
        }

        // Whoever answered parses the stream: with a chain configured, the provider that produced the bytes is not
        // necessarily the one that was requested.
        $providerInstance = $this->providers->get($answeredBy);

        $chunks = [];
        $index = 0;
        $finished = false;
        // One accumulator per stream, never held on the provider instance: see StreamAccumulator's docblock.
        $toolCalls = new \MacroLLM\Message\StreamAccumulator();
        // One accumulator per stream, same reasoning as the one above (T7b).
        $providerStateAcc = new \MacroLLM\Message\ProviderStateAccumulator();
        // Usage arrives on whichever event a provider attaches it to: OpenAI-compatible puts the whole thing on
        // one final chunk, Anthropic splits input (message_start) from output (message_delta). Each non-zero side
        // is kept independently so a later partial event never erases an earlier one.
        $usagePromptTokens = 0;
        $usageCompletionTokens = 0;
        $usageCachedPromptTokens = 0;
        $usageCacheWritePromptTokens = 0;
        $usageCacheWrite5mTokens = 0;
        $usageCacheWrite1hTokens = 0;
        $sawUsage = false;
        $breakdownReported = true;
        $usageTotalTokens = 0;
        $reasoning = '';

        // Parse SSE events incrementally as they arrive. Every event this codebase sees carries exactly one
        // `data: ` line, but an event is still split into lines here (not assumed single-line) so a provider's
        // own blank-line framing never has to match this loop's expectations.
        // `[DONE]` ends the read. The finish event does NOT: OpenAI-compatible servers (Ollama, seen live) send the
        // usage on a separate event after finish_reason, and stopping at finish would drop it.
        $done = false;
        foreach ($events as $event) {
            if ($done) {
                break;
            }

            foreach (explode("\n", $event) as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, 'data: ')) {
                $data = substr($line, 6);

                if ($data === '[DONE]') {
                    $finished = true;
                    $done = true;
                    break;
                }

                // Pass the full SSE line (including "data: " prefix) to parseStreamEvent,
                // which expects the raw event string and strips the prefix itself.
                $chunk = $providerInstance->parseStreamEvent($line, $index);
                foreach ($chunk?->toolCallDeltas ?? [] as $tc) {
                    $toolCalls->fragment($tc->index, $tc->id, $tc->name, $tc->argumentsDelta);
                }
                if ($chunk?->providerStateFragment !== null) {
                    $f = $chunk->providerStateFragment;
                    if (isset($f['anthropicStart'])) {
                        $providerStateAcc->anthropicStart($f['anthropicStart']['index'], $f['anthropicStart']['block']);
                    }
                    if (isset($f['anthropicThinkingDelta'])) {
                        $providerStateAcc->anthropicThinkingDelta($f['anthropicThinkingDelta']['index'], $f['anthropicThinkingDelta']['text']);
                    }
                    if (isset($f['anthropicSignatureDelta'])) {
                        $providerStateAcc->anthropicSignatureDelta($f['anthropicSignatureDelta']['index'], $f['anthropicSignatureDelta']['signature']);
                    }
                    if (isset($f['geminiFunctionCallSignature'])) {
                        $providerStateAcc->geminiFunctionCallSignature($f['geminiFunctionCallSignature']['index'], $f['geminiFunctionCallSignature']['signature']);
                    }
                    if (isset($f['geminiTextSignature'])) {
                        $providerStateAcc->geminiTextSignature($f['geminiTextSignature']);
                    }
                }
                if ($chunk?->usage !== null) {
                    $sawUsage = true;
                    $breakdownReported = $breakdownReported && $chunk->usage->breakdownReported;
                    $usageTotalTokens = max($usageTotalTokens, $chunk->usage->totalTokens);
                    if ($chunk->usage->promptTokens !== 0) {
                        $usagePromptTokens = $chunk->usage->promptTokens;
                    }
                    if ($chunk->usage->completionTokens !== 0) {
                        $usageCompletionTokens = $chunk->usage->completionTokens;
                    }
                    if ($chunk->usage->cachedPromptTokens !== 0) {
                        $usageCachedPromptTokens = $chunk->usage->cachedPromptTokens;
                    }
                    if ($chunk->usage->cacheWritePromptTokens !== 0) {
                        $usageCacheWritePromptTokens = $chunk->usage->cacheWritePromptTokens;
                    }
                    if ($chunk->usage->cacheWrite5mTokens !== 0) {
                        $usageCacheWrite5mTokens = $chunk->usage->cacheWrite5mTokens;
                    }
                    if ($chunk->usage->cacheWrite1hTokens !== 0) {
                        $usageCacheWrite1hTokens = $chunk->usage->cacheWrite1hTokens;
                    }
                }
                if ($chunk !== null) {
                    // Once finish_reason has already arrived, a provider may still send one more line carrying
                    // only usage (e.g. Ollama's trailing OpenAI-style chunk with empty `choices`): its usage was
                    // captured above, but it must not emit more text or toggle finish state a second time.
                    if ($finished) {
                        continue;
                    }
                    $reasoning .= $chunk->reasoningDelta;
                    if ($chunk->finished) {
                        // Accumulate the delta from the finish chunk before stopping.
                        // Some providers (e.g. Ollama) include the final content delta
                        // in the same chunk that signals finish_reason — discarding it
                        // would result in an empty or truncated final response.
                        if ($chunk->delta !== '') {
                            $chunks[] = $chunk;
                        }
                        $finished = true;
                        continue;
                    }
                    $chunks[] = $chunk;
                    yield $chunk;
                    $index++;
                }
            }
            if ($finished) {
                break;
            }
            }
        }

        if ($finished) {
            $fullContent = implode('', array_map(fn($c) => $c->delta, $chunks));

            // T3: reassemble citations from text-block-start markers and citations_delta fragments carried by
            // $chunks, in arrival order. A block's [start,end) in $fullContent is the running length before its
            // first chunk and after its last chunk; a citation attached to a block not seen at all (defensive)
            // falls back to [0, $fullContent length).
            $blockStartOffsets = [];
            $blockEndOffsets = [];
            $citationFragments = [];
            $runningLen = 0;
            foreach ($chunks as $c) {
                if ($c->textBlockIndex !== null && !isset($blockStartOffsets[$c->textBlockIndex])) {
                    $blockStartOffsets[$c->textBlockIndex] = $runningLen;
                }
                $runningLen += strlen($c->delta);
                if ($c->textBlockIndex !== null) {
                    $blockEndOffsets[$c->textBlockIndex] = $runningLen;
                }
                if ($c->citationFragment !== null) {
                    $citationFragments[] = $c->citationFragment;
                }
            }
            $citations = array_map(
                fn(array $f) => \MacroLLM\Message\Citation::fromAnthropic(
                    $f['citation'],
                    $blockStartOffsets[$f['blockIndex']] ?? 0,
                    $blockEndOffsets[$f['blockIndex']] ?? $runningLen,
                ),
                $citationFragments,
            );
            // Parenthesised on purpose: `new X(...)->m()` without them is PHP 8.4+ syntax, and composer.json promises
            // ^8.1. Without the parentheses this file does not even parse on 8.1-8.3.
            $finalResponse = (new InternalResponse(
                content: $fullContent !== '' ? $fullContent : null,
                finishReason: $toolCalls->hasToolCalls() ? FinishReason::ToolCalls : FinishReason::Stop,
                toolCalls: $toolCalls->toolCalls(),
                usage: $sawUsage
                    ? new Usage(
                        promptTokens: $usagePromptTokens,
                        completionTokens: $usageCompletionTokens,
                        // A provider that reports only total_tokens keeps it (prompt + completion would be 0).
                        totalTokens: max($usagePromptTokens + $usageCompletionTokens, $usageTotalTokens),
                        cachedPromptTokens: $usageCachedPromptTokens,
                        cacheWritePromptTokens: $usageCacheWritePromptTokens,
                        cacheWrite5mTokens: $usageCacheWrite5mTokens,
                        cacheWrite1hTokens: $usageCacheWrite1hTokens,
                        breakdownReported: $breakdownReported,
                    )
                    : new Usage(reported: false, breakdownReported: false),
                reasoning: $reasoning !== '' ? $reasoning : null,
                providerState: $providerStateAcc->toProviderState(),
                citations: $citations,
            ))->withProviderName($answeredBy);
            $cost = $this->costCalculator->forResponse($answeredBy, $streamModel, $finalResponse->usage);
            $finalResponse = $finalResponse->withCost($cost);
            $durationMs = (microtime(true) - $streamStart) * 1000;
            $this->emit(Observation::response($requestId, $answeredBy, $streamModel, $durationMs, $finalResponse->usage, $finalResponse->finishReason->value, ['cost' => $cost]));
            yield new StreamChunk(delta: '', index: $index, finished: true, response: $finalResponse);
            return;
        }

        $interrupted = new StreamInterruptedException($chunks);
        $durationMs = (microtime(true) - $streamStart) * 1000;
        $this->emit(Observation::error($requestId, $answeredBy, $streamModel, $durationMs, $interrupted));
        throw $interrupted;
    }

    public function providers(): ProviderRegistry
    {
        return $this->providers;
    }

    public function tools(): ToolRegistry
    {
        return $this->tools;
    }

    public function skills(): SkillRegistry
    {
        return $this->skills;
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function agent(AgentConfig $config): Agent
    {
        return new Agent($this, $config, $this->observer);
    }

    public function orchestrator(): Orchestrator
    {
        return new Orchestrator();
    }

    /**
     * Generate vector embeddings for one or more inputs.
     * The provider must implement EmbeddingProviderInterface.
     *
     * @throws \RuntimeException if the provider does not support embeddings
     */
    public function embed(
        \MacroLLM\Message\EmbeddingRequest $request,
        ?string $provider = null,
    ): \MacroLLM\Message\EmbeddingResponse {
        $name     = $provider ?? $this->config->defaultProvider() ?? throw new UnsupportedCapabilityException('No provider configured.');
        $instance = $this->providers->get($name);

        if (!$instance instanceof \MacroLLM\Contract\EmbeddingProviderInterface) {
            throw new UnsupportedCapabilityException("Provider '{$name}' does not support embeddings. Use a provider that implements EmbeddingProviderInterface.");
        }

        return $this->observeCapability(
            'embed',
            $name,
            $request->model ?? $this->config->provider($name)?->defaultModel,
            fn (): \MacroLLM\Message\EmbeddingResponse => $instance->embed($request),
            fn (\MacroLLM\Message\EmbeddingResponse $response): Usage => $response->usage,
        );
    }

    /**
     * Generate an image from a text prompt.
     * The provider must implement ImageProviderInterface.
     *
     * @throws \RuntimeException if the provider does not support image generation
     */
    public function image(
        \MacroLLM\Message\ImageRequest $request,
        ?string $provider = null,
    ): \MacroLLM\Message\ImageResponse {
        $name     = $provider ?? $this->config->defaultProvider() ?? throw new UnsupportedCapabilityException('No provider configured.');
        $instance = $this->providers->get($name);

        if (!$instance instanceof \MacroLLM\Contract\ImageProviderInterface) {
            throw new UnsupportedCapabilityException("Provider '{$name}' does not support image generation. Use a provider that implements ImageProviderInterface.");
        }

        return $this->observeCapability(
            'image',
            $name,
            $request->model ?? $this->config->provider($name)?->defaultModel,
            fn (): \MacroLLM\Message\ImageResponse => $instance->generate($request),
        );
    }

    /**
     * Synthesize speech from text (TTS).
     * The provider must implement AudioProviderInterface.
     */
    public function audio(
        \MacroLLM\Message\AudioRequest $request,
        ?string $provider = null,
    ): \MacroLLM\Message\AudioResponse {
        $name     = $provider ?? $this->config->defaultProvider() ?? throw new UnsupportedCapabilityException('No provider configured.');
        $instance = $this->providers->get($name);

        if (!$instance instanceof \MacroLLM\Contract\AudioProviderInterface) {
            throw new UnsupportedCapabilityException("Provider '{$name}' does not support audio synthesis. Use a provider that implements AudioProviderInterface.");
        }

        return $this->observeCapability(
            'audio',
            $name,
            $request->model ?? $this->config->provider($name)?->defaultModel,
            fn (): \MacroLLM\Message\AudioResponse => $instance->synthesize($request),
        );
    }

    /**
     * Transcribe audio to text (STT).
     * The provider must implement AudioProviderInterface.
     */
    public function transcribe(
        \MacroLLM\Message\TranscriptionRequest $request,
        ?string $provider = null,
    ): \MacroLLM\Message\TranscriptionResponse {
        $name     = $provider ?? $this->config->defaultProvider() ?? throw new UnsupportedCapabilityException('No provider configured.');
        $instance = $this->providers->get($name);

        if (!$instance instanceof \MacroLLM\Contract\AudioProviderInterface) {
            throw new UnsupportedCapabilityException("Provider '{$name}' does not support transcription. Use a provider that implements AudioProviderInterface.");
        }

        return $this->observeCapability(
            'transcribe',
            $name,
            $request->model ?? $this->config->provider($name)?->defaultModel,
            fn (): \MacroLLM\Message\TranscriptionResponse => $instance->transcribe($request),
        );
    }

    /**
     * Translate audio to text in another language.
     * The provider must implement TranslationProviderInterface.
     */
    public function translate(
        \MacroLLM\Message\TranslationRequest $request,
        ?string $provider = null,
    ): \MacroLLM\Message\TranscriptionResponse {
        $name     = $provider ?? $this->config->defaultProvider() ?? throw new UnsupportedCapabilityException('No provider configured.');
        $instance = $this->providers->get($name);

        if (!$instance instanceof \MacroLLM\Contract\TranslationProviderInterface) {
            throw new UnsupportedCapabilityException("Provider '{$name}' does not support translation. Use a provider that implements TranslationProviderInterface.");
        }

        return $this->observeCapability(
            'translate',
            $name,
            $request->model ?? $this->config->provider($name)?->defaultModel,
            fn (): \MacroLLM\Message\TranscriptionResponse => $instance->translate($request),
        );
    }

    /**
     * Rerank a list of documents by relevance to a query.
     * The provider must implement RerankingProviderInterface.
     */
    public function rerank(
        \MacroLLM\Message\RerankingRequest $request,
        ?string $provider = null,
    ): \MacroLLM\Message\RerankingResponse {
        $name     = $provider ?? $this->config->defaultProvider() ?? throw new UnsupportedCapabilityException('No provider configured.');
        $instance = $this->providers->get($name);

        if (!$instance instanceof \MacroLLM\Contract\RerankingProviderInterface) {
            throw new UnsupportedCapabilityException("Provider '{$name}' does not support reranking. Use a provider that implements RerankingProviderInterface.");
        }

        return $this->observeCapability(
            'rerank',
            $name,
            $request->model ?? $this->config->provider($name)?->defaultModel,
            fn (): \MacroLLM\Message\RerankingResponse => $instance->rerank($request),
        );
    }

    /**
     * Ask a decision-capable model named questions about a state.
     * The provider must implement DecisionProviderInterface.
     */
    public function decide(
        \MacroLLM\Decision\DecisionRequest $request,
        ?string $provider = null,
    ): \MacroLLM\Decision\DecisionResponse {
        $name     = $provider ?? $this->config->defaultProvider() ?? throw new UnsupportedCapabilityException('No provider configured.');
        $instance = $this->providers->get($name);

        if (!$instance instanceof \MacroLLM\Contract\DecisionProviderInterface) {
            throw new UnsupportedCapabilityException("Provider '{$name}' does not support decisions. Use a provider that implements DecisionProviderInterface.");
        }

        return $this->observeCapability(
            'decide',
            $name,
            $this->config->provider($name)?->defaultModel,
            fn (): \MacroLLM\Decision\DecisionResponse => $instance->decide($request),
            fn (\MacroLLM\Decision\DecisionResponse $response): Usage => new Usage(promptTokens: $response->inputTokens),
        );
    }

    /**
     * Submits one batch (S5/L5): up to 50% cheaper, results within a provider-defined window.
     * The provider must implement BatchProviderInterface.
     *
     * @param array<string, InternalRequest> $requestsByCustomId
     */
    public function batchSubmit(array $requestsByCustomId, ?string $provider = null): \MacroLLM\Batch\BatchJob
    {
        $name = $provider ?? $this->config->defaultProvider() ?? throw new UnsupportedCapabilityException('No provider configured.');
        $instance = $this->providers->get($name);

        if (!$instance instanceof \MacroLLM\Contract\BatchProviderInterface) {
            throw new UnsupportedCapabilityException("Provider '{$name}' does not support batch submission. Use a provider that implements BatchProviderInterface.");
        }

        return $this->observeCapability(
            'batch',
            $name,
            $this->config->provider($name)?->defaultModel,
            fn (): \MacroLLM\Batch\BatchJob => $instance->submitBatch($requestsByCustomId),
        );
    }

    /** Polls a batch's status. `$provider` defaults to the job's own provider when a BatchJob is passed. */
    public function batchStatus(\MacroLLM\Batch\BatchJob|string $id, ?string $provider = null): \MacroLLM\Batch\BatchJob
    {
        $jobId = $id instanceof \MacroLLM\Batch\BatchJob ? $id->id : $id;
        $name = $provider ?? ($id instanceof \MacroLLM\Batch\BatchJob ? $id->provider : null)
            ?? $this->config->defaultProvider() ?? throw new UnsupportedCapabilityException('No provider configured.');
        $instance = $this->providers->get($name);

        if (!$instance instanceof \MacroLLM\Contract\BatchProviderInterface) {
            throw new UnsupportedCapabilityException("Provider '{$name}' does not support batch status. Use a provider that implements BatchProviderInterface.");
        }

        return $this->observeCapability(
            'batch',
            $name,
            $this->config->provider($name)?->defaultModel,
            fn (): \MacroLLM\Batch\BatchJob => $instance->fetchBatchStatus($jobId),
        );
    }

    /** Cancels a batch. `$provider` defaults to the job's own provider when a BatchJob is passed. */
    public function batchCancel(\MacroLLM\Batch\BatchJob|string $id, ?string $provider = null): \MacroLLM\Batch\BatchJob
    {
        $jobId = $id instanceof \MacroLLM\Batch\BatchJob ? $id->id : $id;
        $name = $provider ?? ($id instanceof \MacroLLM\Batch\BatchJob ? $id->provider : null)
            ?? $this->config->defaultProvider() ?? throw new UnsupportedCapabilityException('No provider configured.');
        $instance = $this->providers->get($name);

        if (!$instance instanceof \MacroLLM\Contract\BatchProviderInterface) {
            throw new UnsupportedCapabilityException("Provider '{$name}' does not support batch cancel. Use a provider that implements BatchProviderInterface.");
        }

        return $this->observeCapability(
            'batch',
            $name,
            $this->config->provider($name)?->defaultModel,
            fn (): \MacroLLM\Batch\BatchJob => $instance->cancelBatch($jobId),
        );
    }

    /**
     * Lazily iterates a batch's results, matched by custom id, pricing each successful response at 50% of
     * standard cost (S5/L5, stacks with caching) using the model the PROVIDER reports for that result line
     * (not the job's, since OpenAI's output lines carry it per-line and Anthropic's succeeded messages do too).
     *
     * @return iterable<\MacroLLM\Batch\BatchResult>
     */
    public function batchResults(\MacroLLM\Batch\BatchJob $job): iterable
    {
        $instance = $this->providers->get($job->provider);

        if (!$instance instanceof \MacroLLM\Contract\BatchProviderInterface) {
            throw new UnsupportedCapabilityException("Provider '{$job->provider}' does not support batch results. Use a provider that implements BatchProviderInterface.");
        }

        $requestId = self::newRequestId();
        $context = ['capability' => 'batch'];
        $this->emit(Observation::request($requestId, $job->provider, $job->model, $context));
        $start = microtime(true);

        try {
            foreach ($instance->fetchBatchResults($job) as $result) {
                if ($result->response !== null) {
                    $cost = $this->costCalculator->forResponse($job->provider, $result->model ?? $job->model, $result->response->usage, batch: true);
                    $result = $result->withResponse($result->response->withCost($cost));
                }
                yield $result;
            }
            $durationMs = (microtime(true) - $start) * 1000;
            $this->emit(Observation::response($requestId, $job->provider, $job->model, $durationMs, context: $context));
        } catch (\Throwable $e) {
            $durationMs = (microtime(true) - $start) * 1000;
            $this->emit(Observation::error($requestId, $job->provider, $job->model, $durationMs, $e, context: $context));
            throw $e;
        }
    }

    /**
     * Exact (or provider-estimated) token counting (S6/L5). Uses the provider's own counting wire route
     * when it implements {@see \MacroLLM\Contract\TokenCountingProviderInterface}; otherwise falls back to
     * the local byte-based estimate ({@see \MacroLLM\Context\EstimatingTokenCounter}) with
     * `source: 'local-estimate'`. Never throws for a provider that simply has no counting endpoint.
     */
    /**
     * The provider-level fields chat() adds to the body after toPayload() (reasoning_effort, extra_body), computed
     * the same way so a token count is of the request really sent. Conflicts throw exactly as in chat().
     *
     * @return array<string, mixed>
     */
    private function providerFieldsFor(string $name, ProviderInterface $instance, InternalRequest $request): array
    {
        $base = $instance->toPayload($request);

        return array_diff_key(
            self::withProviderFields($name, $base, $this->config->mergedWith($request->configOverride)),
            $base,
        );
    }

    public function countTokens(InternalRequest $request, ?string $provider = null): \MacroLLM\Context\TokenCount
    {
        $name = $this->resolveProviderName($provider, $request);
        $instance = $this->providers->get($name);
        $model = $this->config->provider($name)?->defaultModel;

        return $this->observeCapability(
            'count_tokens',
            $name,
            $model,
            fn (): \MacroLLM\Context\TokenCount => $instance instanceof \MacroLLM\Contract\TokenCountingProviderInterface
                ? $instance->countTokens($request, $this->providerFieldsFor($name, $instance, $request))
                : new \MacroLLM\Context\TokenCount(
                    inputTokens: (new \MacroLLM\Context\EstimatingTokenCounter())->count($request->messages),
                    source: 'local-estimate',
                    provider: $name,
                    model: $model,
                ),
        );
    }

    /**
     * Returns the list of available models for the given provider.
     * Falls back to global default provider when $provider is null.
     * Returns an empty array if no provider is available.
     *
     * @return string[]
     */
    public function models(?string $provider = null): array
    {
        try {
            $providerName = $provider ?? $this->config->defaultProvider();
            if ($providerName === null) {
                return [];
            }
            return $this->providers->get($providerName)->getModels();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Register a single PendingRequest macro for a provider name.
     * Called from MacroLLMServiceProvider (Laravel only).
     */
    public function registerMacro(string $providerName): void
    {
        if (!class_exists(\Illuminate\Http\Client\PendingRequest::class)) {
            return;
        }

        $macroLLM = $this;

        \Illuminate\Http\Client\PendingRequest::macro($providerName, function (InternalRequest $request) use ($providerName, $macroLLM): InternalResponse {
            return $macroLLM->chat($request, $providerName);
        });
    }

    /**
     * Run one HTTP attempt for an already-resolved provider and attribute any transport failure to it.
     *
     * `HttpClient` is provider-agnostic: it is handed a base URL and never learns which provider it is
     * serving, so it cannot name the provider that failed (HC-11). This is the layer that resolved the
     * provider, so this is the layer that attaches the identity — which is what a caller needs to report
     * the failure accurately, and what a failover policy needs in order to decide what to try next.
     *
     * @template T
     * @param callable(): T $attempt
     * @return T
     */
    private function send(string $providerName, callable $attempt): mixed
    {
        try {
            return $attempt();
        } catch (ProviderRequestException $e) {
            throw $e->forProvider($providerName);
        }
    }

    /**
     * Runs one attempt, handing over to the next provider in the chain when the failure is one another provider
     * might survive.
     *
     * The rules, in the order they are applied:
     *  1. **No chain configured → the failure is thrown unchanged.** A caller who configured one provider sees
     *     exactly what they saw before failover existed.
     *  2. **A failure the next provider would repeat → thrown immediately.** Hopping on a 401 would spend the next
     *     provider's key to learn nothing (see {@see FailoverPolicy}).
     *  3. **A failure another provider might survive → recorded, and the next provider is tried.**
     *  4. **Nothing left → {@see ProviderFailoverException} carrying every cause**, because "the first was rate
     *     limited and the second was down" is the diagnostic a chain exists to produce.
     *
     * @template T
     * @param  list<string>                                     $chain
     * @param  callable(string, ProviderInterface, Config): T   $attempt
     * @return T
     */
    /**
     * Adds the provider's own body fields — `reasoning_effort` and `extra_body` — to a built payload.
     *
     * Read from the MERGED config, so a per-request override of this provider wins, and looked up by the provider
     * actually being attempted, so a fallback never inherits the primary's fields. A field the package already built
     * is never replaced: that is a configuration error, raised before anything is sent.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function withProviderFields(string $name, array $payload, Config $config): array
    {
        $provider = $config->provider($name);

        if ($provider === null) {
            return $payload;
        }

        $fields = $provider->extraBody;

        // The request's own GenerationOptions::$reasoningEffort already put `reasoning_effort` on the payload:
        // the request wins over the provider default, so the provider's value is simply skipped rather than
        // treated as a conflict.
        if ($provider->reasoningEffort !== null && !array_key_exists('reasoning_effort', $payload)) {
            if (array_key_exists('reasoning_effort', $fields)) {
                throw new ExtraBodyConflictException($name, 'reasoning_effort');
            }

            $fields['reasoning_effort'] = $provider->reasoningEffort;
        }

        foreach ($fields as $field => $value) {
            if (array_key_exists($field, $payload)) {
                throw new ExtraBodyConflictException($name, (string) $field);
            }

            $payload[$field] = $value;
        }

        return $payload;
    }

    private function throughChain(array $chain, InternalRequest $request, callable $attempt, ?string $requestId = null): mixed
    {
        $mergedConfig = $this->config->mergedWith($request->configOverride);
        $causes = [];
        $previous = null;

        foreach ($chain as $name) {
            try {
                $instance = $this->providers->get($name);

                // Validated per provider, before the attempt: a missing key is a configuration error, and no
                // number of hops fixes it.
                $instance->headers();

                if ($previous !== null && $requestId !== null) {
                    $this->emit(Observation::failover($requestId, $previous['name'], $name, $previous['reason']));
                }

                return $attempt($name, $instance, $mergedConfig);
            } catch (MacroLLMException | \RuntimeException $e) {
                if (count($chain) === 1 || !FailoverPolicy::isFailoverable($e)) {
                    throw $e;
                }

                $causes[$name] = $e;
                $previous = ['name' => $name, 'reason' => FailoverPolicy::reason($e)];
            }
        }

        throw ProviderFailoverException::exhausted($chain, $causes);
    }

    /**
     * The providers to try, in order, for a request: the primary followed by its configured fallbacks.
     *
     * @return list<string>
     */
    private function providerChain(string $primary): array
    {
        $configured = $this->config->provider($primary)?->fallback ?? [];

        // A chain naming its own primary twice would retry the same provider, which is what `retries` is for. And a
        // name that is not registered is dropped rather than attempted: a typo in a fallback list must not turn a
        // working primary into a failure.
        $chain = array_values(array_unique([$primary, ...$configured]));

        return array_values(array_filter($chain, fn (string $name): bool => $this->providers->has($name)));
    }

    /**
     * The chain for a streaming request: only providers that can actually stream it.
     *
     * @return list<string>
     */
    private function streamingChain(string $primary): array
    {
        return array_values(array_filter(
            $this->providerChain($primary),
            fn (string $name): bool => $this->providers->get($name)->supportsStreaming(),
        ));
    }

    /**
     * Resolve which provider to use for a request.
     */
    private function resolveProviderName(?string $explicit, InternalRequest $request): string
    {
        if ($explicit !== null) {
            return $explicit;
        }

        if ($request->configOverride !== null) {
            $override = $request->configOverride->defaultProvider();
            if ($override !== null) {
                return $override;
            }
        }

        $default = $this->config->defaultProvider();
        if ($default !== null) {
            return $default;
        }

        // Fallback to first registered provider
        $all = $this->providers->all();
        if (count($all) > 0) {
            return array_key_first($all);
        }

        throw new UnsupportedCapabilityException('No provider available. Register at least one provider or set a default.');
    }

    /**
     * Extract provider names from Config by checking all known providers.
     *
     * @return string[]
     */
    private static function extractProviderNames(Config $config): array
    {
        $names = [];
        foreach (ProviderFactory::supportedProviders() as $name) {
            if ($config->provider($name) !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
