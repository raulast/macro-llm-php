<?php

declare(strict_types=1);

namespace MacroLLM\Message;

/**
 * Security policy applied when {@see MediaFile} fetches a URL or reads a local path
 * (odd/tasks/ollama-local-support.md S10). Immutable; pass a custom instance per call site, there is
 * no global/static policy.
 */
final class MediaPolicy
{
    private const DEFAULT_MAX_BYTES = 20 * 1024 * 1024;

    public function __construct(
        public readonly bool $allowPrivateNetworks = false,
        /** @var list<string> absolute directory paths; from(string) only reads a path under one of these */
        public readonly array $allowedPathRoots = [],
        public readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
        /** @internal test seam, per-instance (not static) */
        public readonly ?\Closure $httpHandlerFactory = null,
        /** @internal test seam, per-instance (not static); (string $host): list<string> resolved IPs */
        public readonly ?\Closure $dnsResolver = null,
        /** @internal test seam, per-instance (not static); (): bool — whether ext-curl is available */
        public readonly ?\Closure $curlProbe = null,
    ) {
    }

    public static function default(): self
    {
        return new self();
    }

    public function withAllowPrivateNetworks(bool $allowPrivateNetworks): self
    {
        return new self($allowPrivateNetworks, $this->allowedPathRoots, $this->maxBytes, $this->httpHandlerFactory, $this->dnsResolver, $this->curlProbe);
    }

    /** @param list<string> $allowedPathRoots */
    public function withAllowedPathRoots(array $allowedPathRoots): self
    {
        return new self($this->allowPrivateNetworks, $allowedPathRoots, $this->maxBytes, $this->httpHandlerFactory, $this->dnsResolver, $this->curlProbe);
    }

    public function withMaxBytes(int $maxBytes): self
    {
        return new self($this->allowPrivateNetworks, $this->allowedPathRoots, $maxBytes, $this->httpHandlerFactory, $this->dnsResolver, $this->curlProbe);
    }

    /** @internal test seam */
    public function withHttpHandlerFactory(?\Closure $httpHandlerFactory): self
    {
        return new self($this->allowPrivateNetworks, $this->allowedPathRoots, $this->maxBytes, $httpHandlerFactory, $this->dnsResolver, $this->curlProbe);
    }

    /** @internal test seam */
    public function withDnsResolver(?\Closure $dnsResolver): self
    {
        return new self($this->allowPrivateNetworks, $this->allowedPathRoots, $this->maxBytes, $this->httpHandlerFactory, $dnsResolver, $this->curlProbe);
    }

    /** @internal test seam: simulate whether ext-curl is loaded */
    public function withCurlProbe(?\Closure $curlProbe): self
    {
        return new self($this->allowPrivateNetworks, $this->allowedPathRoots, $this->maxBytes, $this->httpHandlerFactory, $this->dnsResolver, $curlProbe);
    }
}
