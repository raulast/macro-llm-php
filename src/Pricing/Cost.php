<?php

declare(strict_types=1);

namespace MacroLLM\Pricing;

/**
 * The cost of one request, in USD. Amounts are floats rounded to 6 decimal places (micro-dollar
 * precision) rather than integer micro-dollars, so callers can read `total` directly without a
 * conversion step.
 *
 * `isUpperBound` is true for providers (OpenAI) whose cached-input discount cannot be applied: `Usage`
 * carries no cached-token count, so every input token is billed at the full rate even when some of it
 * was actually served from a cheaper cache.
 */
final readonly class Cost
{
    public function __construct(
        public float $inputCost,
        public float $outputCost,
        public float $total,
        public string $priceAsOf,
        public bool $isUpperBound,
        public string $currency = 'USD',
        /** Server tool usage cost (e.g. Anthropic web search, $10/1,000 searches), already included in `total`. */
        public float $toolCost = 0.0,
        /** Batch API (S5/L5): 50% of standard pricing, already applied to every field above. */
        public bool $batch = false,
    ) {}

    public static function zero(string $priceAsOf): self
    {
        return new self(0.0, 0.0, 0.0, $priceAsOf, false);
    }

    /** Halves every cost component for the Batch API discount (S5/L5), stacking with any cache discount already applied. */
    public function asBatch(): self
    {
        return new self(
            inputCost: round($this->inputCost / 2, 6),
            outputCost: round($this->outputCost / 2, 6),
            total: round($this->total / 2, 6),
            priceAsOf: $this->priceAsOf,
            isUpperBound: $this->isUpperBound,
            currency: $this->currency,
            toolCost: round($this->toolCost / 2, 6),
            batch: true,
        );
    }

    /** Sums two costs produced under the same currency; used to aggregate an agent run across turns. */
    public function plus(self $other): self
    {
        return new self(
            inputCost: round($this->inputCost + $other->inputCost, 6),
            outputCost: round($this->outputCost + $other->outputCost, 6),
            total: round($this->total + $other->total, 6),
            priceAsOf: $this->priceAsOf,
            isUpperBound: $this->isUpperBound || $other->isUpperBound,
            currency: $this->currency,
            toolCost: round($this->toolCost + $other->toolCost, 6),
            batch: $this->batch || $other->batch,
        );
    }
}
