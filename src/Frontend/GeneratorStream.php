<?php

declare(strict_types=1);

namespace MacroLLM\Frontend;

use Psr\Http\Message\StreamInterface;

/**
 * A forward-only, non-seekable PSR-7 stream backed by a generator of strings. Pulled lazily: `read()` draws only
 * as many bytes as asked for, buffering any leftover from the generator's last chunk — so a caller that reads a
 * small prefix never forces the whole generator to run, which is the point of using it for an SSE response body.
 */
final class GeneratorStream implements StreamInterface
{
    private string $buffer = '';
    private bool $generatorDone = false;

    /** @param \Generator<int, string> $generator */
    public function __construct(private readonly \Generator $generator)
    {
    }

    public function __toString(): string
    {
        return $this->getContents();
    }

    public function close(): void
    {
        $this->generatorDone = true;
        $this->buffer = '';
    }

    public function detach()
    {
        $this->close();

        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        throw new \RuntimeException('GeneratorStream is not seekable.');
    }

    public function eof(): bool
    {
        return $this->generatorDone && $this->buffer === '';
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek($offset, $whence = SEEK_SET): void
    {
        throw new \RuntimeException('GeneratorStream is not seekable.');
    }

    public function rewind(): void
    {
        throw new \RuntimeException('GeneratorStream is not seekable.');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write($string): int
    {
        throw new \RuntimeException('GeneratorStream is not writable.');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read($length): string
    {
        while (!$this->generatorDone && strlen($this->buffer) < $length) {
            if (!$this->generator->valid()) {
                $this->generatorDone = true;
                break;
            }

            $this->buffer .= $this->generator->current();
            $this->generator->next();
        }

        $chunk = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, strlen($chunk));

        return $chunk;
    }

    public function getContents(): string
    {
        $contents = '';
        while (!$this->eof()) {
            $contents .= $this->read(8192);
        }

        return $contents;
    }

    public function getMetadata($key = null)
    {
        return $key === null ? [] : null;
    }
}
