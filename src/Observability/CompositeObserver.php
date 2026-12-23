<?php

declare(strict_types=1);

namespace MacroLLM\Observability;

/** Fans one observation out to several observers, e.g. logging and a callback together. */
final class CompositeObserver implements ObserverInterface
{
    /** @var list<ObserverInterface> */
    private readonly array $observers;

    public function __construct(ObserverInterface ...$observers)
    {
        $this->observers = array_values($observers);
    }

    public function observe(Observation $observation): void
    {
        foreach ($this->observers as $observer) {
            $observer->observe($observation);
        }
    }
}
