<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Message;

use MacroLLM\Message\GenerationOptions;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Tests\TestCase;

/**
 * The Agent tool loop builds every turn after the first with appended() (and callers rebuild with
 * withMessages()). If either dropped the options, temperature/max_tokens/seed would silently stop being sent
 * from the second turn on — and no first-turn payload test would notice.
 */
final class InternalRequestOptionsCarryTest extends TestCase
{
    private function request(): InternalRequest
    {
        return new InternalRequest(
            messages: [InternalMessage::user('hi')],
            options: new GenerationOptions(temperature: 0.2, maxTokens: 64, seed: 7),
        );
    }

    public function test_appended_keeps_the_generation_options(): void
    {
        $next = $this->request()->appended(InternalMessage::assistant('hello'));

        $this->assertNotNull($next->options);
        $this->assertSame(0.2, $next->options->temperature);
        $this->assertSame(64, $next->options->maxTokens);
        $this->assertSame(7, $next->options->seed);
        $this->assertCount(2, $next->messages);
    }

    public function test_with_messages_keeps_the_generation_options(): void
    {
        $next = $this->request()->withMessages([InternalMessage::user('other')]);

        $this->assertSame($this->request()->options?->seed, $next->options?->seed);
        $this->assertSame(0.2, $next->options?->temperature);
    }
}
