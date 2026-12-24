<?php

declare(strict_types=1);

namespace MacroLLM\Guardrail;

/** When a guardrail runs: Input before the first model call of a run, Output on the final response. */
enum GuardrailStage: string
{
    case Input = 'input';
    case Output = 'output';
}
