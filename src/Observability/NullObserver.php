<?php

declare(strict_types=1);

namespace MacroLLM\Observability;

/** The default observer: observes nothing, costs nothing. */
final class NullObserver implements ObserverInterface
{
    public function observe(Observation $observation): void
    {
    }
}
