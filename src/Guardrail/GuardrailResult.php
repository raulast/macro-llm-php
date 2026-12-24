<?php

declare(strict_types=1);

namespace MacroLLM\Guardrail;

/** What a guardrail decided: pass, or trip with a reason and optional metadata. */
final class GuardrailResult
{
    /** @param array<string, mixed> $metadata */
    private function __construct(
        public readonly bool $tripped,
        public readonly ?string $reason = null,
        public readonly array $metadata = [],
    ) {}

    public static function pass(): self
    {
        return new self(tripped: false);
    }

    /** @param array<string, mixed> $metadata */
    public static function trip(string $reason, array $metadata = []): self
    {
        return new self(tripped: true, reason: $reason, metadata: $metadata);
    }
}
