<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use MacroLLM\Config\ProviderConfig;
use MacroLLM\Exception\InvalidGenerationOptionsException;
use MacroLLM\Exception\UnsupportedGenerationOptionException;
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\ToolChoice;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\CohereProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OpenAICompatibleProvider;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;

final class ToolChoicePayloadTest extends TestCase
{
    private function tool(string $name = 'get_weather'): ToolDefinition
    {
        return new ToolDefinition(
            name: $name,
            description: 'd',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn (array $a) => null,
        );
    }

    private function request(?GenerationOptions $options, array $tools = []): InternalRequest
    {
        return new InternalRequest(messages: [InternalMessage::user('hi')], tools: $tools, options: $options);
    }

    // ── OpenAI-compatible ───────────────────────────────────────────────────

    public function test_openai_compatible_tool_choice_auto(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::auto()), [$this->tool()]));
        $this->assertSame('auto', $payload['tool_choice']);
    }

    public function test_openai_compatible_tool_choice_required(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::required()), [$this->tool()]));
        $this->assertSame('required', $payload['tool_choice']);
    }

    public function test_openai_compatible_tool_choice_none(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::none()), [$this->tool()]));
        $this->assertSame('none', $payload['tool_choice']);
    }

    public function test_openai_compatible_tool_choice_named_tool(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::tool('get_weather')), [$this->tool()]));
        $this->assertSame(['type' => 'function', 'function' => ['name' => 'get_weather']], $payload['tool_choice']);
    }

    public function test_openai_compatible_parallel_tool_calls(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $payloadFalse = $provider->toPayload($this->request(new GenerationOptions(parallelToolCalls: false), [$this->tool()]));
        $payloadTrue = $provider->toPayload($this->request(new GenerationOptions(parallelToolCalls: true), [$this->tool()]));
        $this->assertFalse($payloadFalse['parallel_tool_calls']);
        $this->assertTrue($payloadTrue['parallel_tool_calls']);
    }

    public function test_openai_compatible_named_tool_not_in_request_rejected(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $this->expectException(InvalidGenerationOptionsException::class);
        $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::tool('nope')), [$this->tool()]));
    }

    // ── Anthropic ───────────────────────────────────────────────────────────

    public function test_anthropic_tool_choice_auto(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-haiku-5-5'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::auto()), [$this->tool()]));
        $this->assertSame(['type' => 'auto'], $payload['tool_choice']);
    }

    public function test_anthropic_tool_choice_none(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-haiku-5-5'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::none()), [$this->tool()]));
        $this->assertSame(['type' => 'none'], $payload['tool_choice']);
    }

    public function test_anthropic_tool_choice_required_maps_to_any_on_unlisted_model(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-haiku-5-5'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::required()), [$this->tool()]));
        $this->assertSame(['type' => 'any'], $payload['tool_choice']);
    }

    public function test_anthropic_tool_choice_named_tool_on_unlisted_model(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-haiku-5-5'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::tool('get_weather')), [$this->tool()]));
        $this->assertSame(['type' => 'tool', 'name' => 'get_weather'], $payload['tool_choice']);
    }

    public function test_anthropic_forced_tool_choice_rejected_on_listed_model(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-5'));
        $this->expectException(InvalidGenerationOptionsException::class);
        $this->expectExceptionMessage('claude-sonnet-5-5');
        $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::required()), [$this->tool()]));
    }

    public function test_anthropic_forced_tool_choice_rejected_on_listed_model_via_named_tool(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-opus-5-6'));
        $this->expectException(InvalidGenerationOptionsException::class);
        $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::tool('get_weather')), [$this->tool()]));
    }

    public function test_anthropic_auto_tool_choice_accepted_on_listed_model(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-5'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::auto()), [$this->tool()]));
        $this->assertSame(['type' => 'auto'], $payload['tool_choice']);
    }

    public function test_anthropic_parallel_false_disables_inside_tool_choice_with_no_explicit_choice(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-haiku-5-5'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(parallelToolCalls: false), [$this->tool()]));
        $this->assertSame(['type' => 'auto', 'disable_parallel_tool_use' => true], $payload['tool_choice']);
    }

    public function test_anthropic_parallel_false_disables_inside_explicit_tool_choice(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-haiku-5-5'));
        $options = new GenerationOptions(toolChoice: ToolChoice::none(), parallelToolCalls: false);
        $payload = $provider->toPayload($this->request($options, [$this->tool()]));
        $this->assertSame(['type' => 'none', 'disable_parallel_tool_use' => true], $payload['tool_choice']);
    }

    public function test_anthropic_parallel_true_adds_nothing_extra(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-haiku-5-5'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(parallelToolCalls: true), [$this->tool()]));
        $this->assertArrayNotHasKey('tool_choice', $payload);
    }

    public function test_anthropic_named_tool_not_in_request_rejected(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-haiku-5-5'));
        $this->expectException(InvalidGenerationOptionsException::class);
        $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::tool('nope')), [$this->tool()]));
    }

    // ── Gemini ──────────────────────────────────────────────────────────────

    public function test_gemini_tool_choice_auto(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-2.0-flash'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::auto()), [$this->tool()]));
        $this->assertSame(['functionCallingConfig' => ['mode' => 'AUTO']], $payload['toolConfig']);
    }

    public function test_gemini_tool_choice_required_maps_any(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-2.0-flash'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::required()), [$this->tool()]));
        $this->assertSame(['functionCallingConfig' => ['mode' => 'ANY']], $payload['toolConfig']);
    }

    public function test_gemini_tool_choice_none(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-2.0-flash'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::none()), [$this->tool()]));
        $this->assertSame(['functionCallingConfig' => ['mode' => 'NONE']], $payload['toolConfig']);
    }

    public function test_gemini_tool_choice_named_tool(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-2.0-flash'));
        $payload = $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::tool('get_weather')), [$this->tool()]));
        $this->assertSame(
            ['functionCallingConfig' => ['mode' => 'ANY', 'allowedFunctionNames' => ['get_weather']]],
            $payload['toolConfig'],
        );
    }

    public function test_gemini_parallel_tool_calls_rejected(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-2.0-flash'));
        $this->expectException(UnsupportedGenerationOptionException::class);
        $provider->toPayload($this->request(new GenerationOptions(parallelToolCalls: false), [$this->tool()]));
    }

    public function test_gemini_named_tool_not_in_request_rejected(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-2.0-flash'));
        $this->expectException(InvalidGenerationOptionsException::class);
        $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::tool('nope')), [$this->tool()]));
    }

    // ── Cohere ──────────────────────────────────────────────────────────────

    public function test_cohere_tool_choice_rejected(): void
    {
        $provider = new CohereProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'command-r-plus'));
        $this->expectException(UnsupportedGenerationOptionException::class);
        $provider->toPayload($this->request(new GenerationOptions(toolChoice: ToolChoice::auto())));
    }

    public function test_cohere_parallel_tool_calls_rejected(): void
    {
        $provider = new CohereProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'command-r-plus'));
        $this->expectException(UnsupportedGenerationOptionException::class);
        $provider->toPayload($this->request(new GenerationOptions(parallelToolCalls: true)));
    }

    // ── No options: byte-identical payloads ──────────────────────────────────

    public function test_no_options_payload_unchanged_openai(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $this->assertSame(['model', 'messages'], array_keys($provider->toPayload($this->request(null))));
    }

    public function test_no_options_payload_unchanged_gemini(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-2.0-flash'));
        $this->assertArrayNotHasKey('toolConfig', $provider->toPayload($this->request(null)));
    }

    public function test_no_options_payload_unchanged_anthropic(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-haiku-5-5'));
        $this->assertArrayNotHasKey('tool_choice', $provider->toPayload($this->request(null)));
    }
}
