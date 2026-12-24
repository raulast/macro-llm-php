<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

final class HandoffLoopException extends MacroLLMException
{
    /** @param list<string> $chain Handoff names in order, including the one that exceeded the depth. */
    public function __construct(
        public readonly array $chain,
        public readonly int $maxDepth,
    ) {
        parent::__construct(
            sprintf('Handoff depth exceeded %d: %s', $maxDepth, implode(' -> ', $chain)),
        );
    }
}
