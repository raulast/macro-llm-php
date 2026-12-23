<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Exception\ExtraBodyConflictException;
use MacroLLM\Exception\UnsupportedGenerationOptionException;
use MacroLLM\MacroLLM;
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\CohereProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OpenAICompatibleProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** T7a — uniform reasoning control mapped to each provider's wire shape, per L20. */
final class ReasoningPayloadTest extends TestCase
{
    private function request(?GenerationOptions $options): InternalRequest
    {
        return new InternalRequest(messages: [InternalMessage::user('hi')], options: $options);
    }

    // ── OpenAI-compatible ───────────────────────────────────────────────────

    public function test_openai_compatible_maps_reasoning_effort(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(reasoningEffort: 'low')));

        $this->assertSame('low', $payload['reasoning_effort']);
    }

    public function test_openai_compatible_request_reasoning_effort_wins_over_provider_default(): void
    {
        $config = Config::fromArray([
            'default_provider' => 'openai-compatible',
            'providers' => ['openai-compatible' => [
                'api_key' => 'k',
                'default_model' => 'gpt-4o',
                'reasoning_effort' => 'high',
            ]],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OpenAICompatibleProvider($config->provider('openai-compatible')));
        $tools = new ToolRegistry();
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools));

        $ref = new \ReflectionMethod(MacroLLM::class, 'withProviderFields');
        $ref->setAccessible(true);
        $provider = $providers->get('openai-compatible');
        $payload = $provider->toPayload($this->request(new GenerationOptions(reasoningEffort: 'low')));
        $payload = $ref->invoke(null, 'openai-compatible', $payload, $config);

        $this->assertSame('low', $payload['reasoning_effort']);
    }

    public function test_openai_compatible_provider_default_used_when_request_sets_none(): void
    {
        $config = Config::fromArray([
            'default_provider' => 'openai-compatible',
            'providers' => ['openai-compatible' => [
                'api_key' => 'k',
                'default_model' => 'gpt-4o',
                'reasoning_effort' => 'high',
            ]],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OpenAICompatibleProvider($config->provider('openai-compatible')));

        $ref = new \ReflectionMethod(MacroLLM::class, 'withProviderFields');
        $ref->setAccessible(true);
        $provider = $providers->get('openai-compatible');
        $payload = $provider->toPayload($this->request(null));
        $payload = $ref->invoke(null, 'openai-compatible', $payload, $config);

        $this->assertSame('high', $payload['reasoning_effort']);
    }

    // ── Anthropic ───────────────────────────────────────────────────────────

    public function test_anthropic_none_disables_thinking(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-6'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(reasoningEffort: 'none')));

        $this->assertSame(['type' => 'disabled'], $payload['thinking']);
        $this->assertArrayNotHasKey('output_config', $payload);
    }

    #[DataProvider('adaptiveEffortsProvider')]
    public function test_anthropic_low_to_max_sets_adaptive_thinking_and_effort(string $effort): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-6'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(reasoningEffort: $effort)));

        $this->assertSame(['type' => 'adaptive'], $payload['thinking']);
        $this->assertSame(['effort' => $effort], $payload['output_config']);
    }

    public static function adaptiveEffortsProvider(): array
    {
        return [['low'], ['medium'], ['high'], ['xhigh'], ['max']];
    }

    public function test_anthropic_minimal_is_rejected_before_sending(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-6'));

        $this->expectException(UnsupportedGenerationOptionException::class);
        $provider->toPayload($this->request(new GenerationOptions(reasoningEffort: 'minimal')));
    }

    public function test_anthropic_include_reasoning_alone_does_not_change_payload(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-6'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(includeReasoning: true)));

        $this->assertArrayNotHasKey('thinking', $payload);
        $this->assertArrayNotHasKey('output_config', $payload);
    }

    public function test_anthropic_no_options_payload_unchanged(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-6'));
        $payload = $provider->toPayload($this->request(null));

        $this->assertArrayNotHasKey('thinking', $payload);
        $this->assertArrayNotHasKey('output_config', $payload);
    }

    // ── Gemini ──────────────────────────────────────────────────────────────

    #[DataProvider('geminiLevelsProvider')]
    public function test_gemini_maps_thinking_level(string $effort, string $expected): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-3.8-flash'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(reasoningEffort: $effort)));

        $this->assertSame($expected, $payload['generationConfig']['thinkingConfig']['thinkingLevel']);
    }

    public static function geminiLevelsProvider(): array
    {
        return [
            ['minimal', 'MINIMAL'],
            ['low', 'LOW'],
            ['medium', 'MEDIUM'],
            ['high', 'HIGH'],
            ['xhigh', 'XHIGH'],
        ];
    }

    public function test_gemini_none_is_rejected_before_sending(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-3.8-flash'));

        $this->expectException(UnsupportedGenerationOptionException::class);
        $provider->toPayload($this->request(new GenerationOptions(reasoningEffort: 'none')));
    }

    public function test_gemini_max_is_rejected_before_sending(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-3.8-flash'));

        $this->expectException(UnsupportedGenerationOptionException::class);
        $provider->toPayload($this->request(new GenerationOptions(reasoningEffort: 'max')));
    }

    public function test_gemini_include_reasoning_sets_include_thoughts(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-3.8-flash'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(includeReasoning: true)));

        $this->assertTrue($payload['generationConfig']['thinkingConfig']['includeThoughts']);
    }

    public function test_gemini_no_options_payload_unchanged(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-3.8-flash'));
        $payload = $provider->toPayload($this->request(null));

        $this->assertArrayNotHasKey('generationConfig', $payload);
    }

    // ── Cohere ──────────────────────────────────────────────────────────────

    public function test_cohere_reasoning_effort_is_rejected_before_sending(): void
    {
        $provider = new CohereProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'command-r-plus'));

        $this->expectException(UnsupportedGenerationOptionException::class);
        $provider->toPayload($this->request(new GenerationOptions(reasoningEffort: 'low')));
    }

    public function test_cohere_include_reasoning_is_rejected_before_sending(): void
    {
        $provider = new CohereProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'command-r-plus'));

        $this->expectException(UnsupportedGenerationOptionException::class);
        $provider->toPayload($this->request(new GenerationOptions(includeReasoning: true)));
    }

    public function test_cohere_no_options_payload_unchanged(): void
    {
        $provider = new CohereProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'command-r-plus'));
        $payload = $provider->toPayload($this->request(null));

        $this->assertSame(['model', 'messages'], array_keys($payload));
    }
}
