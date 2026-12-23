<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

/**
 * A provider cannot honour a {@see \MacroLLM\Message\GenerationOptions} field — e.g. Anthropic has no `seed`.
 *
 * Raised before anything is sent, so an option is never silently dropped on the wire.
 */
final class UnsupportedGenerationOptionException extends MacroLLMException
{
    public function __construct(
        public readonly string $providerName,
        public readonly string $option,
    ) {
        parent::__construct(sprintf(
            'Provider "%s" does not support the generation option "%s". Remove it from GenerationOptions for '
            . 'this provider.',
            $providerName,
            $option,
        ));
    }
}
