<?php

declare(strict_types=1);

namespace MacroLLM\Contract;

use MacroLLM\Decision\DecisionRequest;
use MacroLLM\Decision\DecisionResponse;

interface DecisionProviderInterface
{
    public function name(): string;
    public function decide(DecisionRequest $request): DecisionResponse;
}
