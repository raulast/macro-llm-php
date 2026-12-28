<?php

declare(strict_types=1);

namespace MacroLLM\Message;

use MacroLLM\Pricing\Cost;
use MacroLLM\Tool\ToolCall;

final class InternalResponse
{
    /**
     * @param ToolCall[]            $toolCalls
     * @param array<string, mixed>  $extra  Preserves non-mapped provider fields
     * @param string|null           $providerName Which provider produced this response. With a failover chain
     *                                           configured it is NOT necessarily the one that was requested, and a
     *                                           caller who needs to know where an answer came from can ask.
     * @param Cost|null             $cost Set by MacroLLM after the response, from the provider name it attaches and
     *                                    the model used. Null when the provider/model is not in the price table.
     * @param array<string, mixed>|null $providerState Opaque provider-family-scoped reasoning state to carry onto
     *                                    the assistant InternalMessage the caller appends (see InternalMessage).
     */
    public function __construct(
        public readonly ?string $content,
        public readonly FinishReason $finishReason,
        public readonly array $toolCalls = [],
        public readonly Usage $usage = new Usage(),
        public readonly array $extra = [],
        public readonly ?string $providerName = null,
        public readonly ?Cost $cost = null,
        public readonly ?string $reasoning = null,
        public readonly ?array $providerState = null,
        /** @var Citation[] */
        public readonly array $citations = [],
        /**
         * Gemini `google_search` grounding (S4/L4): `['queries' => list<string>, 'renderedContent' => ?string]`.
         * The ToS requires showing `renderedContent`'s search-suggestions widget when grounded results are
         * displayed. Null when the response carries no groundingMetadata.
         *
         * @var array{queries: list<string>, renderedContent: ?string}|null
         */
        public readonly ?array $grounding = null,
    ) {}

    /** The same response, attributed to the provider that produced it. */
    public function withProviderName(string $providerName): self
    {
        return new self(
            content: $this->content,
            finishReason: $this->finishReason,
            toolCalls: $this->toolCalls,
            usage: $this->usage,
            extra: $this->extra,
            providerName: $providerName,
            cost: $this->cost,
            reasoning: $this->reasoning,
            providerState: $this->providerState,
            citations: $this->citations,
            grounding: $this->grounding,
        );
    }

    /** The same response, carrying its priced cost. */
    public function withCost(?Cost $cost): self
    {
        return new self(
            content: $this->content,
            finishReason: $this->finishReason,
            toolCalls: $this->toolCalls,
            usage: $this->usage,
            extra: $this->extra,
            providerName: $this->providerName,
            cost: $cost,
            reasoning: $this->reasoning,
            providerState: $this->providerState,
            citations: $this->citations,
            grounding: $this->grounding,
        );
    }

    public function hasToolCalls(): bool
    {
        return count($this->toolCalls) > 0;
    }
}
