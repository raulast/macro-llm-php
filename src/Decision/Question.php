<?php

declare(strict_types=1);

namespace MacroLLM\Decision;

/**
 * One question asked of a decision-capable model: a `choice` picks an option, a `score` picks a level
 * on a named scale, and a `noul` returns a bare 0..1 value with no fixed options.
 */
final class Question
{
    private function __construct(
        public readonly string $type,
        public readonly string $instructions,
        /** @var array<string, string|null>|list<string>|null */
        public readonly ?array $criteria = null,
    ) {}

    /** @param array<string, string|null> $criteria option key => description, or null */
    public static function choice(string $instructions, array $criteria): self
    {
        return new self('choice', $instructions, $criteria);
    }

    /** @param list<string> $levels 2 to 10 level names, lowest first */
    public static function score(string $instructions, array $levels): self
    {
        return new self('score', $instructions, $levels);
    }

    public static function noul(string $instructions): self
    {
        return new self('noul', $instructions, null);
    }
}
