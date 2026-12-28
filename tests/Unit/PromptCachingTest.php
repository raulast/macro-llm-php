<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use MacroLLM\Config\ProviderConfig;
use MacroLLM\Exception\InvalidGenerationOptionsException;
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\PromptCache;
use MacroLLM\Message\Usage;
use MacroLLM\Pricing\CostCalculator;
use MacroLLM\Pricing\PriceTable;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OpenAICompatibleProvider;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;

/** T2/S2: cached-token parsing, cost math, and Anthropic cache_control payloads. */
class PromptCachingTest extends TestCase
{
    private function calculator(): CostCalculator
    {
        return new CostCalculator(PriceTable::defaults());
    }

    // ── Cached-token parsing: OpenAI-compatible ─────────────────────────────

    public function testOpenAiCompatibleParsesCachedTokensNonStream(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));

        $response = $provider->toResponse([
            'choices' => [['message' => ['content' => 'hi'], 'finish_reason' => 'stop']],
            'usage' => [
                'prompt_tokens' => 10000,
                'completion_tokens' => 500,
                'total_tokens' => 10500,
                'prompt_tokens_details' => ['cached_tokens' => 8000],
            ],
        ]);

        $this->assertSame(10000, $response->usage->promptTokens);
        $this->assertSame(8000, $response->usage->cachedPromptTokens);
        $this->assertSame(0, $response->usage->cacheWritePromptTokens);
    }

    public function testOpenAiCompatibleParsesCachedTokensStream(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));

        $chunk = $provider->parseStreamEvent('data: ' . json_encode([
            'choices' => [['delta' => [], 'finish_reason' => 'stop']],
            'usage' => [
                'prompt_tokens' => 10000,
                'completion_tokens' => 500,
                'total_tokens' => 10500,
                'prompt_tokens_details' => ['cached_tokens' => 8000, 'cache_write_tokens' => 200],
            ],
        ]), 0);

        $this->assertSame(8000, $chunk->usage->cachedPromptTokens);
        $this->assertSame(200, $chunk->usage->cacheWritePromptTokens);
    }

    // ── Cached-token parsing: Anthropic (promptTokens becomes the TOTAL) ────

    public function testAnthropicPromptTokensIsTotalOfInputReadAndCreationNonStream(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-6'));

        $response = $provider->toResponse([
            'content' => [['type' => 'text', 'text' => 'hi']],
            'stop_reason' => 'end_turn',
            'usage' => [
                'input_tokens' => 100,
                'output_tokens' => 50,
                'cache_read_input_tokens' => 2000,
                'cache_creation_input_tokens' => 500,
                'cache_creation' => ['ephemeral_5m_input_tokens' => 300, 'ephemeral_1h_input_tokens' => 200],
            ],
        ]);

        // 100 (post-breakpoint) + 2000 (read) + 500 (creation) = 2600 TOTAL, not just input_tokens.
        $this->assertSame(2600, $response->usage->promptTokens);
        $this->assertSame(2650, $response->usage->totalTokens);
        $this->assertSame(2000, $response->usage->cachedPromptTokens);
        $this->assertSame(500, $response->usage->cacheWritePromptTokens);
        $this->assertSame(300, $response->usage->cacheWrite5mTokens);
        $this->assertSame(200, $response->usage->cacheWrite1hTokens);
    }

    public function testAnthropicPromptTokensIsTotalOnMessageStartStream(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-6'));

        $chunk = $provider->parseStreamEvent('data: ' . json_encode([
            'type' => 'message_start',
            'message' => ['usage' => [
                'input_tokens' => 100,
                'cache_read_input_tokens' => 2000,
                'cache_creation_input_tokens' => 500,
            ]],
        ]), 0);

        $this->assertSame(2600, $chunk->usage->promptTokens);
        $this->assertSame(2000, $chunk->usage->cachedPromptTokens);
        $this->assertSame(500, $chunk->usage->cacheWritePromptTokens);
    }

    // ── Cached-token parsing: Gemini ─────────────────────────────────────────

    public function testGeminiParsesCachedContentTokenCountNonStream(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-3.8-flash'));

        $response = $provider->toResponse([
            'candidates' => [['content' => ['parts' => [['text' => 'hi']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 10000, 'candidatesTokenCount' => 100, 'totalTokenCount' => 10100, 'cachedContentTokenCount' => 9000],
        ]);

        $this->assertSame(9000, $response->usage->cachedPromptTokens);
    }

    public function testGeminiParsesCachedContentTokenCountStream(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-3.8-flash'));

        $chunk = $provider->parseStreamEvent('data: ' . json_encode([
            'candidates' => [['content' => ['parts' => [['text' => 'hi']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 10000, 'candidatesTokenCount' => 100, 'totalTokenCount' => 10100, 'cachedContentTokenCount' => 9000],
        ]), 0);

        $this->assertSame(9000, $chunk->usage->cachedPromptTokens);
    }

    // ── Cost math ─────────────────────────────────────────────────────────

    /**
     * gpt-4o: input 2.50/1M, cached-input 1.25/1M, output 10/1M (L2/DefaultPrices).
     * 10,000 prompt, 8,000 of which cached, 500 completion:
     *   normal input = 10000 - 8000 = 2000 tokens -> 2000*2.50/1e6 = 0.005
     *   cached input = 8000 tokens -> 8000*1.25/1e6 = 0.01
     *   output = 500*10/1e6 = 0.005
     *   total = 0.005 + 0.01 + 0.005 = 0.02
     * No longer an upper bound: the discount is now applied exactly.
     */
    public function testGpt4oCostWithCachedTokens(): void
    {
        $usage = new Usage(promptTokens: 10000, completionTokens: 500, totalTokens: 10500, cachedPromptTokens: 8000);
        $cost = $this->calculator()->forResponse('openai', 'gpt-4o', $usage);

        $this->assertSame(0.02, $cost->total);
        $this->assertFalse($cost->isUpperBound);
    }

    /**
     * claude-sonnet-5-6: input 2/1M, output 10/1M, cacheReadMultiplier 0.05, write 1.25x(5m)/2x(1h).
     * promptTokens TOTAL = 10000 (already includes read+write per AnthropicProvider), of which
     * 2000 cached READ, 1000 cache WRITE split 600 (5m) / 400 (1h); normal = 10000-2000-1000=7000.
     *   normal: 7000*2/1e6 = 0.014
     *   read:   2000*(2*0.05)/1e6 = 2000*0.1/1e6 = 0.0002
     *   write5m: 600*(2*1.25)/1e6 = 600*2.5/1e6 = 0.0015
     *   write1h: 400*(2*2.0)/1e6 = 400*4/1e6 = 0.0016
     *   input total = 0.014+0.0002+0.0015+0.0016 = 0.0173
     *   output: 300*10/1e6 = 0.003
     *   total = 0.0173 + 0.003 = 0.0203
     */
    public function testClaudeSonnetCostWithCacheReadAndWrite(): void
    {
        $usage = new Usage(
            promptTokens: 10000,
            completionTokens: 300,
            totalTokens: 10300,
            cachedPromptTokens: 2000,
            cacheWritePromptTokens: 1000,
            cacheWrite5mTokens: 600,
            cacheWrite1hTokens: 400,
        );
        $cost = $this->calculator()->forResponse('anthropic', 'claude-sonnet-5-6', $usage);

        $this->assertSame(0.0203, $cost->total);
        $this->assertFalse($cost->isUpperBound);
    }

    /**
     * claude-haiku-5-5: input 0.10/1M, cacheReadMultiplier 0.1 (the DEFAULT, applies here too).
     * 5000 prompt total, 3000 cached read, no write: normal = 2000.
     *   normal: 2000*0.10/1e6 = 0.0002
     *   read:   3000*(0.10*0.1)/1e6 = 3000*0.01/1e6 = 0.00003
     *   input total = 0.00023, output 0 -> total 0.00023
     */
    public function testClaudeHaikuCacheReadAtDefaultMultiplier(): void
    {
        $usage = new Usage(promptTokens: 5000, completionTokens: 0, totalTokens: 5000, cachedPromptTokens: 3000);
        $cost = $this->calculator()->forResponse('anthropic', 'claude-haiku-5-5', $usage);

        $this->assertSame(0.00023, $cost->total);
    }

    /**
     * gemini-3.8-flash (rate as of 2026-12-23, before the 2027-01-01 increase): input 0.75/1M,
     * cachedDiscount 0.9 exact -> cached rate = 0.75*0.1 = 0.075/1M.
     * 10000 prompt, 9000 cached: normal = 1000.
     *   normal: 1000*0.75/1e6 = 0.00075
     *   cached: 9000*0.075/1e6 = 0.000675
     *   input total = 0.001425, output 0 -> total 0.001425. Exact, not an upper bound.
     */
    public function testGeminiFlashCachedTokensExactDiscount(): void
    {
        $usage = new Usage(promptTokens: 10000, completionTokens: 0, totalTokens: 10000, cachedPromptTokens: 9000);
        $cost = $this->calculator()->forResponse('gemini', 'gemini-3.8-flash', $usage, new \DateTimeImmutable('2026-12-28'));

        $this->assertSame(0.001425, $cost->total);
        $this->assertFalse($cost->isUpperBound);
    }

    /** gemini-3.5-flash-lite has no exact cachedDiscount: cached tokens bill at the full rate and mark an upper bound. */
    public function testGeminiModelWithoutExactDiscountIsUpperBoundWhenCachedTokensPresent(): void
    {
        $usage = new Usage(promptTokens: 10000, completionTokens: 0, totalTokens: 10000, cachedPromptTokens: 9000);
        $cost = $this->calculator()->forResponse('gemini', 'gemini-3.5-flash-lite', $usage);

        // No discount applied: all 10000 tokens billed at 0.30/1M = 0.003.
        $this->assertSame(0.003, $cost->total);
        $this->assertTrue($cost->isUpperBound);
    }

    // ── Anthropic payload: automatic + explicit cache_control ───────────────

    private function makeAnthropic(): AnthropicProvider
    {
        return new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-4-5'));
    }

    public function testAutomaticPromptCacheEmitsTopLevelCacheControl(): void
    {
        $payload = $this->makeAnthropic()->toPayload(new InternalRequest(
            messages: [InternalMessage::user('hi')],
            options: new GenerationOptions(promptCache: PromptCache::auto('1h')),
        ));

        $this->assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $payload['cache_control']);
    }

    public function testExplicitBreakpointsOnSystemToolsAndMessage(): void
    {
        $payload = $this->makeAnthropic()->toPayload(new InternalRequest(
            messages: [
                InternalMessage::system('system prompt'),
                InternalMessage::user('big context')->withCacheBreakpoint('5m'),
            ],
            tools: [new ToolDefinition('t', 'desc', ['type' => 'object', 'properties' => []], fn () => null)],
            options: new GenerationOptions(cacheSystemTtl: '1h', cacheToolsTtl: '5m'),
        ));

        $this->assertSame(['type' => 'text', 'text' => 'system prompt', 'cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']], $payload['system'][0]);
        $this->assertSame(['type' => 'ephemeral'], $payload['tools'][0]['cache_control']);
        $this->assertSame(['type' => 'ephemeral'], $payload['messages'][0]['content'][0]['cache_control']);
    }

    public function testMoreThanFourExplicitBreakpointsRejected(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);

        $this->makeAnthropic()->toPayload(new InternalRequest(
            messages: [
                InternalMessage::user('a')->withCacheBreakpoint('5m'),
                InternalMessage::user('b')->withCacheBreakpoint('5m'),
                InternalMessage::user('c')->withCacheBreakpoint('5m'),
            ],
            options: new GenerationOptions(cacheSystemTtl: '5m', cacheToolsTtl: '5m'),
        ));
    }

    public function test1hAfter5mBreakpointOrderingRejected(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);

        $this->makeAnthropic()->toPayload(new InternalRequest(
            messages: [
                InternalMessage::user('a')->withCacheBreakpoint('5m'),
                InternalMessage::user('b')->withCacheBreakpoint('1h'),
            ],
        ));
    }

    public function testAutomaticAndExplicitCombinationRejected(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);

        $this->makeAnthropic()->toPayload(new InternalRequest(
            messages: [InternalMessage::user('hi')],
            options: new GenerationOptions(promptCache: PromptCache::auto('5m'), cacheSystemTtl: '5m'),
        ));
    }

    public function testNoCacheOptionsPayloadUnchanged(): void
    {
        $payload = $this->makeAnthropic()->toPayload(new InternalRequest(
            messages: [InternalMessage::system('sys'), InternalMessage::user('hi')],
        ));

        $this->assertSame('sys', $payload['system']);
        $this->assertArrayNotHasKey('cache_control', $payload);
        $this->assertSame('hi', $payload['messages'][0]['content']);
    }

    /**
     * Above 272,000 input tokens OpenAI bills the long-context rates, the cached rate included (L2, fetched
     * 2026-12-23): charging the short cached rate there would under-report the cost by half.
     *
     * @return array<string, array{0: string, 1: float}>
     */
    public static function openAiLongContextCachedRates(): array
    {
        return [
            'gpt-6.3-astra' => ['gpt-6.3-astra', 0.80], 'gpt-6.2-sol' => ['gpt-6.2-sol', 0.20],
            'gpt-6.1-terra' => ['gpt-6.1-terra', 0.10], 'gpt-6-luna' => ['gpt-6-luna', 0.02],
            'gpt-6.2-astra' => ['gpt-6.2-astra', 0.80], 'gpt-6-astra' => ['gpt-6-astra', 2.00],
            'gpt-6.1-sol' => ['gpt-6.1-sol', 0.20], 'gpt-6-sol' => ['gpt-6-sol', 0.40],
            'gpt-5.6-sol' => ['gpt-5.6-sol', 1.00], 'gpt-5.6-terra' => ['gpt-5.6-terra', 0.40],
            'gpt-5.6-luna' => ['gpt-5.6-luna', 0.04], 'gpt-5.5' => ['gpt-5.5', 1.00], 'gpt-5.4' => ['gpt-5.4', 0.50],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('openAiLongContextCachedRates')]
    public function test_openai_long_context_requests_bill_cached_tokens_at_the_long_cached_rate(string $model, float $rate): void
    {
        $calculator = new \MacroLLM\Pricing\CostCalculator(\MacroLLM\Pricing\PriceTable::defaults());
        $usage = new \MacroLLM\Message\Usage(promptTokens: 1_000_000, completionTokens: 0, totalTokens: 1_000_000, cachedPromptTokens: 1_000_000);

        $cost = $calculator->forResponse('openai', $model, $usage, new \DateTimeImmutable('2026-12-28'));

        $this->assertEqualsWithDelta($rate, $cost->inputCost, 1e-9);
    }
}
