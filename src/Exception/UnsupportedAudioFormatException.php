<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

/**
 * Ollama's `/v1/audio/speech` only accepts `response_format` "wav" or "pcm" — anything else (mp3,
 * opus, aac, flac, ...) is a 400 on the wire. Refusing before sending beats letting the provider's
 * error surface as an opaque HTTP failure.
 */
final class UnsupportedAudioFormatException extends MacroLLMException
{
    public function __construct(string $providerName, string $format)
    {
        parent::__construct(sprintf(
            'Provider "%s" does not support audio format "%s". Supported formats: wav, pcm.',
            $providerName,
            $format,
        ));
    }
}
