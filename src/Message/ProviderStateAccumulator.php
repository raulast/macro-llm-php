<?php

declare(strict_types=1);

namespace MacroLLM\Message;

/**
 * Assembles provider reasoning-state fragments across the SSE events of one stream (T7b), mirroring
 * {@see StreamAccumulator} for tool calls: providers stay stateless, `parseStreamEvent` only reports each
 * fragment via `StreamChunk::$providerStateFragment`, and `MacroLLM::stream()` folds every fragment here.
 */
final class ProviderStateAccumulator
{
    /** @var array<int, array{type: string, thinking?: string, signature?: string, data?: string}> */
    private array $anthropicBlocks = [];

    /** Raw stream index (same index StreamAccumulator sorts tool calls by) => thoughtSignature. */
    private array $geminiFunctionCallSignatures = [];

    private ?string $geminiTextSignature = null;

    /** @param array<string, mixed> $block */
    public function anthropicStart(int $index, array $block): void
    {
        $type = $block['type'] ?? '';

        if ($type === 'thinking') {
            $this->anthropicBlocks[$index] = [
                'type' => 'thinking',
                'thinking' => $block['thinking'] ?? '',
                'signature' => $block['signature'] ?? '',
            ];
        } elseif ($type === 'redacted_thinking') {
            $this->anthropicBlocks[$index] = ['type' => 'redacted_thinking', 'data' => $block['data'] ?? ''];
        } elseif ($type === 'server_tool_use' || $type === 'web_search_tool_result') {
            // Server tool blocks (S4/L4) are never tool calls to execute: the Agent only acts on `tool_use`
            // blocks. Carried here unchanged and in original order, so the next turn re-sends them exactly as
            // Anthropic requires (encrypted_content must travel back unmodified or 400). This only captures the
            // common case where the block arrives whole at content_block_start; a server_tool_use block whose
            // `input` streams via input_json_delta is not reassembled (parseStreamEvent is stateless and cannot
            // tell that delta apart from an ordinary tool_use argument delta at the same index).
            $this->anthropicBlocks[$index] = $block;
        }
    }

    public function anthropicThinkingDelta(int $index, string $text): void
    {
        if (isset($this->anthropicBlocks[$index])) {
            $this->anthropicBlocks[$index]['thinking'] = ($this->anthropicBlocks[$index]['thinking'] ?? '') . $text;
        }
    }

    public function anthropicSignatureDelta(int $index, string $signature): void
    {
        if (isset($this->anthropicBlocks[$index])) {
            $this->anthropicBlocks[$index]['signature'] = ($this->anthropicBlocks[$index]['signature'] ?? '') . $signature;
        }
    }

    public function geminiFunctionCallSignature(int $index, string $signature): void
    {
        $this->geminiFunctionCallSignatures[$index] = $signature;
    }

    public function geminiTextSignature(string $signature): void
    {
        $this->geminiTextSignature = $signature;
    }

    /** @return array<string, mixed>|null */
    public function toProviderState(): ?array
    {
        $state = [];

        if ($this->anthropicBlocks !== []) {
            ksort($this->anthropicBlocks);
            $state['anthropic'] = array_values($this->anthropicBlocks);
        }

        if ($this->geminiFunctionCallSignatures !== [] || $this->geminiTextSignature !== null) {
            ksort($this->geminiFunctionCallSignatures);
            $state['gemini'] = [
                'functionCalls' => array_values($this->geminiFunctionCallSignatures),
                'text' => $this->geminiTextSignature,
            ];
        }

        return $state !== [] ? $state : null;
    }
}
