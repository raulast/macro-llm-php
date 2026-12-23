<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Context;

use MacroLLM\Context\ContextWindow;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\ResponseFormat;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;

final class ContextWindowTest extends TestCase
{
    public function test_max_tokens_must_be_at_least_one(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ContextWindow(maxTokens: 0);
    }

    public function test_fit_preserves_every_other_request_field(): void
    {
        $tool = new ToolDefinition(
            name: 'noop',
            description: 'does nothing',
            parameters: ['type' => 'object'],
            callable: fn (array $args) => null,
        );
        $format = ResponseFormat::json();

        $request = new InternalRequest(
            messages: [InternalMessage::user('hi')],
            tools: [$tool],
            stream: true,
            responseFormat: $format,
        );

        $window = new ContextWindow(maxTokens: 10_000);

        $fitted = $window->fit($request);

        $this->assertSame($request->tools, $fitted->tools);
        $this->assertTrue($fitted->stream);
        $this->assertSame($format, $fitted->responseFormat);
        $this->assertSame($request->configOverride, $fitted->configOverride);
        $this->assertSame($request->options, $fitted->options);
    }
}
