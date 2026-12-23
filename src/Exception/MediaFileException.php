<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

/**
 * Raised by {@see \MacroLLM\Message\MediaFile} for every rejection: an unreadable path, invalid
 * base64, a disallowed URL scheme, a failed or oversized fetch, or input that `from()` cannot
 * classify as a URL, a file, or base64.
 */
final class MediaFileException extends MacroLLMException
{
    public static function unreadablePath(string $path): self
    {
        return new self(sprintf('MediaFile path "%s" does not exist or is not readable.', $path));
    }

    public static function unknownMimeFromExtension(string $extension, string $pathOrUrl): self
    {
        return new self(sprintf(
            'Cannot determine MIME type from extension ".%s" for "%s". Pass $mimeType explicitly.',
            $extension,
            $pathOrUrl,
        ));
    }

    public static function invalidBase64(): self
    {
        return new self('MediaFile base64 payload is not valid strict base64.');
    }

    public static function unsupportedScheme(string $scheme, string $url): self
    {
        return new self(sprintf(
            'MediaFile only accepts http:// or https:// URLs, got scheme "%s" in "%s".',
            $scheme,
            $url,
        ));
    }

    public static function fetchFailed(string $url, int $statusCode): self
    {
        return new self(sprintf('MediaFile fetch of "%s" failed with HTTP %d.', $url, $statusCode));
    }

    public static function fetchError(string $url, string $message): self
    {
        return new self(sprintf('MediaFile fetch of "%s" failed: %s', $url, $message));
    }

    public static function tooLarge(string $url, int $sizeBytes, int $maxBytes): self
    {
        return new self(sprintf(
            'MediaFile fetch of "%s" exceeds the %d byte limit (got at least %d bytes).',
            $url,
            $maxBytes,
            $sizeBytes,
        ));
    }

    public static function privateNetworkBlocked(string $host): self
    {
        return new self(sprintf(
            'MediaFile refused to fetch host "%s": it resolves to a private or reserved network address, which is blocked by default to prevent SSRF. Pass a MediaPolicy with allowPrivateNetworks: true to allow it.',
            $host,
        ));
    }

    public static function curlExtensionRequired(): self
    {
        return new self(
            'MediaFile cannot safely fetch a URL: pinning each redirect hop to its validated IP requires '
            . 'ext-curl, which is not loaded. Install/enable ext-curl, or pass a MediaPolicy with '
            . 'allowPrivateNetworks: true if you accept the risk.',
        );
    }

    public static function ambiguousBase64(): self
    {
        return new self('MediaFile input decodes as base64 but its MIME type could not be sniffed. Pass $mimeType explicitly.');
    }

    public static function unrecognizedInput(string $input): self
    {
        return new self(sprintf(
            'MediaFile input "%s" is neither an http(s) URL, an existing file path, nor valid base64.',
            mb_strimwidth($input, 0, 60, '...'),
        ));
    }
}
