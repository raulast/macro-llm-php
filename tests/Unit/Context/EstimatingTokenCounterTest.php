<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Context;

use MacroLLM\Context\EstimatingTokenCounter;
use MacroLLM\Message\ContentPart;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Tests\TestCase;

final class EstimatingTokenCounterTest extends TestCase
{
    public function test_a_single_text_message_is_bytes_over_three_plus_overhead(): void
    {
        $counter = new EstimatingTokenCounter();

        // 16 bytes -> ceil(16/3) = 6 text tokens + 8 overhead = 14
        $messages = [InternalMessage::user('0123456789abcdef')];

        $this->assertSame(14, $counter->count($messages));
    }

    public function test_an_empty_message_list_counts_zero(): void
    {
        $counter = new EstimatingTokenCounter();

        $this->assertSame(0, $counter->count([]));
    }

    public function test_several_messages_sum_their_individual_estimates(): void
    {
        $counter = new EstimatingTokenCounter();

        $messages = [
            InternalMessage::system('abcd'),   // ceil(4/3)=2 + 8 overhead = 10
            InternalMessage::user('abcdefgh'), // ceil(8/3)=3 + 8 overhead = 11
        ];

        $this->assertSame(21, $counter->count($messages));
    }

    public function test_a_media_content_part_counts_as_a_fixed_estimate(): void
    {
        $counter = new EstimatingTokenCounter();

        $withImage = [InternalMessage::userWithParts(
            ContentPart::text('ab'), // ceil(2/3)=1
            ContentPart::imageBase64('irrelevant-bytes', 'image/png'), // fixed 85
        )];

        // 1 (text) + 85 (media) + 8 overhead = 94
        $this->assertSame(94, $counter->count($withImage));
    }

    /**
     * Measured with the real tokenizers (Ollama prompt_tokens, 2026-12-23): the estimate must never fall below
     * them, or a budget meant to protect a small context (laya: 512 tokens) overflows the model anyway.
     * [text, qwen3:0.6b tokens, lfm3:1.7b tokens]
     *
     * @return array<string, array{0: InternalMessage, 1: int}>
     */
    public static function measuredSamples(): array
    {
        $es = str_repeat('Hola, quiero un reembolso de veinte dólares por un producto dañado que recibí ayer en mi casa. ¿Pueden ayudarme con el trámite? ', 6);
        $json = str_repeat('{"order_id": 48213, "items": [{"sku": "A-77", "qty": 2}], "status": "shipped"} ', 6);
        $en = str_repeat('The quick brown fox jumps over the lazy dog while the customer asks about the refund policy for damaged items. ', 6);

        // Real counts + the 7-token per-message template overhead measured on lfm3 (6 on qwen3).
        return [
            'spanish text' => [InternalMessage::user($es), 240 + 7],
            'english text' => [InternalMessage::user($en), 127 + 7],
            'json tool result' => [InternalMessage::tool(\MacroLLM\Tool\ToolResult::ok('call_1', 'lookup', $json)), 217 + 7],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('measuredSamples')]
    public function test_the_estimate_never_undercounts_a_measured_tokenizer(InternalMessage $message, int $measured): void
    {
        $this->assertGreaterThanOrEqual($measured, (new EstimatingTokenCounter())->count([$message]));
    }
}
