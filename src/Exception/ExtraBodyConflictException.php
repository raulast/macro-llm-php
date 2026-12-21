<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

/**
 * A provider's `extra_body` names a field the package already builds (`model`, `messages`, `tools`, ...), or names
 * `reasoning_effort` while the dedicated option is also set.
 *
 * Raised before any request is sent, and never a reason to hop to a fallback provider: it is a configuration error.
 */
final class ExtraBodyConflictException extends MacroLLMException
{
    public function __construct(
        public readonly string $providerName,
        public readonly string $field,
    ) {
        parent::__construct(sprintf(
            'Provider "%s": extra_body field "%s" collides with a field the package builds. '
            . 'Remove it from extra_body or use the dedicated option.',
            $providerName,
            $field,
        ));
    }
}
