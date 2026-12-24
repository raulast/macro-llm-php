<?php

declare(strict_types=1);

namespace MacroLLM\Guardrail;

/** Trips when any configured regex matches the text under inspection. Regexes are validated at construction. */
final class DenyPatternGuardrail implements GuardrailInterface
{
    /** @param list<string> $patterns PCRE patterns, e.g. '/\b\d{13,16}\b/' */
    public function __construct(
        private readonly array $patterns,
        private readonly string $guardrailName = 'deny-pattern',
    ) {
        foreach ($patterns as $pattern) {
            if (@preg_match($pattern, '') === false) {
                throw new \InvalidArgumentException("Invalid regex pattern: \"{$pattern}\"");
            }
        }
    }

    public function name(): string
    {
        return $this->guardrailName;
    }

    public function check(GuardrailInput $input): GuardrailResult
    {
        $text = $this->textOf($input);

        if ($text === null) {
            return GuardrailResult::pass();
        }

        foreach ($this->patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return GuardrailResult::trip(
                    "text matches denied pattern \"{$pattern}\"",
                    ['pattern' => $pattern],
                );
            }
        }

        return GuardrailResult::pass();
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
