<?php

declare(strict_types=1);

namespace MacroLLM\Message;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use MacroLLM\Exception\MediaFileException;

/**
 * A file (image or audio) passed by path, raw base64, or URL. Every provider converts it to
 * whatever it accepts on the wire (odd/tasks/ollama-local-support.md S9/L12). A URL is LAZY: nothing
 * is fetched until `bytes()`/`base64()` is actually needed, and the fetch result is cached.
 *
 * Security (S10): fetching a URL is guarded against SSRF by default (see {@see MediaPolicy}), and
 * `from(string)` only reads a local path when it falls under an explicitly configured allow-list root.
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
        'pdf'  => 'application/pdf',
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
        'application/pdf' => 'pdf',
    ];

    private const DEFAULT_MAX_BYTES = 20 * 1024 * 1024;

    /** Raw bytes fetched from a URL, cached once. Never a second (base64) copy of the same payload. */
    private ?string $cachedBytes = null;

    private function __construct(
        private readonly string $kind, // 'path'|'base64'|'url'
        private readonly ?string $path,
        private readonly ?string $rawBase64,
        private readonly ?string $rawUrl,
        private ?string $mime,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
        private readonly MediaPolicy $policy = new MediaPolicy(),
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

    /**
     * `$maxBytes` kept for backward compatibility: pass it to override the limit directly, or set it
     * via `$policy->maxBytes` instead. An explicit `$maxBytes` wins over the policy's.
     */
    public static function fromUrl(
        string $url,
        ?string $mimeType = null,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        ?MediaPolicy $policy = null,
    ): self {
        self::assertHttpScheme($url);
        $policy      = $policy ?? MediaPolicy::default();
        $effectiveMax = $maxBytes !== self::DEFAULT_MAX_BYTES ? $maxBytes : $policy->maxBytes;

        return new self('url', null, null, $url, $mimeType, $effectiveMax, $policy);
    }

    /**
     * Auto-detects the input: a `data:` URI, an http(s) URL, any other `scheme://` (rejected), a local
     * file path (only if it resolves under one of `$policy->allowedPathRoots`), or strict base64 (mime
     * given or sniffed from magic bytes). With the default policy (no roots), a string is NEVER read
     * from the filesystem here — it falls through to the base64 branch.
     */
    public static function from(string $input, ?string $mimeType = null, ?MediaPolicy $policy = null): self
    {
        $policy = $policy ?? MediaPolicy::default();

        if (preg_match('#^data:([^;,]+);base64,(.*)$#is', $input, $m) === 1) {
            return self::fromBase64($m[2], $mimeType ?? $m[1]);
        }

        if (preg_match('#^https?://#i', $input) === 1) {
            return self::fromUrl($input, $mimeType, self::DEFAULT_MAX_BYTES, $policy);
        }

        if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.\-]*)://#', $input, $m) === 1) {
            throw MediaFileException::unsupportedScheme(strtolower($m[1]), $input);
        }

        if ($policy->allowedPathRoots !== [] && self::isUnderAllowedRoot($input, $policy->allowedPathRoots)) {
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

    /** The local path, when this instance was built from a path. Used for retry-safe re-opening. */
    public function localPath(): ?string
    {
        return $this->kind === 'path' ? $this->path : null;
    }

    public function base64(): string
    {
        return match ($this->kind) {
            'base64' => $this->rawBase64,
            'path'   => base64_encode($this->bytes()),
            'url'    => base64_encode($this->fetchedBytes()),
        };
    }

    public function bytes(): string
    {
        return match ($this->kind) {
            'base64' => base64_decode($this->rawBase64),
            'path'   => file_get_contents($this->path),
            'url'    => $this->fetchedBytes(),
        };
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

    private function fetchedBytes(): string
    {
        $this->ensureFetched();

        return $this->cachedBytes;
    }

    private const MAX_REDIRECTS = 3;

    private function ensureFetched(): void
    {
        if ($this->cachedBytes !== null) {
            return;
        }

        $client  = new Client([
            'connect_timeout' => 10,
            'timeout'         => 30,
            'allow_redirects' => false,
            'http_errors'     => true,
            'handler'         => $this->resolveHandler(),
        ]);

        $currentUrl = $this->rawUrl;
        $hop        = 0;

        while (true) {
            self::assertHttpScheme($currentUrl);

            $host             = (string) parse_url($currentUrl, PHP_URL_HOST);
            $pinnedIp         = $this->assertHostAllowedAndPickIp($host, $currentUrl);
            $port             = $this->resolvePort($currentUrl);
            $curlResolveEntry = $this->curlResolveEntry($host, $port, $pinnedIp);

            try {
                $response = $client->request('GET', $currentUrl, [
                    'stream' => true,
                    'curl'   => $curlResolveEntry !== null ? [CURLOPT_RESOLVE => [$curlResolveEntry]] : [],
                ]);
            } catch (BadResponseException $e) {
                throw MediaFileException::fetchFailed($currentUrl, $e->getResponse()->getStatusCode());
            } catch (GuzzleException $e) {
                throw MediaFileException::fetchError($currentUrl, $e->getMessage());
            }

            $status = $response->getStatusCode();

            if ($status >= 300 && $status < 400) {
                $location = $response->getHeaderLine('Location');
                $hop++;
                if ($location === '' || $hop > self::MAX_REDIRECTS) {
                    throw MediaFileException::fetchError($currentUrl, 'too many redirects (max ' . self::MAX_REDIRECTS . ').');
                }

                $currentUrl = (string) UriResolver::resolve(Utils::uriFor($currentUrl), Utils::uriFor($location));
                continue;
            }

            if ($status < 200 || $status >= 300) {
                throw MediaFileException::fetchFailed($currentUrl, $status);
            }

            break;
        }

        $declaredLength = $response->getHeaderLine('Content-Length');
        if ($declaredLength !== '' && (int) $declaredLength > $this->maxBytes) {
            throw MediaFileException::tooLarge($currentUrl, (int) $declaredLength, $this->maxBytes);
        }

        $body   = $response->getBody();
        $buffer = '';
        $read   = 0;
        while (!$body->eof()) {
            $chunk = $body->read(8192);
            $read += strlen($chunk);
            if ($read > $this->maxBytes) {
                throw MediaFileException::tooLarge($currentUrl, $read, $this->maxBytes);
            }
            $buffer .= $chunk;
        }

        if ($this->mime === null) {
            $contentType  = $response->getHeaderLine('Content-Type');
            $this->mime = $contentType !== ''
                ? trim(explode(';', $contentType)[0])
                : (self::mimeFromExtensionOrNull($currentUrl) ?? 'application/octet-stream');
        }

        $this->cachedBytes = $buffer;
    }

    /**
     * The production transport, chosen so that redirect-hop pinning (see {@see ensureFetched()})
     * never silently no-ops. `$policy->httpHandlerFactory` is a test-only seam for injecting a
     * `MockHandler`; the real path below is what every non-test caller gets.
     */
    private function resolveHandler(): ?HandlerStack
    {
        if ($this->policy->httpHandlerFactory !== null) {
            return ($this->policy->httpHandlerFactory)();
        }

        if ($this->policy->allowPrivateNetworks) {
            return null;
        }

        $curlAvailable = $this->policy->curlProbe !== null ? (bool) ($this->policy->curlProbe)() : extension_loaded('curl');
        if (!$curlAvailable) {
            throw MediaFileException::curlExtensionRequired();
        }

        return HandlerStack::create(new CurlHandler());
    }

    /**
     * Resolves `$host`, rejects if any resolved address is private/reserved (unless the policy
     * allows it), and returns an address to pin the connection to (DNS-rebinding guard). Called
     * before every hop's request, so an unsafe redirect target is rejected before it is fetched.
     */
    private function assertHostAllowedAndPickIp(string $host, string $url): ?string
    {
        $ips = $this->resolveHost($host);

        if ($ips === []) {
            throw MediaFileException::fetchError($url, 'host "' . $host . '" could not be resolved.');
        }

        if (!$this->policy->allowPrivateNetworks) {
            foreach ($ips as $ip) {
                if (self::isBlockedIp($ip)) {
                    throw MediaFileException::privateNetworkBlocked($host);
                }
            }
        }

        return $ips[0];
    }

    /** @return list<string> resolved IPv4/IPv6 addresses, or the IP itself when `$host` is already one */
    private function resolveHost(string $host): array
    {
        if ($this->policy->dnsResolver !== null) {
            return ($this->policy->dnsResolver)($host);
        }

        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return [$bare];
        }

        $ips = [];
        $a   = @gethostbynamel($host);
        if (is_array($a)) {
            $ips = array_merge($ips, $a);
        }

        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $record) {
                if (isset($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return $ips;
    }

    private static function isBlockedIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return self::isBlockedIpv4($ip);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return self::isBlockedIpv6($ip);
        }

        return true;
    }

    private static function isBlockedIpv4(string $ip): bool
    {
        $long = ip2long($ip);
        if ($long === false) {
            return true;
        }

        foreach ([
            ['0.0.0.0', 8], ['127.0.0.0', 8], ['10.0.0.0', 8], ['172.16.0.0', 12],
            ['192.168.0.0', 16], ['169.254.0.0', 16], ['100.64.0.0', 10],
        ] as [$base, $bits]) {
            if (self::ipv4InRange($long, $base, $bits)) {
                return true;
            }
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private static function ipv4InRange(int $long, string $base, int $bits): bool
    {
        $mask = $bits === 0 ? 0 : (~0 << (32 - $bits));

        return ($long & $mask) === (ip2long($base) & $mask);
    }

    private static function isBlockedIpv6(string $ip): bool
    {
        $bin = inet_pton($ip);
        if ($bin === false) {
            return true;
        }

        if ($ip === '::1' || $ip === '::') {
            return true;
        }

        if ((ord($bin[0]) & 0xFE) === 0xFC) { // fc00::/7
            return true;
        }

        if (ord($bin[0]) === 0xFE && (ord($bin[1]) & 0xC0) === 0x80) { // fe80::/10
            return true;
        }

        if (substr($bin, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") { // ::ffff:0:0/96 mapped IPv4
            return self::isBlockedIpv4(inet_ntop(substr($bin, 12)));
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private function resolvePort(string $url): int
    {
        $port = parse_url($url, PHP_URL_PORT);
        if (is_int($port)) {
            return $port;
        }

        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80;
    }

    private function curlResolveEntry(string $host, int $port, ?string $ip): ?string
    {
        // URL hosts carry IPv6 literals in brackets (`[::1]`); strip them so a literal is recognised as one.
        if ($ip === null || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return null; // host is already a literal IP, nothing to pin
        }

        $resolveIp = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;

        return $host . ':' . $port . ':' . $resolveIp;
    }

    private static function isUnderAllowedRoot(string $input, array $roots): bool
    {
        $real = realpath($input);
        if ($real === false) {
            return false;
        }

        foreach ($roots as $root) {
            $realRoot = realpath($root);
            if ($realRoot === false) {
                continue;
            }

            if ($real === $realRoot || str_starts_with($real, rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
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

        if (substr($data, 0, 5) === '%PDF-') {
            return 'application/pdf';
        }

        return null;
    }
}
