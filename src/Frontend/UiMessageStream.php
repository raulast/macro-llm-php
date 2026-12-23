<?php

declare(strict_types=1);

namespace MacroLLM\Frontend;

use MacroLLM\Agent\Agent;
use MacroLLM\MacroLLM;
use MacroLLM\Message\FinishReason;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\InternalResponse;
use MacroLLM\Message\StreamChunk;
use Nyholm\Psr7\Response as Psr7Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Converts a stream of {@see StreamChunk} (from {@see MacroLLM::stream()} or {@see Agent::stream()}) into the
 * Vercel AI SDK UI message stream protocol (https://ai-sdk.dev/docs/ai-sdk-ui/stream-protocol): one `data: <json>`
 * line per part, terminated by `data: [DONE]`.
 *
 * Reasoning deltas (StreamChunk::$reasoningDelta) open/close their own reasoning-start/reasoning-delta/
 * reasoning-end block, closed before any text or tool part begins.
 *
 * One instance is single-use: {@see self::parts()} exposes the underlying generator directly, and a PHP generator
 * can only be iterated once.
 */
final class UiMessageStream
{
    /** @param \Generator<int, string> $parts */
    private function __construct(
        private readonly \Generator $parts,
        public readonly string $messageId,
    ) {
    }

    /** @param iterable<StreamChunk> $chunks */
    public static function fromChunks(iterable $chunks, ?string $messageId = null, bool $exposeErrorMessage = false): self
    {
        $messageId = $messageId ?? 'msg_' . bin2hex(random_bytes(8));

        return new self(self::generate($chunks, $messageId, $exposeErrorMessage), $messageId);
    }

    public static function fromStream(
        MacroLLM $llm,
        InternalRequest $request,
        ?string $provider = null,
        ?string $messageId = null,
        bool $exposeErrorMessage = false,
    ): self {
        return self::fromChunks($llm->stream($request, $provider), $messageId, $exposeErrorMessage);
    }

    public static function fromAgent(
        Agent $agent,
        string|InternalRequest $input,
        ?string $messageId = null,
        bool $exposeErrorMessage = false,
    ): self {
        return self::fromChunks($agent->stream($input), $messageId, $exposeErrorMessage);
    }

    /** @return \Generator<int, string> one `data: ...\n\n` (or `data: [DONE]\n\n`) line per yield */
    public function parts(): \Generator
    {
        return $this->parts;
    }

    /** A ready PSR-7 response: SSE headers, lazy body (see {@see GeneratorStream}). */
    public function toResponse(): ResponseInterface
    {
        return new Psr7Response(
            200,
            [
                'Content-Type' => 'text/event-stream',
                'Cache-Control' => 'no-cache',
                'Connection' => 'keep-alive',
                'x-vercel-ai-ui-message-stream' => 'v1',
                'X-Accel-Buffering' => 'no',
            ],
            new GeneratorStream($this->parts),
        );
    }

    /** Plain-PHP helper for apps without a PSR-7 emitter: echoes each part and flushes it immediately. */
    public function emit(): void
    {
        foreach ($this->parts as $part) {
            echo $part;
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            flush();
        }
    }

    /** @param iterable<StreamChunk> $chunks @return \Generator<int, string> */
    private static function generate(iterable $chunks, string $messageId, bool $exposeErrorMessage): \Generator
    {
        yield self::encode(['type' => 'start', 'messageId' => $messageId]);

        $stepOpen = false;
        $textOpen = false;
        $textId = null;
        $textCounter = 0;
        $reasoningOpen = false;
        $reasoningId = null;
        $reasoningCounter = 0;
        /** @var array<int, array{id: ?string, name: ?string, started: bool}> $toolState */
        $toolState = [];

        try {
            foreach ($chunks as $chunk) {
                if (!$stepOpen) {
                    yield self::encode(['type' => 'start-step']);
                    $stepOpen = true;
                }

                if ($chunk->reasoningDelta !== '') {
                    if (!$reasoningOpen) {
                        $reasoningId = $messageId . '-reasoning-' . $reasoningCounter++;
                        yield self::encode(['type' => 'reasoning-start', 'id' => $reasoningId]);
                        $reasoningOpen = true;
                    }
                    yield self::encode(['type' => 'reasoning-delta', 'id' => $reasoningId, 'delta' => $chunk->reasoningDelta]);
                }

                foreach ($chunk->toolCallDeltas as $tcd) {
                    if (!isset($toolState[$tcd->index])) {
                        $toolState[$tcd->index] = ['id' => $tcd->id, 'name' => $tcd->name, 'started' => false];
                    } else {
                        if ($tcd->id !== null) {
                            $toolState[$tcd->index]['id'] = $tcd->id;
                        }
                        if ($tcd->name !== null) {
                            $toolState[$tcd->index]['name'] = $tcd->name;
                        }
                    }

                    $entry = $toolState[$tcd->index];
                    if (!$entry['started'] && $entry['id'] !== null && $entry['name'] !== null) {
                        if ($reasoningOpen) {
                            yield self::encode(['type' => 'reasoning-end', 'id' => $reasoningId]);
                            $reasoningOpen = false;
                        }
                        if ($textOpen) {
                            yield self::encode(['type' => 'text-end', 'id' => $textId]);
                            $textOpen = false;
                        }
                        yield self::encode([
                            'type' => 'tool-input-start',
                            'toolCallId' => $entry['id'],
                            'toolName' => $entry['name'],
                        ]);
                        $toolState[$tcd->index]['started'] = true;
                        $entry = $toolState[$tcd->index];
                    }

                    if ($tcd->argumentsDelta !== '') {
                        yield self::encode([
                            'type' => 'tool-input-delta',
                            'toolCallId' => $entry['id'],
                            'inputTextDelta' => $tcd->argumentsDelta,
                        ]);
                    }
                }

                if ($chunk->delta !== '') {
                    if ($reasoningOpen) {
                        yield self::encode(['type' => 'reasoning-end', 'id' => $reasoningId]);
                        $reasoningOpen = false;
                    }
                    if (!$textOpen) {
                        $textId = $messageId . '-text-' . $textCounter++;
                        yield self::encode(['type' => 'text-start', 'id' => $textId]);
                        $textOpen = true;
                    }
                    yield self::encode(['type' => 'text-delta', 'id' => $textId, 'delta' => $chunk->delta]);
                }

                $turnEndsWithToolCalls = $chunk->response !== null && $chunk->response->hasToolCalls()
                    && ($chunk->toolResults !== [] || $chunk->finished);

                if ($turnEndsWithToolCalls) {
                    if ($reasoningOpen) {
                        yield self::encode(['type' => 'reasoning-end', 'id' => $reasoningId]);
                        $reasoningOpen = false;
                    }
                    if ($textOpen) {
                        yield self::encode(['type' => 'text-end', 'id' => $textId]);
                        $textOpen = false;
                    }

                    foreach ($chunk->response->toolCalls as $toolCall) {
                        yield self::encode([
                            'type' => 'tool-input-available',
                            'toolCallId' => $toolCall->id,
                            'toolName' => $toolCall->name,
                            'input' => $toolCall->arguments === [] ? new \stdClass() : $toolCall->arguments,
                        ]);
                    }

                    foreach ($chunk->toolResults as $toolResult) {
                        yield self::encode([
                            'type' => 'tool-output-available',
                            'toolCallId' => $toolResult->toolCallId,
                            'output' => $toolResult->content,
                        ]);
                    }
                }

                if ($chunk->finished) {
                    if ($reasoningOpen) {
                        yield self::encode(['type' => 'reasoning-end', 'id' => $reasoningId]);
                        $reasoningOpen = false;
                    }
                    if ($textOpen) {
                        yield self::encode(['type' => 'text-end', 'id' => $textId]);
                        $textOpen = false;
                    }
                    yield self::encode(['type' => 'finish-step']);
                    yield self::encode(self::finishPart($chunk->response));
                    yield "data: [DONE]\n\n";

                    return;
                }

                if ($chunk->toolResults !== []) {
                    yield self::encode(['type' => 'finish-step']);
                    $stepOpen = false;
                    $toolState = [];
                }
            }
        } catch (\Throwable $e) {
            $errorText = $exposeErrorMessage ? $e->getMessage() : 'An error occurred.';
            yield self::encode(['type' => 'error', 'errorText' => $errorText]);
            yield "data: [DONE]\n\n";
        }
    }

    /** @return array<string, mixed> */
    private static function finishPart(?InternalResponse $response): array
    {
        $finishReason = match ($response?->finishReason) {
            FinishReason::Stop => 'stop',
            FinishReason::Length => 'length',
            FinishReason::ContentFilter => 'content-filter',
            FinishReason::ToolCalls => 'tool-calls',
            FinishReason::Error => 'error',
            default => 'other',
        };

        $cost = $response?->cost;

        return [
            'type' => 'finish',
            'finishReason' => $finishReason,
            'messageMetadata' => [
                'usage' => [
                    'promptTokens' => $response?->usage->promptTokens ?? 0,
                    'completionTokens' => $response?->usage->completionTokens ?? 0,
                    'totalTokens' => $response?->usage->totalTokens ?? 0,
                ],
                'cost' => $cost !== null ? [
                    'inputCost' => $cost->inputCost,
                    'outputCost' => $cost->outputCost,
                    'total' => $cost->total,
                    'currency' => $cost->currency,
                    'priceAsOf' => $cost->priceAsOf,
                    'isUpperBound' => $cost->isUpperBound,
                ] : null,
                'provider' => $response?->providerName,
            ],
        ];
    }

    /** @param array<string, mixed> $part */
    private static function encode(array $part): string
    {
        return 'data: ' . json_encode($part, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n\n";
    }
}
