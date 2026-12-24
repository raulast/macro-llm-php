<?php

declare(strict_types=1);

namespace MacroLLM\Agent;

use Closure;
use MacroLLM\Message\InternalMessage;

/**
 * A model-driven transfer of the conversation to another agent, exposed to the model as a tool
 * `transfer_to_<name>`. Distinct from the code-driven routing in {@see \MacroLLM\Orchestration}.
 */
final class Handoff
{
    /**
     * @param Closure(list<InternalMessage>): list<InternalMessage>|null $inputFilter Applied to the carried
     *        history before the target agent sees it. Null (default) carries the history unchanged.
     */
    public function __construct(
        public readonly string $name,
        public readonly AgentConfig $target,
        public readonly string $description,
        public readonly ?Closure $inputFilter = null,
    ) {
        if (preg_match('/^[a-z0-9_-]{1,48}$/', $name) !== 1) {
            throw new \InvalidArgumentException(
                sprintf('Handoff name "%s" must match /^[a-z0-9_-]{1,48}$/.', $name),
            );
        }
    }

    public function toolName(): string
    {
        return 'transfer_to_' . $this->name;
    }
}
