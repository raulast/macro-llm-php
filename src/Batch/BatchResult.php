<?php

declare(strict_types=1);

namespace MacroLLM\Batch;

use MacroLLM\Message\InternalResponse;

/**
 * One line of a batch's results, matched by `customId` (S5/L5: results arrive in any order).
 */
final readonly class BatchResult
{
    /** @param array<string, mixed> $raw the provider's decoded result line, unmodified. */
    public function __construct(
        public string $customId,
        public ?InternalResponse $response = null,
        public ?string $model = null,
        public ?string $errorType = null,
        public ?string $errorMessage = null,
        public array $raw = [],
    ) {}

    public function withResponse(InternalResponse $response): self
    {
        return new self($this->customId, $response, $this->model, $this->errorType, $this->errorMessage, $this->raw);
    }

    public function isSuccess(): bool
    {
        return $this->response !== null;
    }
}
