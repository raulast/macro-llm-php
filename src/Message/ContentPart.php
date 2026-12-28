<?php

declare(strict_types=1);

namespace MacroLLM\Message;

/**
 * A single content part within a multimodal message.
 * Used in InternalMessage::$content when passing images alongside text.
 */
final class ContentPart
{
    public function __construct(
        public readonly ContentPartType $type,
        public readonly string $value,           // text string | image URL | base64 data
        public readonly ?string $mimeType = null, // required for image_base64
        public readonly string $detail = 'auto', // 'auto'|'low'|'high' for image_url
        public readonly ?MediaFile $media = null, // carries the MediaFile for ImageMedia/Audio/Document parts
        public readonly ?string $title = null,   // document title (Document parts)
        public readonly ?string $context = null, // document context (Document parts)
        public readonly bool $citations = false,  // request citations for this document (Document parts)
    ) {}

    public static function text(string $text): self
    {
        return new self(ContentPartType::Text, $text);
    }

    public static function imageUrl(string $url, string $detail = 'auto'): self
    {
        return new self(ContentPartType::ImageUrl, $url, detail: $detail);
    }

    /**
     * @param string $base64 Raw base64-encoded image data (no data URI prefix)
     * @param string $mimeType e.g. 'image/jpeg', 'image/png'
     */
    public static function imageBase64(string $base64, string $mimeType): self
    {
        return new self(ContentPartType::ImageBase64, $base64, mimeType: $mimeType);
    }

    /**
     * An image carried as a {@see MediaFile}. Each provider decides whether to send it as a URL or
     * base64 depending on what it accepts on the wire.
     */
    public static function image(MediaFile|string $file, ?MediaPolicy $policy = null): self
    {
        return new self(ContentPartType::ImageMedia, '', media: is_string($file) ? MediaFile::from($file, policy: $policy) : $file);
    }

    /**
     * Audio carried as a {@see MediaFile}. Every provider that supports audio input sends it as
     * base64; a provider with no audio mapping throws before sending.
     */
    public static function audio(MediaFile|string $file, ?MediaPolicy $policy = null): self
    {
        return new self(ContentPartType::Audio, '', media: is_string($file) ? MediaFile::from($file, policy: $policy) : $file);
    }

    /**
     * A document (PDF) carried as a {@see MediaFile}. Anthropic and Gemini accept it directly;
     * OpenAI's Chat Completions accept it as a `file` part (fetched locally first if it is a URL);
     * every other provider throws {@see \MacroLLM\Exception\UnsupportedMediaException} before sending.
     * `$title`/`$context` are kept for future use only — no verified wire field carries them (odd/tasks/
     * model-capabilities.md L3). `$citations` requests citation tracking on providers that support it
     * (Anthropic only; rejected before sending elsewhere, and incompatible with structured output on Anthropic).
     */
    public static function document(
        MediaFile|string $file,
        ?string $title = null,
        ?string $context = null,
        bool $citations = false,
        ?MediaPolicy $policy = null,
    ): self {
        return new self(
            ContentPartType::Document,
            '',
            media: is_string($file) ? MediaFile::from($file, policy: $policy) : $file,
            title: $title,
            context: $context,
            citations: $citations,
        );
    }
}
