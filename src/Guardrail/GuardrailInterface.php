<?php

declare(strict_types=1);

namespace MacroLLM\Guardrail;

/**
 * A validation that can cut a run short. An exception thrown from {@see self::check()} is not a trip: it
 * propagates to the caller unchanged, while a trip is reported as a {@see GuardrailResult} and turned into a
 * {@see \MacroLLM\Exception\GuardrailTrippedException} by the agent.
 */
interface GuardrailInterface
{
    public function name(): string;

    public function check(GuardrailInput $input): GuardrailResult;
}
