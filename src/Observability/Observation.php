<?php

declare(strict_types=1);

namespace MacroLLM\Observability;

use MacroLLM\Message\Usage;

/**
 * One event observed during a call. All fields are optional except `type` and `requestId`;
 * which ones are populated depends on `type` (see references/observability.md for the table).
 */
final readonly class Observation
{
    public function __construct(
        public ObservationType $type,
        public string $requestId,
        public ?string $provider = null,
        public ?string $model = null,
        public ?float $durationMs = null,
        public ?Usage $usage = null,
        public ?string $finishReason = null,
        public ?string $toolName = null,
        public ?string $outcome = null,
        public ?int $attempt = null,
        public ?\Throwable $error = null,
        public ?string $fromProvider = null,
        public ?string $toProvider = null,
        public ?string $reason = null,
        /** @var array<string, mixed> */
        public array $context = [],
    ) {}

    public static function request(string $requestId, string $provider, ?string $model, array $context = []): self
    {
        return new self(type: ObservationType::Request, requestId: $requestId, provider: $provider, model: $model, context: $context);
    }

    public static function response(
        string $requestId,
        string $provider,
        ?string $model,
        float $durationMs,
        ?Usage $usage = null,
        ?string $finishReason = null,
        array $context = [],
    ): self {
        return new self(
            type: ObservationType::Response,
            requestId: $requestId,
            provider: $provider,
            model: $model,
            durationMs: $durationMs,
            usage: $usage,
            finishReason: $finishReason,
            context: $context,
        );
    }

    public static function error(
        string $requestId,
        string $provider,
        ?string $model,
        float $durationMs,
        \Throwable $error,
        array $context = [],
    ): self {
        return new self(
            type: ObservationType::Error,
            requestId: $requestId,
            provider: $provider,
            model: $model,
            durationMs: $durationMs,
            error: $error,
            context: $context,
        );
    }

    public static function retry(
        string $requestId,
        string $provider,
        int $attempt,
        string $reason,
        float $delayMs,
        array $context = [],
    ): self {
        return new self(
            type: ObservationType::Retry,
            requestId: $requestId,
            provider: $provider,
            attempt: $attempt,
            reason: $reason,
            durationMs: $delayMs,
            context: $context,
        );
    }

    public static function failover(string $requestId, string $fromProvider, string $toProvider, string $reason, array $context = []): self
    {
        return new self(
            type: ObservationType::Failover,
            requestId: $requestId,
            fromProvider: $fromProvider,
            toProvider: $toProvider,
            reason: $reason,
            context: $context,
        );
    }

    public static function toolCall(string $requestId, string $toolName, float $durationMs, string $outcome, array $context = []): self
    {
        return new self(
            type: ObservationType::ToolCall,
            requestId: $requestId,
            toolName: $toolName,
            durationMs: $durationMs,
            outcome: $outcome,
            context: $context,
        );
    }
}
