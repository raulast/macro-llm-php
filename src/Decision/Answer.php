<?php

declare(strict_types=1);

namespace MacroLLM\Decision;

/**
 * One answered question. Only the properties matching `$type` are populated; the rest stay null.
 */
final class Answer
{
    /**
     * @param array<string, float>|null $probabilities choice: option key => probability; score: level index => probability
     * @param array<int, string>|null   $legend         score: level index => level name
     */
    public function __construct(
        public readonly string $type,
        public readonly ?string $choice = null,
        public readonly ?array $probabilities = null,
        public readonly ?float $confidence = null,
        public readonly ?float $score = null,
        public readonly ?array $legend = null,
        public readonly ?float $noul = null,
    ) {}
}
