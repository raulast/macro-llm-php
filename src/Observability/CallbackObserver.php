<?php

declare(strict_types=1);

namespace MacroLLM\Observability;

/** Forwards every observation to a user-supplied closure. */
final class CallbackObserver implements ObserverInterface
{
    public function __construct(private readonly \Closure $callback)
    {
    }

    public function observe(Observation $observation): void
    {
        ($this->callback)($observation);
    }
}
