<?php

declare(strict_types=1);

namespace MacroLLM\Pricing;

use MacroLLM\Message\Usage;

/**
 * USD price per 1M tokens for one provider/model, optionally effective only from a given date
 * (Gemini's 2027-01-01 rate change), and optionally carrying a tier: a prompt-token threshold above
 * which BOTH input and output of the whole request are billed at the tier rate instead of the base
 * rate (Anthropic claude-haiku-5-5 over 100,000 prompt tokens; OpenAI long context over 272,000).
 */
final readonly class ModelPrice
{
    public function __construct(
        public float $inputPer1M,
        public float $outputPer1M,
        public ?int $promptTokensAbove = null,
        public ?float $tierInputPer1M = null,
        public ?float $tierOutputPer1M = null,
        public ?\DateTimeImmutable $effectiveFrom = null,
    ) {}

    public function costFor(Usage $usage, string $priceAsOf, bool $isUpperBound): Cost
    {
        $useTier = $this->promptTokensAbove !== null && $usage->promptTokens > $this->promptTokensAbove;

        $inputRate  = $useTier ? $this->tierInputPer1M : $this->inputPer1M;
        $outputRate = $useTier ? $this->tierOutputPer1M : $this->outputPer1M;

        $inputCost  = round($usage->promptTokens / 1_000_000 * $inputRate, 6);
        $outputCost = round($usage->completionTokens / 1_000_000 * $outputRate, 6);

        return new Cost(
            inputCost: $inputCost,
            outputCost: $outputCost,
            total: round($inputCost + $outputCost, 6),
            priceAsOf: $priceAsOf,
            isUpperBound: $isUpperBound,
        );
    }
}
