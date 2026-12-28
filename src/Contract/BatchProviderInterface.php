<?php

declare(strict_types=1);

namespace MacroLLM\Contract;

use MacroLLM\Batch\BatchJob;
use MacroLLM\Batch\BatchResult;
use MacroLLM\Message\InternalRequest;

/**
 * Batch API (S5/L5): asynchronous, 50% cheaper, results within a provider-defined window.
 */
interface BatchProviderInterface
{
    public function name(): string;

    /**
     * Validates and submits one batch. Each request is built through the provider's own `toPayload()`,
     * so every option this provider supports in `chat()` maps identically here; unsupported combinations
     * (e.g. a feature `chat()` would reject) fail the same way, before anything is sent.
     *
     * @param array<string, InternalRequest> $requestsByCustomId
     */
    public function submitBatch(array $requestsByCustomId): BatchJob;

    public function fetchBatchStatus(string $id): BatchJob;

    public function cancelBatch(string $id): BatchJob;

    /** @return iterable<BatchResult> lazy over the provider's results, in whatever order it returns them. */
    public function fetchBatchResults(BatchJob $job): iterable;
}
