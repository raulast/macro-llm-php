<?php

declare(strict_types=1);

namespace MacroLLM\Observability;

/**
 * Notified of {@see Observation} events as calls happen. Implementations must never throw: a
 * caller (MacroLLM, Agent, HttpClient) wraps every `observe()` call in try/catch(Throwable) and
 * swallows the failure, so a broken observer never breaks the LLM call it is watching.
 */
interface ObserverInterface
{
    public function observe(Observation $observation): void;
}
