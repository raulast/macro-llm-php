<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\MacroLLM;
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\ToolChoice;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;

/** S1: `toolChoice`/`parallelToolCalls` reach the wire on {@see MacroLLM::stream()} just like {@see MacroLLM::chat()}. */
final class ToolChoiceStreamTest extends TestCase
{
    public function test_stream_carries_tool_choice_in_the_request_body(): void
    {
        $history = [];
        $mock = new MockHandler([new Response(200, [], "data: [DONE]\n\n")]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'qwen3:0.6b', 'base_url' => 'http://ollama.test/v1']],
        ]);

        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama')));
        $tools = new ToolRegistry();
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools), httpHandlerFactory: fn () => $stack);

        $tool = new ToolDefinition('get_weather', 'd', ['type' => 'object', 'properties' => []], fn () => null);

        $request = new InternalRequest(
            messages: [InternalMessage::user('hi')],
            tools: [$tool],
            stream: true,
            options: new GenerationOptions(toolChoice: ToolChoice::none(), parallelToolCalls: false),
        );

        foreach ($llm->stream($request) as $chunk) {
        }

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('none', $body['tool_choice']);
        $this->assertFalse($body['parallel_tool_calls']);
    }
}
