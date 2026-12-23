<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use MacroLLM\Config\ProviderConfig;
use MacroLLM\Exception\UnsupportedGenerationOptionException;
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\ResponseFormat;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\CohereProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OpenAICompatibleProvider;
use MacroLLM\Tests\TestCase;

/**
 * GenerationOptions → provider payload mapping. Per-provider wire shape is covered here rather than
 * duplicated across each provider's own test, since the mapping rule is identical in intent (only
 * non-null/non-empty fields are set) and differs only in field names.
 */
final class GenerationOptionsPayloadTest extends TestCase
{
    private function request(?GenerationOptions $options): InternalRequest
    {
        return new InternalRequest(messages: [InternalMessage::user('hi')], options: $options);
    }

    // ── OpenAI-compatible ───────────────────────────────────────────────────

    public function test_openai_compatible_no_options_payload_unchanged(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $payload = $provider->toPayload($this->request(null));

        $this->assertSame(['model', 'messages'], array_keys($payload));
    }

    public function test_openai_compatible_maps_all_fields(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $options = new GenerationOptions(temperature: 0.5, maxTokens: 100, topP: 0.9, stop: ['END'], seed: 7);
        $payload = $provider->toPayload($this->request($options));

        $this->assertSame(0.5, $payload['temperature']);
        $this->assertSame(100, $payload['max_tokens']);
        $this->assertSame(0.9, $payload['top_p']);
        $this->assertSame(['END'], $payload['stop']);
        $this->assertSame(7, $payload['seed']);
    }

    public function test_openai_compatible_empty_options_adds_no_keys(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $payload = $provider->toPayload($this->request(new GenerationOptions()));

        $this->assertSame(['model', 'messages'], array_keys($payload));
    }

    // ── Anthropic ───────────────────────────────────────────────────────────

    public function test_anthropic_no_options_keeps_default_max_tokens(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-4-5'));
        $payload = $provider->toPayload($this->request(null));

        $this->assertSame(4096, $payload['max_tokens']);
        $this->assertArrayNotHasKey('temperature', $payload);
        $this->assertArrayNotHasKey('top_p', $payload);
        $this->assertArrayNotHasKey('stop_sequences', $payload);
    }

    public function test_anthropic_maps_temperature_max_tokens_top_p_stop(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-4-5'));
        $options = new GenerationOptions(temperature: 0.3, maxTokens: 200, topP: 0.8, stop: ['STOP']);
        $payload = $provider->toPayload($this->request($options));

        $this->assertSame(0.3, $payload['temperature']);
        $this->assertSame(200, $payload['max_tokens']);
        $this->assertSame(0.8, $payload['top_p']);
        $this->assertSame(['STOP'], $payload['stop_sequences']);
    }

    public function test_anthropic_seed_is_rejected_before_sending(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-4-5'));
        $options = new GenerationOptions(seed: 7);

        $this->expectException(UnsupportedGenerationOptionException::class);
        $this->expectExceptionMessage(
            'Provider "anthropic" does not support the generation option "seed". '
            . 'Remove it from GenerationOptions for this provider.',
        );
        $provider->toPayload($this->request($options));
    }

    // ── Gemini ──────────────────────────────────────────────────────────────

    public function test_gemini_no_options_payload_unchanged(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-2.0-flash'));
        $payload = $provider->toPayload($this->request(null));

        $this->assertArrayNotHasKey('generationConfig', $payload);
    }

    public function test_gemini_maps_into_generation_config(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-2.0-flash'));
        $options = new GenerationOptions(temperature: 0.4, maxTokens: 50, topP: 0.7, stop: ['X'], seed: 3);
        $payload = $provider->toPayload($this->request($options));

        $this->assertSame([
            'temperature' => 0.4,
            'maxOutputTokens' => 50,
            'topP' => 0.7,
            'stopSequences' => ['X'],
            'seed' => 3,
        ], $payload['generationConfig']);
    }

    public function test_gemini_merges_generation_config_with_response_schema(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-2.0-flash'));
        $format = ResponseFormat::jsonSchema('person', [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
            'required' => ['name'],
        ]);
        $request = new InternalRequest(
            messages: [InternalMessage::user('hi')],
            responseFormat: $format,
            options: new GenerationOptions(temperature: 0.1),
        );
        $payload = $provider->toPayload($request);

        $this->assertSame('application/json', $payload['generationConfig']['responseMimeType']);
        $this->assertArrayHasKey('responseJsonSchema', $payload['generationConfig']);
        $this->assertSame(0.1, $payload['generationConfig']['temperature']);
    }

    // ── Cohere ──────────────────────────────────────────────────────────────

    public function test_cohere_no_options_payload_unchanged(): void
    {
        $provider = new CohereProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'command-r-plus'));
        $payload = $provider->toPayload($this->request(null));

        $this->assertSame(['model', 'messages'], array_keys($payload));
    }

    public function test_cohere_maps_all_fields(): void
    {
        $provider = new CohereProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'command-r-plus'));
        $options = new GenerationOptions(temperature: 0.6, maxTokens: 300, topP: 0.95, stop: ['END'], seed: 42);
        $payload = $provider->toPayload($this->request($options));

        $this->assertSame(0.6, $payload['temperature']);
        $this->assertSame(300, $payload['max_tokens']);
        $this->assertSame(0.95, $payload['p']);
        $this->assertSame(['END'], $payload['stop_sequences']);
        $this->assertSame(42, $payload['seed']);
    }
}
