<?php

declare(strict_types=1);

namespace MacroLLM\Context;

use MacroLLM\MacroLLM;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\Role;

/**
 * Opt-in strategy: asks the model to summarise the prefix {@see TruncateOldestStrategy} would have
 * dropped, then inserts the summary as ONE system message right after the existing system
 * messages. Never throws for a failed or too-long summary — it falls back to plain truncation
 * instead, because a context-management strategy failing must not turn into a request failure.
 */
final class SummarizeOldestStrategy implements ContextStrategyInterface
{
    private const DEFAULT_PROMPT = 'Summarize the following conversation concisely, preserving facts, decisions, '
        . 'and open questions relevant to continuing it:';

    private readonly ContextStrategyInterface $fallback;

    public function __construct(
        private readonly MacroLLM $llm,
        private readonly ?string $provider = null,
        private readonly ?string $prompt = null,
    ) {
        $this->fallback = new TruncateOldestStrategy();
    }

    public function fit(array $messages, int $budget, TokenCounterInterface $counter): array
    {
        if ($counter->count($messages) <= $budget) {
            return $messages;
        }

        $truncated = $this->fallback->fit($messages, $budget, $counter);
        $dropped = $this->droppedMessages($messages, $truncated);

        if ($dropped === []) {
            return $truncated;
        }

        try {
            $summaryText = $this->summarize($dropped);
        } catch (\Throwable) {
            return $truncated;
        }

        $withSummary = $this->insertSummaryAfterSystemMessages($truncated, $summaryText);

        if ($counter->count($withSummary) <= $budget) {
            return $withSummary;
        }

        return $truncated;
    }

    /**
     * @param InternalMessage[] $original
     * @param InternalMessage[] $kept
     * @return InternalMessage[]
     */
    private function droppedMessages(array $original, array $kept): array
    {
        $keptIds = [];
        foreach ($kept as $message) {
            $keptIds[spl_object_id($message)] = true;
        }

        $dropped = [];
        foreach ($original as $message) {
            if (!isset($keptIds[spl_object_id($message)])) {
                $dropped[] = $message;
            }
        }

        return $dropped;
    }

    /** @param InternalMessage[] $dropped */
    private function summarize(array $dropped): string
    {
        $prompt = $this->prompt ?? self::DEFAULT_PROMPT;

        $transcript = '';
        foreach ($dropped as $message) {
            $content = is_string($message->content) ? $message->content : json_encode($message->content);
            $transcript .= sprintf("[%s] %s\n", $message->role->value, $content);
        }

        $response = $this->llm->chat(
            new InternalRequest(messages: [InternalMessage::user($prompt . "\n\n" . $transcript)]),
            $this->provider,
        );

        if ($response->content === null || $response->content === '') {
            throw new \RuntimeException('Summary call returned empty content.');
        }

        return $response->content;
    }

    /** @param InternalMessage[] $messages @return InternalMessage[] */
    private function insertSummaryAfterSystemMessages(array $messages, string $summaryText): array
    {
        $summaryMessage = InternalMessage::system('Summary of earlier conversation: ' . $summaryText);

        $systemMessages = [];
        $rest = [];
        foreach ($messages as $message) {
            if ($message->role === Role::System) {
                $systemMessages[] = $message;
            } else {
                $rest[] = $message;
            }
        }

        return array_merge($systemMessages, [$summaryMessage], $rest);
    }
}
