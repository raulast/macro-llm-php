<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Frontend;

use MacroLLM\Frontend\UiMessageStream;
use MacroLLM\Message\FinishReason;
use MacroLLM\Message\InternalResponse;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Tests\TestCase;

/** T7a — reasoning-start/reasoning-delta/reasoning-end parts, closed before text or tool parts begin. */
final class UiMessageStreamReasoningTest extends TestCase
{
    private function decode(iterable $parts): array
    {
        $out = [];
        foreach ($parts as $part) {
            if ($part === "data: [DONE]\n\n") {
                continue;
            }
            $out[] = json_decode(substr(trim($part), 6), true);
        }

        return $out;
    }

    public function test_reasoning_closes_before_text_starts(): void
    {
        $chunks = [
            new StreamChunk(delta: '', index: 0, reasoningDelta: 'Let me think.'),
            new StreamChunk(delta: 'The answer is 4.', index: 1),
            new StreamChunk(delta: '', index: 2, finished: true, response: new InternalResponse('The answer is 4.', FinishReason::Stop)),
        ];

        $types = array_column($this->decode(UiMessageStream::fromChunks($chunks)->parts()), 'type');

        $this->assertSame(
            ['start', 'start-step', 'reasoning-start', 'reasoning-delta', 'reasoning-end', 'text-start', 'text-delta', 'text-end', 'finish-step', 'finish'],
            $types,
        );
    }

    public function test_reasoning_delta_carries_the_fragment(): void
    {
        $chunks = [
            new StreamChunk(delta: '', index: 0, reasoningDelta: 'piece one'),
            new StreamChunk(delta: '', index: 1, finished: true, response: new InternalResponse(null, FinishReason::Stop)),
        ];

        $parts = $this->decode(UiMessageStream::fromChunks($chunks)->parts());
        $delta = array_values(array_filter($parts, fn ($p) => $p['type'] === 'reasoning-delta'))[0];

        $this->assertSame('piece one', $delta['delta']);
    }

    public function test_reasoning_closes_before_a_tool_call_starts(): void
    {
        $chunks = [
            new StreamChunk(delta: '', index: 0, reasoningDelta: 'deciding which tool...'),
            new StreamChunk(
                delta: '',
                index: 1,
                toolCallDeltas: [new \MacroLLM\Message\ToolCallDelta(index: 0, id: 'tc_1', name: 'get_weather')],
            ),
            new StreamChunk(
                delta: '',
                index: 2,
                finished: true,
                response: new InternalResponse(
                    null,
                    FinishReason::ToolCalls,
                    toolCalls: [new \MacroLLM\Tool\ToolCall(id: 'tc_1', name: 'get_weather', arguments: [])],
                ),
            ),
        ];

        $types = array_column($this->decode(UiMessageStream::fromChunks($chunks)->parts()), 'type');
        $reasoningEndIndex = array_search('reasoning-end', $types, true);
        $toolStartIndex = array_search('tool-input-start', $types, true);

        $this->assertNotFalse($reasoningEndIndex);
        $this->assertNotFalse($toolStartIndex);
        $this->assertLessThan($toolStartIndex, $reasoningEndIndex);
    }
}
