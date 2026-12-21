<?php

declare(strict_types=1);

namespace MacroLLM\Decision;

final class DecisionResponse
{
    /** @param array<string, Answer> $answers */
    public function __construct(
        public readonly array $answers,
        public readonly int $inputTokens = 0,
    ) {}

    public function answer(string $name): Answer
    {
        return $this->answers[$name]
            ?? throw new \OutOfBoundsException("No answer named \"{$name}\" in this decision response.");
    }

    /** @return array<string, Answer> */
    public function answers(): array
    {
        return $this->answers;
    }
}
