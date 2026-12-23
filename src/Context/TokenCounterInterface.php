<?php

declare(strict_types=1);

namespace MacroLLM\Context;

use MacroLLM\Message\InternalMessage;

interface TokenCounterInterface
{
    /** @param InternalMessage[] $messages */
    public function count(array $messages): int;
}
