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
    ) {}

    public static function zero(string $priceAsOf): self
    {
        return new self(0.0, 0.0, 0.0, $priceAsOf, false);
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
        );
    }
}
