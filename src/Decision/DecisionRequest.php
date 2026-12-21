<?php

declare(strict_types=1);

namespace MacroLLM\Decision;

use MacroLLM\Exception\DecisionValidationException;

/**
 * A request to a decision-capable model: the current state and the questions asked about it.
 *
 * Validated at construction, before any provider sees it, so an invalid request never spends a
 * request — the server (Ollama SystemOne) would otherwise reject it with HTTP 400.
 */
final class DecisionRequest
{
    /**
     * @param array<string, mixed>     $state
     * @param array<string, Question>  $questions
     */
    public function __construct(
        public readonly array $state,
        public readonly array $questions,
    ) {
        $count = count($questions);
        if ($count < 1 || $count > 64) {
            throw DecisionValidationException::questionCount($count);
        }

        foreach ($questions as $name => $question) {
            if (!is_string($name) || $name === '') {
                throw DecisionValidationException::emptyQuestionName();
            }

            if ($question->instructions === '') {
                throw DecisionValidationException::emptyInstructions($name);
            }

            if ($question->type === 'choice') {
                $criteria = $question->criteria;
                if (!is_array($criteria) || $criteria === [] || !self::isChoiceCriteria($criteria)) {
                    throw DecisionValidationException::invalidChoiceCriteria($name);
                }
            }

            if ($question->type === 'score') {
                $levels = $question->criteria;
                if (!is_array($levels) || !array_is_list($levels) || !self::isScoreLevels($levels)) {
                    throw DecisionValidationException::invalidScoreLevels($name);
                }
            }
        }
    }

    /** @param array<mixed, mixed> $criteria */
    private static function isChoiceCriteria(array $criteria): bool
    {
        foreach ($criteria as $key => $value) {
            if (!is_string($key) || $key === '' || !(is_string($value) || $value === null)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<mixed> $levels */
    private static function isScoreLevels(array $levels): bool
    {
        $count = count($levels);
        if ($count < 2 || $count > 10) {
            return false;
        }

        foreach ($levels as $level) {
            if (!is_string($level) || $level === '') {
                return false;
            }
        }

        return true;
    }
}
