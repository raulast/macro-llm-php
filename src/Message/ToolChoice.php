<?php

declare(strict_types=1);

namespace MacroLLM\Message;

use MacroLLM\Exception\InvalidGenerationOptionsException;

/**
 * Uniform tool-call forcing control across providers (S1): `auto`, `required` (any tool), `none`, or one
 * named tool. Each provider maps these to its own wire shape in its `toPayload()`.
 */
final class ToolChoice
{
    private function __construct(
        public readonly string $type,
        public readonly ?string $toolName = null,
    ) {
    }

    public static function auto(): self
    {
        return new self('auto');
    }

    public static function required(): self
    {
        return new self('required');
    }

    public static function none(): self
    {
        return new self('none');
    }

    public static function tool(string $name): self
    {
        if ($name === '') {
            throw new InvalidGenerationOptionsException('ToolChoice::tool() requires a non-empty tool name.');
        }

        return new self('tool', $name);
    }
}
