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
    ) {}
}
