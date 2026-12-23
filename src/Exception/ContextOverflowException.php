<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

/**
 * Thrown when the protected minimum (system messages, the latest user turn, and any tool pair it
 * depends on) alone exceeds the context budget — there is nothing left to trim.
 */
final class ContextOverflowException extends MacroLLMException
{
}
