<?php

declare(strict_types=1);

namespace MacroLLM\Guardrail;

use MacroLLM\Decision\DecisionRequest;
use MacroLLM\Decision\Question;
use MacroLLM\MacroLLM;

/**
 * Wraps `MacroLLM::decide()` with a single question built via {@see Question::choice()}, {@see Question::noul()}
 * or {@see Question::score()}. Trips when the answer crosses a configured threshold:
 * - choice: the probability the model gives to `$blockChoice` is `>= $threshold`, whichever option it chose.
 *   Not `confidence`: decision models such as laya report it as a separate, much lower measure (measured:
 *   probability 0.81 with confidence 0.29), so thresholding it would almost never trip.
 * - noul/score: the value (`noul` or `score`) is `>= $threshold`.
 */
final class DecisionGuardrail implements GuardrailInterface
{
    public function __construct(
        private readonly MacroLLM $llm,
        private readonly string $provider,
        private readonly Question $question,
        private readonly float $threshold,
        private readonly ?string $blockChoice = null,
        private readonly string $guardrailName = 'decision',
    ) {}

    public function name(): string
    {
        return $this->guardrailName;
    }

    public function check(GuardrailInput $input): GuardrailResult
    {
        $text = $input->stage === GuardrailStage::Input
            ? $input->latestUserText
            : (is_string($input->response?->content) ? $input->response->content : null);

        $response = $this->llm->decide(
            new DecisionRequest(state: ['text' => $text ?? ''], questions: ['decision' => $this->question]),
            provider: $this->provider,
        );
        $answer = $response->answer('decision');

        return match ($this->question->type) {
            'choice' => (($answer->probabilities[$this->blockChoice] ?? 0.0) >= $this->threshold)
                ? GuardrailResult::trip(
                    "probability of \"{$this->blockChoice}\" " . ($answer->probabilities[$this->blockChoice] ?? 0.0)
                        . " >= {$this->threshold}",
                    [
                        'choice' => $answer->choice,
                        'probability' => $answer->probabilities[$this->blockChoice] ?? 0.0,
                        'confidence' => $answer->confidence,
                    ],
                )
                : GuardrailResult::pass(),
            'noul' => ($answer->noul ?? 0.0) >= $this->threshold
                ? GuardrailResult::trip(
                    "noul {$answer->noul} >= {$this->threshold}",
                    ['noul' => $answer->noul],
                )
                : GuardrailResult::pass(),
            'score' => ($answer->score ?? 0.0) >= $this->threshold
                ? GuardrailResult::trip(
                    "score {$answer->score} >= {$this->threshold}",
                    ['score' => $answer->score],
                )
                : GuardrailResult::pass(),
            default => GuardrailResult::pass(),
        };
    }
}
