<?php

declare(strict_types=1);

namespace MacroLLM\Contract;

use MacroLLM\Message\TranscriptionResponse;
use MacroLLM\Message\TranslationRequest;

interface TranslationProviderInterface
{
    public function translate(TranslationRequest $request): TranscriptionResponse;
}
