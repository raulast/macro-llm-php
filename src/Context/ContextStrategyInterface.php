<?php

declare(strict_types=1);

namespace MacroLLM\Context;

use MacroLLM\Message\InternalMessage;

interface ContextStrategyInterface
{
    /**
     * Returns $messages unchanged when it already fits $budget. Otherwise returns a shorter list
     * that still respects: every system message kept, the most recent user message kept, and an
     * assistant tool_calls message never separated from its tool results.
     *
     * @param InternalMessage[] $messages
     * @return InternalMessage[]
     */
    public function fit(array $messages, int $budget, TokenCounterInterface $counter): array;
}
