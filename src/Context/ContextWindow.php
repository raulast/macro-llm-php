<?php

declare(strict_types=1);

namespace MacroLLM\Context;

use MacroLLM\Exception\ContextOverflowException;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;

/**
 * Applied by `Agent` before every model turn. Trims what is SENT, never what memory holds — the
 * caller's `InternalRequest` is rebuilt with a shorter message list but every other field
 * (tools, options, responseFormat, configOverride, stream) is preserved unchanged.
 */
final class ContextWindow
{
    private readonly ContextStrategyInterface $strategy;
    private readonly TokenCounterInterface $counter;

    public function __construct(
        public readonly int $maxTokens,
        ?ContextStrategyInterface $strategy = null,
        ?TokenCounterInterface $counter = null,
    ) {
        if ($maxTokens < 1) {
            throw new \InvalidArgumentException(
                sprintf('ContextWindow maxTokens must be at least 1, got %d.', $maxTokens),
            );
        }

        $this->counter = $counter ?? new EstimatingTokenCounter();
        $this->strategy = $strategy ?? new TruncateOldestStrategy();
    }

    public function fit(InternalRequest $request): InternalRequest
    {
        $fitted = $this->strategy->fit($request->messages, $this->maxTokens, $this->counter);

        if ($this->counter->count($fitted) > $this->maxTokens) {
            throw new ContextOverflowException(sprintf(
                'The protected minimum (system messages, the latest user turn, and any tool pair it '
                . 'depends on) is estimated at %d tokens, which exceeds the context budget of %d tokens.',
                $this->counter->count($fitted),
                $this->maxTokens,
            ));
        }

        return $request->withMessages($fitted);
    }
}
