<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Agent;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Agent\Memory\InMemoryMemory;
use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Exception\GuardrailTrippedException;
use MacroLLM\Guardrail\CallbackGuardrail;
use MacroLLM\Guardrail\DenyPatternGuardrail;
use MacroLLM\Guardrail\GuardrailInput;
use MacroLLM\Guardrail\GuardrailResult;
use MacroLLM\Guardrail\GuardrailStage;
use MacroLLM\Guardrail\MaxLengthGuardrail;
use MacroLLM\MacroLLM;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Tests\TestCase;

final class AgentGuardrailTest extends TestCase
{
    private function openAIResponseJson(?string $content): string
    {
        return json_encode([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'model' => 'gpt-4o',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => $content],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
        ]);
    }

    /** @param list<Response> $queue @param array<int,mixed> $history */
    private function makeLLM(array $queue, array &$history): MacroLLM
    {
        $mock = new MockHandler($queue);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $config = new Config(defaultProvider: 'openai');
        $providerConfig = new ProviderConfig(
            apiKey: 'test-key',
            defaultModel: 'gpt-4o',
            baseUrl: 'http://fake-openai.test',
        );
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($providerConfig));

        return new MacroLLM($config, $providers, httpHandlerFactory: fn () => $stack);
    }

    public function test_an_input_guardrail_trip_sends_no_request_and_writes_nothing_to_memory(): void
    {
        $history = [];
        $llm = $this->makeLLM([new Response(200, [], $this->openAIResponseJson('ok'))], $history);
        $memory = new InMemoryMemory();

        $guardrail = new CallbackGuardrail('block-all', fn (GuardrailInput $in) => GuardrailResult::trip('nope'));

        $agent = $llm->agent(new AgentConfig(provider: 'openai', memory: $memory, inputGuardrails: [$guardrail]));

        try {
            $agent->run('hello');
            $this->fail('expected GuardrailTrippedException');
        } catch (GuardrailTrippedException $e) {
            $this->assertSame('block-all', $e->guardrailName);
            $this->assertSame(GuardrailStage::Input, $e->stage);
            $this->assertSame('nope', $e->reason);
        }

        $this->assertCount(0, $history);
        $this->assertSame([], $memory->getHistory());
    }

    public function test_an_output_guardrail_trip_throws_and_the_final_message_is_not_in_memory(): void
    {
        $history = [];
        $llm = $this->makeLLM([new Response(200, [], $this->openAIResponseJson('the forbidden answer'))], $history);
        $memory = new InMemoryMemory();

        $guardrail = new MaxLengthGuardrail(5);

        $agent = $llm->agent(new AgentConfig(provider: 'openai', memory: $memory, outputGuardrails: [$guardrail]));

        $this->expectException(GuardrailTrippedException::class);

        try {
            $agent->run('hello');
        } finally {
            $messages = $memory->getHistory();
            foreach ($messages as $m) {
                $this->assertNotSame('the forbidden answer', $m->content);
            }
        }
    }

    public function test_guardrails_run_in_order_and_the_first_trip_wins(): void
    {
        $history = [];
        $llm = $this->makeLLM([new Response(200, [], $this->openAIResponseJson('ok'))], $history);

        $calledSecond = false;
        $first = new CallbackGuardrail('first', fn () => GuardrailResult::trip('first tripped'));
        $second = new CallbackGuardrail('second', function () use (&$calledSecond) {
            $calledSecond = true;

            return GuardrailResult::pass();
        });

        $agent = $llm->agent(new AgentConfig(provider: 'openai', inputGuardrails: [$first, $second]));

        try {
            $agent->run('hello');
            $this->fail('expected GuardrailTrippedException');
        } catch (GuardrailTrippedException $e) {
            $this->assertSame('first', $e->guardrailName);
        }

        $this->assertFalse($calledSecond);
    }

    public function test_a_run_passes_through_unchanged_when_every_guardrail_passes(): void
    {
        $history = [];
        $llm = $this->makeLLM([new Response(200, [], $this->openAIResponseJson('ok'))], $history);

        $pass = new CallbackGuardrail('pass', fn () => GuardrailResult::pass());

        $agent = $llm->agent(new AgentConfig(
            provider: 'openai',
            inputGuardrails: [$pass],
            outputGuardrails: [$pass],
        ));

        $response = $agent->run('hello');

        $this->assertSame('ok', $response->content);
        $this->assertCount(1, $history);
    }

    public function test_an_exception_thrown_inside_a_guardrail_check_propagates_unchanged(): void
    {
        $history = [];
        $llm = $this->makeLLM([new Response(200, [], $this->openAIResponseJson('ok'))], $history);

        $broken = new CallbackGuardrail('broken', function () {
            throw new \RuntimeException('guardrail internals exploded');
        });

        $agent = $llm->agent(new AgentConfig(provider: 'openai', inputGuardrails: [$broken]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('guardrail internals exploded');

        $agent->run('hello');
    }

    public function test_max_length_guardrail_boundary(): void
    {
        $pass = new MaxLengthGuardrail(5);
        $input = new GuardrailInput(
            stage: GuardrailStage::Input,
            request: new \MacroLLM\Message\InternalRequest(messages: []),
            latestUserText: '12345',
        );
        $this->assertFalse($pass->check($input)->tripped);

        $trip = new MaxLengthGuardrail(5);
        $inputOver = new GuardrailInput(
            stage: GuardrailStage::Input,
            request: new \MacroLLM\Message\InternalRequest(messages: []),
            latestUserText: '123456',
        );
        $this->assertTrue($trip->check($inputOver)->tripped);
    }

    public function test_deny_pattern_guardrail_matches_and_does_not_match(): void
    {
        $guardrail = new DenyPatternGuardrail(['/\b\d{13,16}\b/']);

        $noMatch = new GuardrailInput(
            stage: GuardrailStage::Input,
            request: new \MacroLLM\Message\InternalRequest(messages: []),
            latestUserText: 'hello there',
        );
        $this->assertFalse($guardrail->check($noMatch)->tripped);

        $match = new GuardrailInput(
            stage: GuardrailStage::Input,
            request: new \MacroLLM\Message\InternalRequest(messages: []),
            latestUserText: 'my card is 4111111111111111',
        );
        $this->assertTrue($guardrail->check($match)->tripped);
    }

    public function test_deny_pattern_guardrail_validates_regex_at_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DenyPatternGuardrail(['/unterminated(']);
    }

    public function test_agent_config_rejects_non_guardrail_elements(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AgentConfig(inputGuardrails: ['not a guardrail']);
    }
}
