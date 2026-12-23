<?php

declare(strict_types=1);

namespace MacroLLM\Message;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use MacroLLM\Exception\MediaFileException;

/**
 * A file (image or audio) passed by path, raw base64, or URL. Every provider converts it to
 * whatever it accepts on the wire (odd/tasks/ollama-local-support.md S9/L12). A URL is LAZY: nothing
 * is fetched until `base64()`/`bytes()` is actually needed, and the fetch result is cached.
 */
final class MediaFile
{
    private const EXT_TO_MIME = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'wav'  => 'audio/wav',
        'mp3'  => 'audio/mpeg',
        'ogg'  => 'audio/ogg',
        'flac' => 'audio/flac',
        'm4a'  => 'audio/mp4',
        'webm' => 'audio/webm',
    ];

    private const MIME_TO_EXT = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
        'audio/wav'  => 'wav',
        'audio/mpeg' => 'mp3',
        'audio/ogg'  => 'ogg',
        'audio/flac' => 'flac',
        'audio/mp4'  => 'm4a',
        'audio/webm' => 'webm',
    ];

    private const DEFAULT_MAX_BYTES = 20 * 1024 * 1024;

    /** @internal test seam — never set outside tests */
    private static ?\Closure $httpHandlerFactory = null;

    private ?string $cachedBase64 = null;

    private function __construct(
        private readonly string $kind, // 'path'|'base64'|'url'
        private readonly ?string $path,
        private readonly ?string $rawBase64,
        private readonly ?string $rawUrl,
        private ?string $mime,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {
    }

    public static function fromPath(string $path, ?string $mimeType = null): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw MediaFileException::unreadablePath($path);
        }

        return new self('path', $path, null, null, $mimeType ?? self::mimeFromExtension($path));
    }

    public static function fromBase64(string $base64, string $mimeType): self
    {
        if (base64_decode($base64, true) === false) {
            throw MediaFileException::invalidBase64();
        }

        return new self('base64', null, $base64, null, $mimeType);
    }

    public static function fromUrl(string $url, ?string $mimeType = null, int $maxBytes = self::DEFAULT_MAX_BYTES): self
    {
        self::assertHttpScheme($url);

        return new self('url', null, null, $url, $mimeType, $maxBytes);
    }

    /**
     * Auto-detects the input: a `data:` URI, an http(s) URL, any other `scheme://` (rejected), an
     * existing file path, or strict base64 (mime given or sniffed from magic bytes).
     */
    public static function from(string $input, ?string $mimeType = null): self
    {
        if (preg_match('#^data:([^;,]+);base64,(.*)$#is', $input, $m) === 1) {
            return self::fromBase64($m[2], $mimeType ?? $m[1]);
        }

        if (preg_match('#^https?://#i', $input) === 1) {
            return self::fromUrl($input, $mimeType);
        }

        if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.\-]*)://#', $input, $m) === 1) {
            throw MediaFileException::unsupportedScheme(strtolower($m[1]), $input);
        }

        if (is_file($input) && is_readable($input)) {
            return self::fromPath($input, $mimeType);
        }

        if ($input !== '') {
            $decoded = base64_decode($input, true);
            if ($decoded !== false) {
                $mime = $mimeType ?? self::sniffMime($decoded);
                if ($mime === null) {
                    throw MediaFileException::ambiguousBase64();
                }

                return self::fromBase64($input, $mime);
            }
        }

        throw MediaFileException::unrecognizedInput($input);
    }

    public function mimeType(): string
    {
        if ($this->mime === null && $this->kind === 'url') {
            $this->ensureFetched();
        }

        return $this->mime ?? 'application/octet-stream';
    }

    public function isUrl(): bool
    {
        return $this->kind === 'url';
    }

    public function url(): string
    {
        if ($this->kind !== 'url') {
            throw new \LogicException('MediaFile::url() called on a non-URL instance.');
        }

        return $this->rawUrl;
    }

    public function base64(): string
    {
        return match ($this->kind) {
            'base64' => $this->rawBase64,
            'path'   => base64_encode(file_get_contents($this->path)),
            'url'    => $this->fetchedBase64(),
        };
    }

    public function bytes(): string
    {
        return base64_decode($this->base64());
    }

    public function filename(): string
    {
        if ($this->kind === 'path') {
            return basename($this->path);
        }

        if ($this->kind === 'url') {
            $urlPath = (string) parse_url($this->rawUrl, PHP_URL_PATH);
            $base    = $urlPath !== '' ? basename($urlPath) : '';
            if ($base !== '') {
                return $base;
            }
        }

        return 'file.' . (self::MIME_TO_EXT[$this->mimeType()] ?? 'bin');
    }

    /** @internal test-only seam; resets the lazily-fetched state too */
    public static function setHttpHandlerFactoryForTesting(?\Closure $factory): void
    {
        self::$httpHandlerFactory = $factory;
    }

    private function fetchedBase64(): string
    {
        $this->ensureFetched();

        return $this->cachedBase64;
    }

    private function ensureFetched(): void
    {
        if ($this->cachedBase64 !== null) {
            return;
        }

        $client = new Client([
            'connect_timeout' => 10,
            'timeout'         => 30,
            'allow_redirects' => ['max' => 3, 'protocols' => ['http', 'https'], 'strict' => true],
            'http_errors'     => true,
            'handler'         => self::$httpHandlerFactory !== null ? (self::$httpHandlerFactory)() : null,
        ]);

        try {
            $response = $client->request('GET', $this->rawUrl, ['stream' => true]);
        } catch (BadResponseException $e) {
            throw MediaFileException::fetchFailed($this->rawUrl, $e->getResponse()->getStatusCode());
        } catch (GuzzleException $e) {
            throw MediaFileException::fetchError($this->rawUrl, $e->getMessage());
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw MediaFileException::fetchFailed($this->rawUrl, $status);
        }

        $declaredLength = $response->getHeaderLine('Content-Length');
        if ($declaredLength !== '' && (int) $declaredLength > $this->maxBytes) {
            throw MediaFileException::tooLarge($this->rawUrl, (int) $declaredLength, $this->maxBytes);
        }

        $body   = $response->getBody();
        $buffer = '';
        $read   = 0;
        while (!$body->eof()) {
            $chunk = $body->read(8192);
            $read += strlen($chunk);
            if ($read > $this->maxBytes) {
                throw MediaFileException::tooLarge($this->rawUrl, $read, $this->maxBytes);
            }
            $buffer .= $chunk;
        }

        if ($this->mime === null) {
            $contentType  = $response->getHeaderLine('Content-Type');
            $this->mime = $contentType !== ''
                ? trim(explode(';', $contentType)[0])
                : (self::mimeFromExtensionOrNull($this->rawUrl) ?? 'application/octet-stream');
        }

        $this->cachedBase64 = base64_encode($buffer);
    }

    private static function assertHttpScheme(string $url): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw MediaFileException::unsupportedScheme($scheme, $url);
        }
    }

    private static function mimeFromExtension(string $pathOrUrl): string
    {
        $mime = self::mimeFromExtensionOrNull($pathOrUrl);
        if ($mime === null) {
            throw MediaFileException::unknownMimeFromExtension(
                strtolower(pathinfo($pathOrUrl, PATHINFO_EXTENSION)),
                $pathOrUrl,
            );
        }

        return $mime;
    }

    private static function mimeFromExtensionOrNull(string $pathOrUrl): ?string
    {
        $ext = strtolower(pathinfo(parse_url($pathOrUrl, PHP_URL_PATH) ?: $pathOrUrl, PATHINFO_EXTENSION));

        return self::EXT_TO_MIME[$ext] ?? null;
    }

    private static function sniffMime(string $data): ?string
    {
        if (strlen($data) >= 12 && substr($data, 0, 4) === 'RIFF') {
            $sub = substr($data, 8, 4);
            if ($sub === 'WAVE') {
                return 'audio/wav';
            }
            if ($sub === 'WEBP') {
                return 'image/webp';
            }
        }

        if (substr($data, 0, 3) === 'ID3') {
            return 'audio/mpeg';
        }

        if (strlen($data) >= 2 && ord($data[0]) === 0xFF && (ord($data[1]) & 0xE0) === 0xE0) {
            return 'audio/mpeg';
        }

        if (substr($data, 0, 4) === 'OggS') {
            return 'audio/ogg';
        }

        if (substr($data, 0, 4) === 'fLaC') {
            return 'audio/flac';
        }

        if (substr($data, 0, 8) === "\x89PNG\r\n\x1a\n") {
            return 'image/png';
        }

        if (substr($data, 0, 3) === "\xFF\xD8\xFF") {
            return 'image/jpeg';
        }

        if (substr($data, 0, 4) === 'GIF8') {
            return 'image/gif';
        }

        return null;
    }
}
