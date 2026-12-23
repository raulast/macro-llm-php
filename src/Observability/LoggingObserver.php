<?php

declare(strict_types=1);

namespace MacroLLM\Observability;

use Psr\Log\LoggerInterface;

/**
 * Adapts observations to PSR-3 log calls. Default levels: Request/Response/ToolCall → info,
 * Retry/Failover → warning, Error → error. Pass `$level` to use one level for every type.
 */
final class LoggingObserver implements ObserverInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?string $level = null,
    ) {
    }

    public function observe(Observation $observation): void
    {
        $level = $this->level ?? match ($observation->type) {
            ObservationType::Retry, ObservationType::Failover => 'warning',
            ObservationType::Error => 'error',
            default => 'info',
        };

        $this->logger->log($level, $this->message($observation), [
            'requestId' => $observation->requestId,
            'provider' => $observation->provider,
            'model' => $observation->model,
            'durationMs' => $observation->durationMs,
            'context' => $observation->context,
        ]);
    }

    private function message(Observation $observation): string
    {
        return match ($observation->type) {
            ObservationType::Request => "macro-llm: request to {$observation->provider}",
            ObservationType::Response => "macro-llm: response from {$observation->provider}",
            ObservationType::ToolCall => "macro-llm: tool '{$observation->toolName}' ({$observation->outcome})",
            ObservationType::Error => 'macro-llm: error — ' . ($observation->error?->getMessage() ?? 'unknown'),
            ObservationType::Retry => "macro-llm: retry attempt {$observation->attempt} on {$observation->provider} ({$observation->reason})",
            ObservationType::Failover => "macro-llm: failover from {$observation->fromProvider} to {$observation->toProvider} ({$observation->reason})",
        };
    }
}
