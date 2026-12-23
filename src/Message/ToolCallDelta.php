<?php

declare(strict_types=1);

namespace MacroLLM\Message;

/** One fragment of a tool call arriving mid-stream, for progress display. */
final class ToolCallDelta
{
    public function __construct(
        public readonly int $index,
        public readonly ?string $id = null,
        public readonly ?string $name = null,
        public readonly string $argumentsDelta = '',
    ) {}
}
