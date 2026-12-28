<?php

declare(strict_types=1);

namespace MacroLLM\Batch;

/**
 * A submitted batch job, as reported by the provider (S5/L5).
 */
final readonly class BatchJob
{
    /**
     * @param array<string, int> $requestCounts provider-specific per-status counts, kept as reported.
     * @param array<string, mixed> $raw the provider's full decoded response, used to carry provider-specific
     *                                  fields onward (e.g. OpenAI's output_file_id/error_file_id) without MacroLLM
     *                                  having to model every one of them.
     */
    public function __construct(
        public string $id,
        public string $provider,
        public ?string $model,
        public BatchStatus $status,
        public string $rawStatus,
        public array $requestCounts = [],
        public ?\DateTimeImmutable $createdAt = null,
        public ?\DateTimeImmutable $expiresAt = null,
        public array $raw = [],
    ) {}
}
