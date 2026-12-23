<?php

declare(strict_types=1);

namespace MacroLLM\Message;

final class TranslationRequest
{
    public function __construct(
        public readonly string $filePath,
        public readonly ?string $toLanguage = null,
        public readonly ?string $language = null,
        public readonly ?string $model = null,
    ) {}
}
