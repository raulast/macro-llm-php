<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Context;

use MacroLLM\Context\EstimatingTokenCounter;
use MacroLLM\Context\TruncateOldestStrategy;
use MacroLLM\Exception\ContextOverflowException;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolCall;
use MacroLLM\Tool\ToolResult;

final class TruncateOldestStrategyTest extends TestCase
{
    private function counter(): EstimatingTokenCounter
    {
        return new EstimatingTokenCounter();
    }

    public function test_returns_input_unchanged_when_it_already_fits(): void
    {
        $strategy = new TruncateOldestStrategy();
        $messages = [InternalMessage::system('sys'), InternalMessage::user('hi')];

        $result = $strategy->fit($messages, 10_000, $this->counter());

        $this->assertSame($messages, $result);
    }

    public function test_keeps_system_messages_and_the_latest_user_message_and_drops_oldest_first(): void
    {
        $strategy = new TruncateOldestStrategy();

        $system = InternalMessage::system('system prompt');
        $old1 = InternalMessage::user(str_repeat('a', 400));
        $old2 = InternalMessage::assistant(str_repeat('b', 400));
        $recent = InternalMessage::user('latest question');

        $messages = [$system, $old1, $old2, $recent];

        // Budget fits system + recent only, not the padding in between.
        $result = $strategy->fit($messages, 40, $this->counter());

        $this->assertSame([$system, $recent], $result);
    }

    public function test_preserves_relative_order_of_kept_messages(): void
    {
        $strategy = new TruncateOldestStrategy();

        $system = InternalMessage::system('sys');
        $oldest = InternalMessage::user(str_repeat('x', 400));
        $mid = InternalMessage::assistant('mid message');
        $recent = InternalMessage::user('latest');

        $messages = [$system, $oldest, $mid, $recent];

        // Kept set = sys (1+8) + mid (4+8) + latest (2+8) = 31 <= 40; with the oldest (134+8) it is 173 > 40.
        // Dropping only the oldest already fits, so "mid" must stay, in order.
        $result = $strategy->fit($messages, 40, $this->counter());

        $this->assertSame([$system, $mid, $recent], $result);
    }

    public function test_never_keeps_a_tool_result_without_its_assistant_tool_calls_message(): void
    {
        $strategy = new TruncateOldestStrategy();

        $toolCall = new ToolCall('tc_1', 'get_weather', ['city' => 'Rosario']);
        $assistantWithCall = InternalMessage::assistant(null, [$toolCall]);
        $toolResult = InternalMessage::tool(ToolResult::ok('tc_1', 'get_weather', 'Sunny'));
        $recent = InternalMessage::user('latest');

        $messages = [$assistantWithCall, $toolResult, $recent];

        $result = $strategy->fit($messages, 10, $this->counter());

        // Both assistant+tool_calls and its tool result are dropped together.
        $this->assertSame([$recent], $result);
    }

    public function test_never_drops_the_tool_result_while_keeping_its_assistant_tool_calls_message(): void
    {
        $strategy = new TruncateOldestStrategy();

        $toolCall = new ToolCall('tc_1', 'get_weather', ['city' => 'Rosario']);
        $assistantWithCall = InternalMessage::assistant(null, [$toolCall]);
        $toolResult = InternalMessage::tool(ToolResult::ok('tc_1', 'get_weather', str_repeat('z', 400)));
        $recent = InternalMessage::user('latest');

        $messages = [$assistantWithCall, $toolResult, $recent];

        // Budget large enough that keeping assistant alone (without the tool result) would
        // technically fit, but the group must be dropped as a whole instead.
        $result = $strategy->fit($messages, 15, $this->counter());

        $this->assertNotContains($assistantWithCall, $result);
        $this->assertNotContains($toolResult, $result);
        $this->assertSame([$recent], $result);
    }

    public function test_throws_context_overflow_exception_when_protected_minimum_exceeds_budget(): void
    {
        // ContextWindow owns the overflow check; verify it here end-to-end with the real strategy.
        $window = new \MacroLLM\Context\ContextWindow(maxTokens: 1, strategy: new TruncateOldestStrategy());

        $request = new \MacroLLM\Message\InternalRequest(messages: [
            InternalMessage::system('a long system prompt that will never fit in one token'),
            InternalMessage::user('latest question'),
        ]);

        $this->expectException(ContextOverflowException::class);
        $this->expectExceptionMessage('exceeds the context budget of 1 tokens');

        $window->fit($request);
    }
}
