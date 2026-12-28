<?php

declare(strict_types=1);

namespace MacroLLM\Provider;

use MacroLLM\Context\EstimatingTokenCounter;
use MacroLLM\Context\TokenCount;
use MacroLLM\Contract\AudioProviderInterface;
use MacroLLM\Contract\EmbeddingProviderInterface;
use MacroLLM\Contract\ImageProviderInterface;
use MacroLLM\Contract\TokenCountingProviderInterface;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\Role;

final class OpenAIProvider extends OpenAICompatibleProvider implements
    EmbeddingProviderInterface,
    ImageProviderInterface,
    AudioProviderInterface,
    TokenCountingProviderInterface,
    // Only OpenAI's own API has /v1/batches: the batch methods live in OpenAICompatibleProvider, but the other
    // compatible servers (Ollama, Groq, ...) and Azure do not advertise the capability.
    \MacroLLM\Contract\BatchProviderInterface
{
    use OpenAICapabilitiesTrait;

    public function name(): string
    {
        return 'openai';
    }

    protected function defaultBaseUrl(): string
    {
        return 'https://api.openai.com/v1';
    }

    protected function supportsFileParts(): bool
    {
        return true;
    }

    public function getModels(): array
    {
        return [
            'gpt-4o', 'gpt-4o-2024-11-20', 'gpt-4o-2024-08-06',
            'gpt-4o-mini', 'gpt-4o-mini-2024-07-18',
            'gpt-4-turbo', 'gpt-4', 'gpt-3.5-turbo',
            'o1', 'o1-mini', 'o3', 'o3-mini',
        ];
    }

    /**
     * S6/L5: POST /v1/responses/input_tokens {model, input: [{role, content}]} (EasyInputMessage),
     * system messages collapsed into `instructions`. A message that cannot be represented as plain-text
     * EasyInputMessage (multimodal content, a tool call, or a tool-result message) is not something L5
     * documents a Responses part type for here, so the WHOLE request falls back to the local byte
     * estimate rather than inventing a shape.
     */
    public function countTokens(InternalRequest $request, array $providerFields = []): TokenCount
    {
        $instructions = null;
        $input = [];

        foreach ($request->messages as $message) {
            if ($message->isMultimodal() || $message->role === Role::Tool || count($message->toolCalls) > 0) {
                return new TokenCount(
                    inputTokens: (new EstimatingTokenCounter())->count($request->messages),
                    source: 'local-estimate',
                    provider: $this->name(),
                    model: $this->config->defaultModel,
                );
            }

            if ($message->role === Role::System) {
                $instructions = ($instructions !== null ? $instructions . "\n\n" : '') . ($message->content ?? '');
                continue;
            }

            $input[] = ['role' => $message->role->value, 'content' => $message->content ?? ''];
        }

        $body = ['model' => $this->config->defaultModel, 'input' => $input];
        if ($instructions !== null) {
            $body['instructions'] = $instructions;
        }

        $data = $this->httpClient($this->config->timeout ?? 60)->post('/responses/input_tokens', $body);

        return new TokenCount(
            inputTokens: $data['input_tokens'] ?? 0,
            // Provider fields (reasoning_effort, extra_body) have no verified equivalent on the count endpoint.
            source: $providerFields === [] ? 'provider' : 'provider-estimate',
            provider: $this->name(),
            model: $this->config->defaultModel,
        );
    }
}
