<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Http;

use MacroLLM\Http\SseEventReader;
use MacroLLM\Tests\TestCase;
use Psr\Http\Message\StreamInterface;

/**
 * T2c — proves events are yielded as bytes arrive, not after the whole body has been read.
 */
final class SseEventReaderTest extends TestCase
{
    /** A StreamInterface double that serves pre-set chunks one `read()` call at a time and records how many
     *  `read()` calls happened. Every method besides read()/eof() throws: this double exists only to drive the
     *  reader, never to stand in for a real body elsewhere. */
    private function chunkedStream(array $pieces): StreamInterface
    {
        return new class($pieces) implements StreamInterface {
            public int $reads = 0;
            private int $cursor = 0;

            public function __construct(private array $pieces) {}

            public function read(int $length): string
            {
                $this->reads++;
                if ($this->cursor >= count($this->pieces)) {
                    return '';
                }
                return $this->pieces[$this->cursor++];
            }

            public function eof(): bool
            {
                return $this->cursor >= count($this->pieces);
            }

            public function __toString(): string { throw new \LogicException('unused'); }
            public function close(): void {}
            public function detach() { throw new \LogicException('unused'); }
            public function getSize(): ?int { return null; }
            public function tell(): int { throw new \LogicException('unused'); }
            public function isSeekable(): bool { return false; }
            public function seek(int $offset, int $whence = SEEK_SET): void { throw new \LogicException('unused'); }
            public function rewind(): void { throw new \LogicException('unused'); }
            public function isWritable(): bool { return false; }
            public function write(string $string): int { throw new \LogicException('unused'); }
            public function isReadable(): bool { return true; }
            public function getContents(): string { throw new \LogicException('unused'); }
            public function getMetadata(?string $key = null) { return null; }
        };
    }

    public function test_an_event_split_across_two_reads_is_yielded_once_complete_without_reading_past_it(): void
    {
        $stream = $this->chunkedStream([
            "data: {\"a\":1}\n",
            "\n",
            "data: {\"b\":2}\n\n",
        ]);
        $events = SseEventReader::events($stream);

        $this->assertSame('data: {"a":1}', $events->current());
        // Only the first two pieces were needed to complete the first event — proves the reader
        // did not read ahead into the second event before the consumer asked for it.
        $this->assertSame(2, $stream->reads);

        $events->next();
        $this->assertSame('data: {"b":2}', $events->current());
        $this->assertSame(3, $stream->reads);
    }

    public function test_crlf_separators_are_recognised_as_event_boundaries(): void
    {
        $stream = $this->chunkedStream(["data: one\r\n\r\ndata: two\r\n\r\n"]);
        $events = iterator_to_array(SseEventReader::events($stream), false);

        $this->assertSame(['data: one', 'data: two'], $events);
    }

    public function test_the_last_event_without_a_trailing_blank_line_is_still_flushed_at_eof(): void
    {
        $stream = $this->chunkedStream(["data: one\n\n", "data: two"]);
        $events = iterator_to_array(SseEventReader::events($stream), false);

        $this->assertSame(['data: one', 'data: two'], $events);
    }

    public function test_a_multibyte_utf8_character_split_across_two_reads_is_not_corrupted(): void
    {
        // "café" — the 'é' (0xC3 0xA9) is split between two read() calls.
        $full = "data: caf\xC3\xA9\n\n";
        $stream = $this->chunkedStream([substr($full, 0, 10), substr($full, 10)]);
        $events = iterator_to_array(SseEventReader::events($stream), false);

        $this->assertSame(['data: café'], $events);
    }

    public function test_reading_stops_as_soon_as_the_first_event_completes_even_with_many_pieces_queued(): void
    {
        $stream = $this->chunkedStream([
            "data: first\n\n",
            "data: second\n\n",
            "data: third\n\n",
        ]);
        $events = SseEventReader::events($stream);

        $this->assertSame('data: first', $events->current());
        $this->assertSame(1, $stream->reads, 'Must not read beyond the first complete event before it is consumed.');
    }
}
