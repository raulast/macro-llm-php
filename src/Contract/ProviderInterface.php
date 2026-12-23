<?php

declare(strict_types=1);

namespace MacroLLM\Contract;

use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\InternalResponse;
use MacroLLM\Message\StreamChunk;

interface ProviderInterface
{
    public function name(): string;

    /** Provider-specific base URL. */
    public function baseUrl(): string;

    /** Normalize InternalRequest → provider payload array. */
    public function toPayload(InternalRequest $request): array;

    /** Normalize provider response array → InternalResponse. */
    public function toResponse(array $providerResponse): InternalResponse;

    /**
     * Parse one raw SSE data line into a StreamChunk, or null to skip.
     *
     * A chunk carrying a tool-call fragment sets `StreamChunk::$toolCallDeltas`; the caller assembles fragments
     * across events, so this method stays stateless per call and providers stay safe to reuse across
     * concurrent streams.
     */
    public function parseStreamEvent(string $rawEvent, int $index): ?StreamChunk;

    public function supportsStreaming(): bool;

    /** Auth + provider-specific headers applied to the HTTP request. */
    public function headers(): array;

    /** Endpoint path appended to baseUrl() for API requests. */
    public function endpointPath(): string;

    /**
     * Returns a list of model identifiers available from this provider.
     *
     * Providers with a /models discovery endpoint make an HTTP GET request
     * to retrieve the live catalog. Providers without a discovery endpoint
     * (or whose catalog is dynamic/user-defined) return an empty array.
     *
     * May make HTTP requests. Returns [] on any failure.
     *
     * @return string[]
     */
    public function getModels(): array;
}
