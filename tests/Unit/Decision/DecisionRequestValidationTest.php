<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Decision;

use MacroLLM\Decision\DecisionRequest;
use MacroLLM\Decision\Question;
use MacroLLM\Exception\DecisionValidationException;
use MacroLLM\Tests\TestCase;

/**
 * Validation mirrors the server rules measured live against Ollama SystemOne (odd/tasks/ollama-local-support.md
 * L6): 1-64 questions, non-empty instructions, choice criteria as a non-empty option-key map, score criteria as
 * 2-10 levels. Every rule must reject BEFORE any request is built, which this test proves by never needing an
 * HTTP mock at all — construction throws.
 */
final class DecisionRequestValidationTest extends TestCase
{
    public function test_zero_questions_is_rejected(): void
    {
        $this->expectException(DecisionValidationException::class);
        $this->expectExceptionMessage('questions must contain 1-64 fields, got 0.');
        new DecisionRequest(state: [], questions: []);
    }

    public function test_one_question_is_accepted(): void
    {
        $request = new DecisionRequest(state: [], questions: ['a' => Question::noul('A?')]);
        $this->assertCount(1, $request->questions);
    }

    public function test_sixty_four_questions_is_accepted(): void
    {
        $questions = [];
        for ($i = 0; $i < 64; $i++) {
            $questions["q{$i}"] = Question::noul('Q?');
        }
        $request = new DecisionRequest(state: [], questions: $questions);
        $this->assertCount(64, $request->questions);
    }

    public function test_sixty_five_questions_is_rejected(): void
    {
        $questions = [];
        for ($i = 0; $i < 65; $i++) {
            $questions["q{$i}"] = Question::noul('Q?');
        }
        $this->expectException(DecisionValidationException::class);
        $this->expectExceptionMessage('questions must contain 1-64 fields, got 65.');
        new DecisionRequest(state: [], questions: $questions);
    }

    public function test_empty_instructions_is_rejected(): void
    {
        $this->expectException(DecisionValidationException::class);
        $this->expectExceptionMessage('question "fraud": instructions must be a nonempty string.');
        new DecisionRequest(state: [], questions: ['fraud' => Question::noul('')]);
    }

    public function test_empty_choice_criteria_is_rejected(): void
    {
        $this->expectException(DecisionValidationException::class);
        $this->expectExceptionMessage('question "approve": choice criteria must map option keys to descriptions or null.');
        new DecisionRequest(state: [], questions: ['approve' => Question::choice('Approve?', [])]);
    }

    public function test_choice_criteria_with_a_non_string_value_is_rejected(): void
    {
        $this->expectException(DecisionValidationException::class);
        $this->expectExceptionMessage('question "approve": choice criteria must map option keys to descriptions or null.');
        new DecisionRequest(state: [], questions: ['approve' => Question::choice('Approve?', ['yes' => 1])]);
    }

    public function test_one_score_level_is_rejected(): void
    {
        $this->expectException(DecisionValidationException::class);
        $this->expectExceptionMessage('question "risk": score criteria must be an array of 2-10 levels.');
        new DecisionRequest(state: [], questions: ['risk' => Question::score('Risk', ['low'])]);
    }

    public function test_two_score_levels_is_accepted(): void
    {
        $request = new DecisionRequest(state: [], questions: ['risk' => Question::score('Risk', ['low', 'high'])]);
        $this->assertCount(1, $request->questions);
    }

    public function test_ten_score_levels_is_accepted(): void
    {
        $levels = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'];
        $request = new DecisionRequest(state: [], questions: ['risk' => Question::score('Risk', $levels)]);
        $this->assertCount(1, $request->questions);
    }

    public function test_eleven_score_levels_is_rejected(): void
    {
        $levels = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k'];
        $this->expectException(DecisionValidationException::class);
        $this->expectExceptionMessage('question "risk": score criteria must be an array of 2-10 levels.');
        new DecisionRequest(state: [], questions: ['risk' => Question::score('Risk', $levels)]);
    }
}
