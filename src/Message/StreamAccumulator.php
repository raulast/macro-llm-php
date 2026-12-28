<?php

declare(strict_types=1);

namespace MacroLLM\Message;

use MacroLLM\Tool\ToolCall;
use MacroLLM\Tool\ToolWire;

/**
 * Assembles tool-call fragments across the SSE events of one stream.
 *
 * Providers stay stateless: `parseStreamEvent` only reports each fragment on `StreamChunk::$toolCallDeltas`.
 * `MacroLLM::stream()` creates one of these per call and folds every fragment into it as chunks arrive, so
 * two concurrent streams on the same provider instance never share accumulation state.
 */
final class StreamAccumulator
{
    /** @var array<int, array{id: string|null, name: string|null, arguments: string|array<string, mixed>}> */
    private array $calls = [];

    /** Fragments are keyed by the index the provider assigns (stable per tool call within one stream). */
    public function fragment(int $index, ?string $id, ?string $name, string $argumentsDelta): void
    {
        if (!isset($this->calls[$index])) {
            $this->calls[$index] = ['id' => null, 'name' => null, 'arguments' => ''];
        }

        if ($id !== null) {
            $this->calls[$index]['id'] = $id;
        }
        if ($name !== null) {
            $this->calls[$index]['name'] = $name;
        }
        $this->calls[$index]['arguments'] .= $argumentsDelta;
    }

    public function hasToolCalls(): bool
    {
        return $this->toolCalls() !== [];
    }

    /** @return ToolCall[] */
    public function toolCalls(): array
    {
        ksort($this->calls);

        // Only fragments of a block that started as a client tool call (it carries a name) are tool calls.
        // Argument fragments of a server tool block (e.g. Anthropic web_search's query) have none: they run on the
        // provider's side and must never be executed by the Agent.
        $named = array_filter($this->calls, static fn (array $c): bool => $c['name'] !== null && $c['name'] !== '');

        return array_values(array_map(
            fn(array $c): ToolCall => new ToolCall(
                id: $c['id'] ?? uniqid('tc_', true),
                name: $c['name'] ?? '',
                arguments: ToolWire::arguments($c['arguments']),
            ),
            $named,
        ));
    }
}
