<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Observability;

use MacroLLM\Observability\Observation;
use MacroLLM\Observability\ObserverInterface;

final class RecordingObserver implements ObserverInterface
{
    /** @var list<Observation> */
    public array $observations = [];

    public function observe(Observation $observation): void
    {
        $this->observations[] = $observation;
    }
}
