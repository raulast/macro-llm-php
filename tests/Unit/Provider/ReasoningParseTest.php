<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use MacroLLM\Config\ProviderConfig;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OpenAICompatibleProvider;
use MacroLLM\Tests\TestCase;

/** T7a — visible reasoning parsed from realistic non-stream and stream fixtures, per provider. */
final class ReasoningParseTest extends TestCase
{
    // ── OpenAI-compatible (Ollama `reasoning`, DeepSeek-style `reasoning_content`) ──────────────────────────

    public function test_openai_compatible_parses_ollama_style_reasoning_field(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'qwen3'));
        $response = $provider->toResponse([
            'choices' => [['message' => ['content' => 'The answer is 4.', 'reasoning' => 'Let me think...'], 'finish_reason' => 'stop']],
        ]);

        $this->assertSame('Let me think...', $response->reasoning);
        $this->assertSame('The answer is 4.', $response->content);
    }

    public function test_openai_compatible_parses_deepseek_style_reasoning_content_field(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'deepseek-r1'));
        $response = $provider->toResponse([
            'choices' => [['message' => ['content' => 'Answer.', 'reasoning_content' => 'Step by step...'], 'finish_reason' => 'stop']],
        ]);

        $this->assertSame('Step by step...', $response->reasoning);
    }

    public function test_openai_compatible_no_reasoning_field_leaves_reasoning_null(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gpt-4o'));
        $response = $provider->toResponse([
            'choices' => [['message' => ['content' => 'Answer.'], 'finish_reason' => 'stop']],
        ]);

        $this->assertNull($response->reasoning);
    }

    public function test_openai_compatible_stream_reasoning_delta(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'qwen3'));
        $chunk = $provider->parseStreamEvent(
            'data: {"choices":[{"delta":{"reasoning":"thinking..."},"finish_reason":null}]}',
            0,
        );

        $this->assertSame('thinking...', $chunk->reasoningDelta);
        $this->assertSame('', $chunk->delta);
    }

    public function test_openai_compatible_stream_reasoning_content_delta(): void
    {
        $provider = new OpenAICompatibleProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'deepseek-r1'));
        $chunk = $provider->parseStreamEvent(
            'data: {"choices":[{"delta":{"reasoning_content":"more..."},"finish_reason":null}]}',
            0,
        );

        $this->assertSame('more...', $chunk->reasoningDelta);
    }

    // ── Anthropic (thinking blocks with signatures, redacted_thinking) ──────────────────────────────────────

    public function test_anthropic_concatenates_thinking_block_text_and_ignores_redacted(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-6'));
        $response = $provider->toResponse([
            'content' => [
                ['type' => 'thinking', 'thinking' => 'First part. ', 'signature' => 'EqMBCkYICxIM'],
                ['type' => 'redacted_thinking', 'data' => 'encrypted-opaque-blob'],
                ['type' => 'thinking', 'thinking' => 'Second part.', 'signature' => 'AbCd1234'],
                ['type' => 'text', 'text' => 'Final answer.'],
            ],
            'stop_reason' => 'end_turn',
        ]);

        $this->assertSame('First part. Second part.', $response->reasoning);
        $this->assertSame('Final answer.', $response->content);
    }

    public function test_anthropic_empty_thinking_text_is_ignored(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-6'));
        $response = $provider->toResponse([
            'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
                ['type' => 'text', 'text' => 'Answer.'],
            ],
            'stop_reason' => 'end_turn',
        ]);

        $this->assertNull($response->reasoning);
    }

    public function test_anthropic_stream_thinking_delta(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-6'));
        $chunk = $provider->parseStreamEvent(
            'data: {"type":"content_block_delta","index":0,"delta":{"type":"thinking_delta","thinking":"reasoning piece"}}',
            0,
        );

        $this->assertSame('reasoning piece', $chunk->reasoningDelta);
        $this->assertSame('', $chunk->delta);
    }

    public function test_anthropic_stream_signature_delta_carries_provider_state_not_reasoning_text(): void
    {
        $provider = new AnthropicProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'claude-sonnet-5-6'));
        $chunk = $provider->parseStreamEvent(
            'data: {"type":"content_block_delta","index":0,"delta":{"type":"signature_delta","signature":"EqMB"}}',
            0,
        );

        // A signature is opaque reasoning STATE (T7b), not reasoning TEXT: it carries no delta/reasoningDelta,
        // only a providerStateFragment for ProviderStateAccumulator to fold.
        $this->assertSame('', $chunk->delta);
        $this->assertSame('', $chunk->reasoningDelta);
        $this->assertSame(['anthropicSignatureDelta' => ['index' => 0, 'signature' => 'EqMB']], $chunk->providerStateFragment);
    }

    // ── Gemini (thought parts) ────────────────────────────────────────────────────────────────────────────

    public function test_gemini_thought_part_goes_to_reasoning_not_content(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-3.8-flash'));
        $response = $provider->toResponse([
            'candidates' => [[
                'content' => ['parts' => [
                    ['text' => 'Thinking about it...', 'thought' => true],
                    ['text' => 'The final answer.'],
                ]],
                'finishReason' => 'STOP',
            ]],
        ]);

        $this->assertSame('Thinking about it...', $response->reasoning);
        $this->assertSame('The final answer.', $response->content);
        $this->assertStringNotContainsString('Thinking about it', $response->content);
    }

    public function test_gemini_stream_thought_part_goes_to_reasoning_delta(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-3.8-flash'));
        $chunk = $provider->parseStreamEvent(
            'data: {"candidates":[{"content":{"parts":[{"text":"pondering...","thought":true}]}}]}',
            0,
        );

        $this->assertSame('pondering...', $chunk->reasoningDelta);
        $this->assertSame('', $chunk->delta);
    }

    public function test_gemini_stream_mixed_thought_and_text_parts_separate_cleanly(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'k', defaultModel: 'gemini-3.8-flash'));
        $chunk = $provider->parseStreamEvent(
            'data: {"candidates":[{"content":{"parts":[{"text":"thought part","thought":true},{"text":"visible part"}]}}]}',
            0,
        );

        $this->assertSame('thought part', $chunk->reasoningDelta);
        $this->assertSame('visible part', $chunk->delta);
    }
}
