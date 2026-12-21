<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

/**
 * A {@see \MacroLLM\Decision\DecisionRequest} violates the SystemOne decision API contract, caught before
 * anything is sent: a request the server would reject with HTTP 400 is refused at construction instead.
 */
final class DecisionValidationException extends MacroLLMException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    public static function questionCount(int $count): self
    {
        return new self("questions must contain 1-64 fields, got {$count}.");
    }

    public static function emptyQuestionName(): self
    {
        return new self('Every question name must be a non-empty string.');
    }

    public static function emptyInstructions(string $name): self
    {
        return new self("question \"{$name}\": instructions must be a nonempty string.");
    }

    public static function invalidChoiceCriteria(string $name): self
    {
        return new self("question \"{$name}\": choice criteria must map option keys to descriptions or null.");
    }

    public static function invalidScoreLevels(string $name): self
    {
        return new self("question \"{$name}\": score criteria must be an array of 2-10 levels.");
    }
}
