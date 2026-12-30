<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Pricing;

use MacroLLM\Message\Usage;
use MacroLLM\Pricing\CostCalculator;
use MacroLLM\Pricing\PriceTable;
use MacroLLM\Tests\TestCase;

final class CostCalculatorTest extends TestCase
{
    private function calculator(): CostCalculator
    {
        return new CostCalculator(PriceTable::defaults());
    }

    /**
     * claude-sonnet-5-6: 2 / 10 per 1M. 1000 prompt * 2/1e6 = 0.002; 500 completion * 10/1e6 = 0.005.
     * Total 0.007 — also the number asserted in the task's live-check example.
     */
    public function test_anthropic_exact_cost_claude_sonnet_5_6(): void
    {
        $cost = $this->calculator()->forResponse('anthropic', 'claude-sonnet-5-6', new Usage(1000, 500, 1500));

        $this->assertSame(0.002, $cost->inputCost);
        $this->assertSame(0.005, $cost->outputCost);
        $this->assertSame(0.007, $cost->total);
        $this->assertTrue($cost->isUpperBound === false);
        $this->assertSame('2026-12-23', $cost->priceAsOf);
    }

    /**
     * gpt-4o: 2.50 / 10 per 1M. 2000 prompt * 2.5/1e6 = 0.005; 1000 completion * 10/1e6 = 0.01. Total 0.015.
     * OpenAI cost is an upper bound (no cached-token field in Usage).
     */
    public function test_openai_exact_cost_gpt_4o(): void
    {
        $cost = $this->calculator()->forResponse('openai', 'gpt-4o', new Usage(2000, 1000, 3000));

        $this->assertSame(0.005, $cost->inputCost);
        $this->assertSame(0.01, $cost->outputCost);
        $this->assertSame(0.015, $cost->total);
        // No cached tokens reported here: OpenAI's cached-input discount (L2) cannot change this number, and
        // with no discount to question this is an exact figure, not an upper bound (T2).
        $this->assertFalse($cost->isUpperBound);
    }

    /**
     * gemini-3.5-flash-lite: 0.30 / 2.50 per 1M. 10000 prompt * 0.30/1e6 = 0.003; 2000 completion * 2.50/1e6 = 0.005.
     * Total 0.008.
     */
    public function test_gemini_exact_cost_flash_lite(): void
    {
        $cost = $this->calculator()->forResponse('gemini', 'gemini-3.5-flash-lite', new Usage(10000, 2000, 12000));

        $this->assertSame(0.003, $cost->inputCost);
        $this->assertSame(0.005, $cost->outputCost);
        $this->assertSame(0.008, $cost->total);
    }

    /** S5/L4 — a total-only Usage (breakdownReported false) must never be billed as if prompt/completion were 0. */
    public function test_breakdown_not_reported_never_computes_a_misleading_cost_from_zeros(): void
    {
        $cost = $this->calculator()->forResponse('openai', 'gpt-4o', new Usage(totalTokens: 15, breakdownReported: false));

        $this->assertNull($cost);
    }

    public function test_anthropic_haiku_tier_just_below_threshold_uses_base_rate(): void
    {
        $cost = $this->calculator()->forResponse('anthropic', 'claude-haiku-5-5', new Usage(99_999, 1000, 100_999));

        // base: 99999 * 0.10/1e6 = 0.0099999 -> 0.01
        $this->assertSame(0.01, $cost->inputCost);
    }

    public function test_anthropic_haiku_tier_at_threshold_still_uses_base_rate(): void
    {
        $cost = $this->calculator()->forResponse('anthropic', 'claude-haiku-5-5', new Usage(100_000, 1000, 101_000));

        // "up to 100,000" is inclusive of the threshold itself: base rate, not tier.
        $this->assertSame(0.01, $cost->inputCost);
        $this->assertSame(0.0005, $cost->outputCost);
    }

    public function test_anthropic_haiku_tier_above_threshold_uses_tier_rate_for_all_input_and_output(): void
    {
        $cost = $this->calculator()->forResponse('anthropic', 'claude-haiku-5-5', new Usage(100_001, 1000, 101_001));

        // tier: 100001 * 0.50/1e6 = 0.0500005 -> rounds to 0.050001; output 1000 * 2.50/1e6 = 0.0025
        $this->assertSame(0.050001, $cost->inputCost);
        $this->assertSame(0.0025, $cost->outputCost);
    }

    public function test_openai_long_context_tier_at_threshold_uses_standard_rate(): void
    {
        $cost = $this->calculator()->forResponse('openai', 'gpt-6-sol', new Usage(272_000, 100, 272_100));

        // standard: 272000 * 2/1e6 = 0.544
        $this->assertSame(0.544, $cost->inputCost);
    }

    public function test_openai_long_context_tier_above_threshold_uses_long_rate_for_all_input_and_output(): void
    {
        $cost = $this->calculator()->forResponse('openai', 'gpt-6-sol', new Usage(272_001, 100, 272_101));

        // long: 272001 * 4/1e6 = 1.088004; output 100 * 15/1e6 = 0.0015
        $this->assertSame(1.088004, $cost->inputCost);
        $this->assertSame(0.0015, $cost->outputCost);
    }

    public function test_gemini_flash_rate_before_2027_switch(): void
    {
        $cost = $this->calculator()->forResponse(
            'gemini',
            'gemini-3.8-flash',
            new Usage(1_000_000, 1_000_000, 2_000_000),
            new \DateTimeImmutable('2026-12-31'),
        );

        $this->assertSame(0.75, $cost->inputCost);
        $this->assertSame(3.75, $cost->outputCost);
    }

    public function test_gemini_flash_rate_from_2027_switch(): void
    {
        $cost = $this->calculator()->forResponse(
            'gemini',
            'gemini-3.8-flash',
            new Usage(1_000_000, 1_000_000, 2_000_000),
            new \DateTimeImmutable('2027-01-01'),
        );

        $this->assertSame(1.50, $cost->inputCost);
        $this->assertSame(7.50, $cost->outputCost);
    }

    public function test_local_provider_ollama_costs_zero_not_null(): void
    {
        $cost = $this->calculator()->forResponse('ollama', 'qwen3:0.6b', new Usage(100, 50, 150));

        $this->assertNotNull($cost);
        $this->assertSame(0.0, $cost->total);
    }

    public function test_local_provider_llamacpp_costs_zero_not_null(): void
    {
        $cost = $this->calculator()->forResponse('llamacpp', 'whatever', new Usage(100, 50, 150));

        $this->assertNotNull($cost);
        $this->assertSame(0.0, $cost->total);
    }

    public function test_unknown_model_returns_null_cost_never_guessed(): void
    {
        $cost = $this->calculator()->forResponse('openai', 'some-future-model', new Usage(100, 50, 150));

        $this->assertNull($cost);
    }

    public function test_unknown_provider_returns_null(): void
    {
        $cost = $this->calculator()->forResponse('made-up-provider', 'gpt-4o', new Usage(100, 50, 150));

        $this->assertNull($cost);
    }

    public function test_config_override_wins_over_default_price(): void
    {
        $table = PriceTable::defaults()->withOverrides([
            'openai' => ['gpt-4o' => ['input' => 1.0, 'output' => 1.0]],
        ]);
        $calculator = new CostCalculator($table);

        $cost = $calculator->forResponse('openai', 'gpt-4o', new Usage(1_000_000, 1_000_000, 2_000_000));

        $this->assertSame(1.0, $cost->inputCost);
        $this->assertSame(1.0, $cost->outputCost);
    }
}
