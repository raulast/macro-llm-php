<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

use MacroLLM\Guardrail\GuardrailStage;

final class GuardrailTrippedException extends MacroLLMException
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public readonly string $guardrailName,
        public readonly GuardrailStage $stage,
        public readonly string $reason,
        public readonly array $metadata = [],
    ) {
        parent::__construct(
            sprintf('Guardrail "%s" tripped on %s: %s', $guardrailName, $stage->value, $reason),
        );
    }
}
