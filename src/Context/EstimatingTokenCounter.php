<?php

declare(strict_types=1);

namespace MacroLLM\Context;

use MacroLLM\Message\ContentPartType;
use MacroLLM\Message\InternalMessage;

/**
 * No tokenizer dependency: this is an ESTIMATE, not the provider's real token count, and it errs HIGH on
 * purpose — an undercount lets a budget meant to protect a small context (laya: 512 tokens) overflow the model.
 *
 * Calibrated against real tokenizers (Ollama prompt_tokens, qwen3:0.6b and lfm3:1.7b, 2026-12-23): Spanish
 * text 3.3-3.6 bytes/token, English 5.2, JSON 2.2-2.4, and 6-7 template tokens per message. Text is therefore
 * `ceil(bytes / 3)`, tool-call arguments and tool results (JSON-heavy) `ceil(bytes / 2)`, plus 8 per message.
 * English is overestimated (~1.7x): safe, at the cost of some unused budget. An image or audio part is counted as
 * a fixed `MEDIA_PART_TOKENS` regardless of size, since its real cost depends on the provider and
 * is not knowable without a network call.
 */
final class EstimatingTokenCounter implements TokenCounterInterface
{
    private const BYTES_PER_TOKEN = 3;
    private const JSON_BYTES_PER_TOKEN = 2;
    private const PER_MESSAGE_OVERHEAD = 8;
    private const MEDIA_PART_TOKENS = 85;

    public function count(array $messages): int
    {
        $total = 0;

        foreach ($messages as $message) {
            $total += self::PER_MESSAGE_OVERHEAD;
            $total += $message->role === \MacroLLM\Message\Role::Tool
                ? $this->jsonTokens(is_string($message->content) ? $message->content : (string) json_encode($message->content))
                : $this->contentTokens($message->content);

            foreach ($message->toolCalls as $toolCall) {
                $total += $this->jsonTokens($toolCall->name . json_encode($toolCall->arguments));
            }

            if ($message->name !== null) {
                $total += $this->textTokens($message->name);
            }
        }

        return $total;
    }

    private function contentTokens(string|array|null $content): int
    {
        if ($content === null) {
            return 0;
        }

        if (is_string($content)) {
            return $this->textTokens($content);
        }

        $tokens = 0;
        foreach ($content as $part) {
            $tokens += $part->type === ContentPartType::Text
                ? $this->textTokens($part->value)
                : self::MEDIA_PART_TOKENS;
        }

        return $tokens;
    }

    private function textTokens(string $text): int
    {
        return (int) ceil(strlen($text) / self::BYTES_PER_TOKEN);
    }

    private function jsonTokens(string $json): int
    {
        return (int) ceil(strlen($json) / self::JSON_BYTES_PER_TOKEN);
    }
}
