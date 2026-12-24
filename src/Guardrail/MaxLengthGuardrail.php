<?php

declare(strict_types=1);

namespace MacroLLM\Guardrail;

/** Trips when the text under inspection (user text on Input, assistant content on Output) exceeds `$maxLength`. */
final class MaxLengthGuardrail implements GuardrailInterface
{
    public function __construct(
        private readonly int $maxLength,
        private readonly string $guardrailName = 'max-length',
    ) {}

    public function name(): string
    {
        return $this->guardrailName;
    }

    public function check(GuardrailInput $input): GuardrailResult
    {
        $text = $this->textOf($input);
        $length = $text === null ? 0 : strlen($text);

        if ($length <= $this->maxLength) {
            return GuardrailResult::pass();
        }

        return GuardrailResult::trip(
            sprintf('text length %d exceeds the maximum of %d', $length, $this->maxLength),
            ['length' => $length, 'maxLength' => $this->maxLength],
        );
    }

    private function textOf(GuardrailInput $input): ?string
    {
        if ($input->stage === GuardrailStage::Input) {
            return $input->latestUserText;
        }

        $content = $input->response?->content;

        return is_string($content) ? $content : null;
    }
}
