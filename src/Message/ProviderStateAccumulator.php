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
