<?php

declare(strict_types=1);

namespace MacroLLM\Guardrail;

use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\InternalResponse;

/**
 * What a guardrail sees. On {@see GuardrailStage::Input}, `$latestUserText` is the text of the newest user
 * message in `$request` and `$response` is null. On {@see GuardrailStage::Output}, `$response` is the run's final
 * response and `$latestUserText` is null.
 */
final class GuardrailInput
{
    public function __construct(
        public readonly GuardrailStage $stage,
        public readonly InternalRequest $request,
        public readonly ?string $latestUserText = null,
        public readonly ?InternalResponse $response = null,
    ) {}
}
