<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use MacroLLM\Config\ProviderConfig;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\CohereProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Tests\TestCase;
use MacroLLM\Tool\ToolDefinition;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Field findings from a local Ollama agent (lfm3:1.7b, Ollama 0.40.19):
 *
 * - A tool declared with `'properties' => []` reached the wire as `"properties":[]`, a JSON list, and Ollama
 *   answered HTTP 400 "Value looks like object, but can't find closing '}' symbol". PHP cannot tell an empty map
 *   from an empty list, so the schema has to be fixed where it is encoded. Every provider wire carries the schema.
 * - `function.arguments` arrives as a JSON string from most OpenAI-compatible servers and as an already-decoded
 *   object from others. Handing an array to json_decode() is a TypeError, so both shapes must be accepted.
 *
 * Assertions read the JSON-encoded payload, because the bug only exists after encoding.
 */
class ToolWireShapesTest extends TestCase
{
    private function noArgTool(): ToolDefinition
    {
        return new ToolDefinition(
            name: 'now',
            description: 'Current time',
            parameters: ['type' => 'object', 'properties' => []],
            callable: fn() => 'noon',
        );
    }

    private function nestedTool(): ToolDefinition
    {
        return new ToolDefinition(
            name: 'search',
            description: 'Search',
            parameters: [
                'type'       => 'object',
                'properties' => [
                    'query'   => ['type' => 'string'],
                    'filters' => ['type' => 'object', 'properties' => []],
                ],
                'required'   => [],
            ],
            callable: fn() => 'ok',
        );
    }

    private function request(ToolDefinition ...$tools): InternalRequest
    {
        return new InternalRequest([InternalMessage::user('hi')], $tools);
    }

    /** @return array<string, array{0: callable(): object}> */
    public static function providers(): array
    {
        return [
            'openai'    => [fn() => new OpenAIProvider(new ProviderConfig('k', 'gpt-4o'))],
            'ollama'    => [fn() => new OllamaProvider(new ProviderConfig(null, 'lfm3:1.7b'))],
            'anthropic' => [fn() => new AnthropicProvider(new ProviderConfig('k', 'claude'))],
            'gemini'    => [fn() => new GeminiProvider(new ProviderConfig('k', 'gemini-2.0-flash'))],
            'cohere'    => [fn() => new CohereProvider(new ProviderConfig('k', 'command-r'))],
        ];
    }

    #[DataProvider('providers')]
    public function test_an_empty_properties_map_reaches_the_wire_as_a_json_object(callable $make): void
    {
        $json = json_encode($make()->toPayload($this->request($this->noArgTool())), JSON_THROW_ON_ERROR);

        $this->assertStringContainsString('"properties":{}', $json);
        $this->assertStringNotContainsString('"properties":[]', $json);
    }

    #[DataProvider('providers')]
    public function test_a_nested_empty_properties_map_is_an_object_and_the_rest_of_the_schema_is_kept(
        callable $make,
    ): void {
        $json = json_encode($make()->toPayload($this->request($this->nestedTool())), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('"properties":[]', $json);
        $this->assertStringContainsString('"filters":{"type":"object","properties":{}}', $json);
        $this->assertStringContainsString('"query":{"type":"string"}', $json);
        // `required` is a list in JSON Schema: an empty one must stay a list.
        $this->assertStringContainsString('"required":[]', $json);
    }

    #[DataProvider('providers')]
    public function test_the_tool_definition_itself_is_not_mutated(callable $make): void
    {
        $tool = $this->noArgTool();
        $make()->toPayload($this->request($tool));

        $this->assertSame(['type' => 'object', 'properties' => []], $tool->parameters);
    }

    /** @return array<string, array{0: mixed, 1: array<string, mixed>}> */
    public static function argumentShapes(): array
    {
        return [
            'json string'        => ['{"city":"Bogota"}', ['city' => 'Bogota']],
            'decoded object'     => [['city' => 'Bogota'], ['city' => 'Bogota']],
            'empty string'       => ['', []],
            'empty json object'  => ['{}', []],
            'empty decoded'      => [[], []],
            'missing (null)'     => [null, []],
            'invalid json'       => ['{not json', []],
        ];
    }

    #[DataProvider('argumentShapes')]
    public function test_openai_compatible_accepts_arguments_as_string_or_object(mixed $raw, array $expected): void
    {
        $provider = new OllamaProvider(new ProviderConfig(null, 'lfm3:1.7b'));

        $function = ['name' => 'weather'];
        if ($raw !== null) {
            $function['arguments'] = $raw;
        }

        $response = $provider->toResponse([
            'choices' => [[
                'message'       => [
                    'role'       => 'assistant',
                    'content'    => null,
                    'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => $function]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
        ]);

        $this->assertCount(1, $response->toolCalls);
        $this->assertSame('weather', $response->toolCalls[0]->name);
        $this->assertSame($expected, $response->toolCalls[0]->arguments);
    }

    #[DataProvider('argumentShapes')]
    public function test_cohere_accepts_arguments_as_string_or_object(mixed $raw, array $expected): void
    {
        $provider = new CohereProvider(new ProviderConfig('k', 'command-r'));

        $function = ['name' => 'weather'];
        if ($raw !== null) {
            $function['arguments'] = $raw;
        }

        $response = $provider->toResponse([
            'message'       => [
                'role'       => 'assistant',
                'content'    => [],
                'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => $function]],
            ],
            'finish_reason' => 'TOOL_CALL',
        ]);

        $this->assertCount(1, $response->toolCalls);
        $this->assertSame($expected, $response->toolCalls[0]->arguments);
    }
}
