<?php

declare(strict_types=1);

namespace MacroLLM\Message;

final class StreamChunk
{
    public function __construct(
        public readonly string $delta,
        public readonly int $index,
        public readonly bool $finished = false,
        public readonly ?InternalResponse $response = null,
        /**
         * Tool-call fragments carried by this chunk, in arrival order. One event can carry several (servers such
         * as Ollama send parallel tool calls whole, in a single event), so this is a list, never a single value.
         *
         * @var ToolCallDelta[]
         */
        public readonly array $toolCallDeltas = [],
        /** Usage reported by this event, when the provider attaches it to a stream chunk. Last non-null wins. */
        public readonly ?Usage $usage = null,
        /**
         * Tool results executed for the turn that just ended, in execution order. Carried by a non-finished
         * chunk {@see Agent::stream()} yields right after running a turn's tools, so a frontend-protocol consumer
         * can emit tool-output-available without Agent::stream() otherwise exposing tool execution at all.
         *
         * @var \MacroLLM\Tool\ToolResult[]
         */
        public readonly array $toolResults = [],
        /** Reasoning text fragment carried by this event; separate from `delta` so it never mixes with content. */
        public readonly string $reasoningDelta = '',
        /**
         * One fragment of provider reasoning state (T7b), folded into a {@see ProviderStateAccumulator} by the
         * caller. Known shapes: `['anthropicStart' => ['index' => int, 'block' => array]]`,
         * `['anthropicThinkingDelta' => ['index' => int, 'text' => string]]`,
         * `['anthropicSignatureDelta' => ['index' => int, 'signature' => string]]`,
         * `['geminiFunctionCallSignature' => ['index' => int, 'signature' => string]]`,
         * `['geminiTextSignature' => string]`.
         *
         * @var array<string, mixed>|null
         */
        public readonly ?array $providerStateFragment = null,
        /**
         * Anthropic text content-block index this chunk's `delta` belongs to (T3), so the caller can track
         * each block's [start,end) offset in the concatenated response content for citation assembly. Null for
         * every provider/event that does not carry a block index (tool-call deltas, usage-only events, etc.).
         */
        public readonly ?int $textBlockIndex = null,
        /**
         * One Anthropic `citations_delta` fragment: `['blockIndex' => int, 'citation' => array]`. Appended by
         * the caller to the text block named by `blockIndex`, and converted to a {@see Citation} once that
         * block's final [start,end) offset is known.
         *
         * @var array{blockIndex: int, citation: array<string, mixed>}|null
         */
        public readonly ?array $citationFragment = null,
    ) {}
}
