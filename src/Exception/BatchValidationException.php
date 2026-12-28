<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

/** A batch request violates a provider's own rules (S5/L5), raised before anything is sent. */
final class BatchValidationException extends MacroLLMException
{
}
