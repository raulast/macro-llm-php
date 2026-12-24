<?php

declare(strict_types=1);

namespace MacroLLM\Guardrail;

use Closure;

/** Wraps an arbitrary `Closure(GuardrailInput): GuardrailResult` as a guardrail. */
final class CallbackGuardrail implements GuardrailInterface
{
    /** @param Closure(GuardrailInput): GuardrailResult $callback */
    public function __construct(
        private readonly string $guardrailName,
        private readonly Closure $callback,
    ) {}

    public function name(): string
    {
        return $this->guardrailName;
    }

    public function check(GuardrailInput $input): GuardrailResult
    {
        return ($this->callback)($input);
    }
}
