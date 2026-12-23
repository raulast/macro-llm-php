<?php

declare(strict_types=1);

namespace MacroLLM\Http;

use Psr\Http\Message\StreamInterface;

/**
 * Splits a live PSR-7 body into complete SSE events as bytes arrive, instead of waiting for the
 * whole response. An event ends at a blank line (`\n\n` or `\r\n\r\n`); a read that lands in the
 * middle of an event (including mid multi-byte UTF-8 character) is buffered until a later read
 * completes it, so nothing is ever parsed or yielded half-formed. The last event is flushed at EOF
 * even when the body has no trailing blank line.
 */
final class SseEventReader
{
    /** @return \Generator<int, string> */
    public static function events(StreamInterface $body, int $chunkSize = 8192): \Generator
    {
        $buffer = '';

        while (!$body->eof()) {
            $buffer .= $body->read($chunkSize);

            while (($event = self::extractEvent($buffer)) !== null) {
                yield $event;
            }
        }

        $remainder = rtrim($buffer, "\r\n");
        if ($remainder !== '') {
            yield $remainder;
        }
    }

    private static function extractEvent(string &$buffer): ?string
    {
        if (!preg_match('/\r?\n\r?\n/', $buffer, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        [$separator, $offset] = $match[0];
        $event = substr($buffer, 0, $offset);
        $buffer = substr($buffer, $offset + strlen($separator));

        return $event;
    }
}
