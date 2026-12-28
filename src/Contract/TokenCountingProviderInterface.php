<?php

declare(strict_types=1);

namespace MacroLLM\Contract;

use MacroLLM\Context\TokenCount;
use MacroLLM\Message\InternalRequest;

/**
 * Exact (or provider-estimated) token counting (S6/L5), as an alternative to the local byte-based
 * estimate in {@see \MacroLLM\Context\EstimatingTokenCounter}.
 */
interface TokenCountingProviderInterface
{
    /**
     * @param array<string, mixed> $providerFields the provider-level body fields chat() adds after toPayload()
     *        (reasoning_effort, extra_body), so the count is of the request really sent. A provider whose count
     *        endpoint has a different shape cannot reflect them and must report source 'provider-estimate'.
     */
    public function countTokens(InternalRequest $request, array $providerFields = []): TokenCount;
}
