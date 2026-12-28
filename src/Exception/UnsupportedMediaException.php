<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

/**
 * Raised before a request is sent when a provider has no wire mapping for a media
 * {@see \MacroLLM\Message\ContentPart} (e.g. Anthropic has no audio input; Cohere has no media
 * mapping at all). Unsupported media must never be silently dropped from the payload.
 */
final class UnsupportedMediaException extends MacroLLMException
{
    public static function forAudio(string $providerName): self
    {
        return new self(sprintf('Provider "%s" does not support audio input.', $providerName));
    }

    public static function forImage(string $providerName): self
    {
        return new self(sprintf('Provider "%s" does not support image input.', $providerName));
    }

    public static function forDocument(string $providerName): self
    {
        return new self(sprintf('Provider "%s" does not support document input.', $providerName));
    }

    public static function forMimeType(string $providerName, string $mimeType): self
    {
        return new self(sprintf('Provider "%s" does not support document input of type "%s".', $providerName, $mimeType));
    }
}
