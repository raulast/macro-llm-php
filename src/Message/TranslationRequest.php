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
        private readonly ?MediaFile $media = null,
    ) {}

    /**
     * Accepts anything `MediaFile::from()` accepts (path, base64, or http(s) URL), or a `MediaFile`
     * built directly. `filePath` is '' when `$file` is not a path.
     */
    public static function from(
        MediaFile|string $file,
        ?string $toLanguage = null,
        ?string $language = null,
        ?string $model = null,
        ?MediaPolicy $policy = null,
    ): self {
        $media    = $file instanceof MediaFile ? $file : MediaFile::from($file, policy: $policy);
        $filePath = $media->localPath() ?? '';

        return new self($filePath, $toLanguage, $language, $model, $media);
    }

    /** The file to translate, as a `MediaFile`. Built from `$filePath` when constructed the old way. */
    public function media(): MediaFile
    {
        return $this->media ?? MediaFile::fromPath($this->filePath);
    }
}
