<?php

declare(strict_types=1);

namespace MacroLLM\Exception;

final class ProviderUnreachableException extends MacroLLMException
{
    /**
     * @param string|null $providerName The provider resolved for this request, or `null` when the failure
     *                                  is raised by the transport, which does not know which provider it
     *                                  serves.
     * @param string      $endpoint     The base URL the request was sent to.
     */
    public function __construct(
        public readonly ?string $providerName,
        public readonly string $endpoint,
        string $curlMessage,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('Provider "%s" connection failed: %s', $providerName ?? $endpoint, $curlMessage),
            0,
            $previous,
        );
    }
}
