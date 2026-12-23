<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

/**
 * A {@see \MacroLLM\Message\GenerationOptions} value is out of range or malformed.
 *
 * Raised at construction, before the value ever reaches a request or a provider payload.
 */
final class InvalidGenerationOptionsException extends MacroLLMException
{
}
