<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Agent\AgentStep;
use MacroLLM\Agent\AgentStepType;
use MacroLLM\Approval\Decision;
use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Exception\MaxToolIterationsException;
use MacroLLM\Exception\ToolApprovalRequiredException;
use MacroLLM\MacroLLM;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;

/** S2/T2b — Agent::stream() runs the same tool loop as run() while streaming. */
final class AgentStreamTest extends TestCase
{
    private function sseText(string ...$deltas): string
    {
        $events = [];
        foreach ($deltas as $delta) {
            $events[] = 'data: {"choices":[{"delta":{"content":' . json_encode($delta) . '},"finish_reason":null}]}';
        }
        $events[] = 'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}';
        $events[] = 'data: [DONE]';

        return implode("\n\n", $events) . "\n\n";
    }

    private function sseToolCall(string $name, array $args, string $id = 'tc_1'): string
    {
        $argsJson = json_encode($args ?: new \stdClass());

        return implode("\n\n", [
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"id":"' . $id . '","function":{"name":"' . $name . '","arguments":' . json_encode($argsJson) . '}}]}}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}',
            'data: [DONE]',
        ]) . "\n\n";
    }

    private function sseResponse(string $sse): Response
    {
        return new Response(200, ['Content-Type' => 'text/event-stream'], $sse);
    }

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    private function makeLLM(array $guzzleQueue): MacroLLM
    {
        $tools = new ToolRegistry();
        $skills = new SkillRegistry($tools);

        $this->history = [];

        $stack = HandlerStack::create(new MockHandler($guzzleQueue));
        $stack->push(\GuzzleHttp\Middleware::history($this->history));

        $providerConfig = new ProviderConfig(
            apiKey: 'test-key',
            defaultModel: 'gpt-4o',
            baseUrl: 'http://fake-openai.test',
        );
        // Config needs its own copy so CostCalculator (which reads the model via Config::provider()) can find it.
        $config = new Config(providers: ['openai' => $providerConfig], defaultProvider: 'openai');
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($providerConfig));

        return new MacroLLM($config, $providers, $tools, $skills, httpHandlerFactory: fn () => $stack);
    }

    /** @return array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private function requestHistory(): array
    {
        return $this->history;
    }

    /** @return StreamChunk[] */
    private function collect(\Generator $gen): array
    {
        return iterator_to_array($gen, false);
    }

    public function test_no_tools_streams_text_then_final_response_matching_run(): void
    {
        $llmStream = $this->makeLLM([$this->sseResponse($this->sseText('Hello', ' world'))]);
        $chunks = $this->collect($llmStream->agent(new AgentConfig(provider: 'openai'))->stream('Hi'));

        $final = end($chunks);
        $this->assertTrue($final->finished);
        $this->assertSame('Hello world', $final->response->content);

        $textDeltas = array_filter($chunks, fn (StreamChunk $c) => !$c->finished);
        $this->assertSame('Hello world', implode('', array_map(fn (StreamChunk $c) => $c->delta, $textDeltas)));
    }

    public function test_one_tool_round_executes_tool_and_streams_second_turn(): void
    {
        $executedWith = null;
        $toolDef = new ToolDefinition(
            name: 'get_weather',
            description: 'Get weather',
            parameters: ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']],
            callable: function (array $args) use (&$executedWith): string {
                $executedWith = $args;
                return 'sunny, 24C';
            },
        );

        $llmStream = $this->makeLLM([
            $this->sseResponse($this->sseToolCall('get_weather', ['city' => 'Bogota'])),
            $this->sseResponse($this->sseText('It is sunny.')),
        ]);

        $chunks = $this->collect($llmStream->agent(new AgentConfig(
            provider: 'openai',
            tools: [$toolDef],
        ))->stream('What is the weather in Bogota?'));

        $this->assertSame(['city' => 'Bogota'], $executedWith);

        $final = end($chunks);
        $this->assertTrue($final->finished);
        $this->assertSame('It is sunny.', $final->response->content);

        // request body for the second turn carries the assistant tool_call message and the tool result message.
        $history = $this->requestHistory();
        $secondTurnBody = json_decode((string) $history[1]['request']->getBody(), true);
        $messages = $secondTurnBody['messages'];
        $assistantMsg = array_values(array_filter($messages, fn ($m) => $m['role'] === 'assistant'))[0];
        $this->assertArrayHasKey('tool_calls', $assistantMsg);
        $toolMsg = array_values(array_filter($messages, fn ($m) => $m['role'] === 'tool'))[0];
        $this->assertSame('sunny, 24C', $toolMsg['content']);
    }

    public function test_two_parallel_tool_calls_in_one_turn(): void
    {
        $called = [];
        $toolDef = new ToolDefinition(
            name: 'get_weather',
            description: 'Get weather',
            parameters: ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
            callable: function (array $args) use (&$called): string {
                $called[] = $args['city'];
                return 'sunny';
            },
        );

        $sse = implode("\n\n", [
            'data: {"choices":[{"delta":{"tool_calls":['
                . '{"index":0,"id":"call_1","function":{"name":"get_weather","arguments":"{\\"city\\":\\"Bogota\\"}"}},'
                . '{"index":1,"id":"call_2","function":{"name":"get_weather","arguments":"{\\"city\\":\\"Lima\\"}"}}'
                . ']}}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}',
            'data: [DONE]',
        ]) . "\n\n";

        $llmStream = $this->makeLLM([
            $this->sseResponse($sse),
            $this->sseResponse($this->sseText('Both checked.')),
        ]);

        $chunks = $this->collect($llmStream->agent(new AgentConfig(
            provider: 'openai',
            tools: [$toolDef],
        ))->stream('weather in Bogota and Lima?'));

        $this->assertSame(['Bogota', 'Lima'], $called);
        $this->assertSame('Both checked.', end($chunks)->response->content);
    }

    public function test_only_the_last_chunk_is_finished(): void
    {
        $toolDef = new ToolDefinition(
            name: 'echo_tool',
            description: 'Echo',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn () => 'echoed',
        );

        $llmStream = $this->makeLLM([
            $this->sseResponse($this->sseToolCall('echo_tool', [])),
            $this->sseResponse($this->sseText('Done.')),
        ]);

        $chunks = $this->collect($llmStream->agent(new AgentConfig(
            provider: 'openai',
            tools: [$toolDef],
        ))->stream('Echo'));

        $finishedFlags = array_map(fn (StreamChunk $c) => $c->finished, $chunks);
        $this->assertSame(array_fill(0, count($chunks) - 1, false), array_slice($finishedFlags, 0, -1));
        $this->assertTrue(end($finishedFlags));
    }

    public function test_max_iterations_exceeded_throws_same_exception_as_run(): void
    {
        $toolDef = new ToolDefinition(
            name: 'loop_tool',
            description: 'Loop tool',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn () => 'result',
        );

        $llmStream = $this->makeLLM([
            $this->sseResponse($this->sseToolCall('loop_tool', [], 'tc_1')),
            $this->sseResponse($this->sseToolCall('loop_tool', [], 'tc_2')),
        ]);

        $agent = $llmStream->agent(new AgentConfig(
            provider: 'openai',
            tools: [$toolDef],
            maxIterations: 1,
        ));

        $this->expectException(MaxToolIterationsException::class);

        foreach ($agent->stream('Run forever') as $chunk) {
            // drain
        }
    }

    /** S5/T5b — closes the T5 not-done note: a streamed agent run now has a non-null cost. */
    public function test_run_cost_is_nonnull_after_two_streamed_turns(): void
    {
        $toolDef = new ToolDefinition(
            name: 'get_weather',
            description: 'Get weather',
            parameters: ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']],
            callable: fn (array $args): string => 'sunny',
        );

        $firstTurn = implode("\n\n", [
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"id":"tc_1","function":{"name":"get_weather","arguments":"{\"city\":\"Bogota\"}"}}]}}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}],"usage":{"prompt_tokens":12,"completion_tokens":3,"total_tokens":15}}',
            'data: [DONE]',
        ]) . "\n\n";

        $secondTurn = implode("\n\n", [
            'data: {"choices":[{"delta":{"content":"It is sunny."},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}],"usage":{"prompt_tokens":20,"completion_tokens":4,"total_tokens":24}}',
            'data: [DONE]',
        ]) . "\n\n";

        $llmStream = $this->makeLLM([
            $this->sseResponse($firstTurn),
            $this->sseResponse($secondTurn),
        ]);

        $agent = $llmStream->agent(new AgentConfig(provider: 'openai', tools: [$toolDef]));
        $this->collect($agent->stream('What is the weather in Bogota?'));

        $cost = $agent->lastRunCost();
        $this->assertNotNull($cost);
        // gpt-4o 2.50/10 per 1M: turn1 (12*2.50+3*10)/1e6 = 0.00006; turn2 (20*2.50+4*10)/1e6 = 0.00009
        $this->assertEqualsWithDelta(0.00015, $cost->total, 1e-9);
    }

    public function test_approval_denial_without_approver_throws_same_exception_as_run(): void
    {
        $toolDef = new ToolDefinition(
            name: 'dangerous_tool',
            description: 'Dangerous',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn () => 'done',
            requiresApproval: true,
        );

        $llmStream = $this->makeLLM([
            $this->sseResponse($this->sseToolCall('dangerous_tool', [])),
        ]);

        $agent = $llmStream->agent(new AgentConfig(
            provider: 'openai',
            tools: [$toolDef],
        ));

        $this->expectException(ToolApprovalRequiredException::class);

        foreach ($agent->stream('Do the dangerous thing') as $chunk) {
            // drain
        }
    }

    public function test_approval_denied_decision_yields_error_result_and_continues(): void
    {
        $toolDef = new ToolDefinition(
            name: 'dangerous_tool',
            description: 'Dangerous',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn () => 'done',
            requiresApproval: true,
        );

        $llmStream = $this->makeLLM([
            $this->sseResponse($this->sseToolCall('dangerous_tool', [])),
            $this->sseResponse($this->sseText('Could not run it.')),
        ]);

        $agent = $llmStream->agent(new AgentConfig(
            provider: 'openai',
            tools: [$toolDef],
            approveToolCalls: fn () => Decision::Reject,
        ));

        $chunks = $this->collect($agent->stream('Do the dangerous thing'));
        $final = end($chunks);
        $this->assertSame('Could not run it.', $final->response->content);
    }

    public function test_memory_receives_the_same_messages_as_run(): void
    {
        $toolDef = new ToolDefinition(
            name: 'get_weather',
            description: 'Get weather',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn () => 'sunny',
        );

        $memory = new \MacroLLM\Agent\Memory\InMemoryMemory();

        $llmStream = $this->makeLLM([
            $this->sseResponse($this->sseToolCall('get_weather', [])),
            $this->sseResponse($this->sseText('It is sunny.')),
        ]);

        $this->collect($llmStream->agent(new AgentConfig(
            provider: 'openai',
            tools: [$toolDef],
            memory: $memory,
        ))->stream('weather?'));

        $roles = array_map(fn ($m) => $m->role->value, $memory->getHistory());
        $this->assertSame(['assistant', 'tool', 'assistant'], $roles);
    }

    public function test_on_step_receives_same_step_sequence_types_as_run(): void
    {
        $toolDef = new ToolDefinition(
            name: 'echo_tool',
            description: 'Echo',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn () => 'echo_result',
        );

        $llmStream = $this->makeLLM([
            $this->sseResponse($this->sseToolCall('echo_tool', [])),
            $this->sseResponse($this->sseText('Done with tool.')),
        ]);

        $steps = [];
        $agent = $llmStream->agent(new AgentConfig(
            provider: 'openai',
            tools: [$toolDef],
            onStep: function (AgentStep $step) use (&$steps): void {
                $steps[] = $step;
            },
        ));

        $this->collect($agent->stream('Echo this'));

        $types = array_map(fn (AgentStep $s) => $s->type, $steps);
        $this->assertSame([
            AgentStepType::LlmResponse,
            AgentStepType::ToolCall,
            AgentStepType::ToolResult,
            AgentStepType::FinalResponse,
        ], $types);
    }
}
