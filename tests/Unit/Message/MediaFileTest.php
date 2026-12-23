<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Message;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Exception\MediaFileException;
use MacroLLM\Message\MediaFile;
use PHPUnit\Framework\TestCase;

final class MediaFileTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/mediafile-test-' . uniqid('', true);
        mkdir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        MediaFile::setHttpHandlerFactoryForTesting(null);
        array_map('unlink', glob($this->tmpDir . '/*'));
        rmdir($this->tmpDir);
    }

    private function mockStack(array $queue): \Closure
    {
        $stack = HandlerStack::create(new MockHandler($queue));

        return fn () => $stack;
    }

    // --- fromPath ---

    public function test_from_path_reads_existing_file_and_detects_mime_from_extension(): void
    {
        $path = $this->tmpDir . '/a.png';
        file_put_contents($path, 'pngbytes');

        $media = MediaFile::fromPath($path);

        self::assertSame('image/png', $media->mimeType());
        self::assertSame(base64_encode('pngbytes'), $media->base64());
        self::assertSame('a.png', $media->filename());
        self::assertFalse($media->isUrl());
    }

    public function test_from_path_rejects_missing_file(): void
    {
        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('does not exist or is not readable');
        MediaFile::fromPath($this->tmpDir . '/missing.wav');
    }

    public function test_from_path_rejects_unknown_extension_without_explicit_mime(): void
    {
        $path = $this->tmpDir . '/a.xyz';
        file_put_contents($path, 'data');

        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('Cannot determine MIME type');
        MediaFile::fromPath($path);
    }

    public function test_from_path_honors_explicit_mime_type(): void
    {
        $path = $this->tmpDir . '/a.xyz';
        file_put_contents($path, 'data');

        $media = MediaFile::fromPath($path, 'application/custom');
        self::assertSame('application/custom', $media->mimeType());
    }

    // --- fromBase64 ---

    public function test_from_base64_accepts_strict_base64(): void
    {
        $media = MediaFile::fromBase64(base64_encode('hello'), 'audio/wav');
        self::assertSame('audio/wav', $media->mimeType());
        self::assertSame('hello', $media->bytes());
    }

    public function test_from_base64_rejects_invalid_base64(): void
    {
        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('not valid strict base64');
        MediaFile::fromBase64('not base64 !!! @@@', 'audio/wav');
    }

    // --- fromUrl: scheme rejection ---

    public function test_from_url_accepts_http_and_https(): void
    {
        self::assertTrue(MediaFile::fromUrl('http://example.com/a.wav')->isUrl());
        self::assertTrue(MediaFile::fromUrl('https://example.com/a.wav')->isUrl());
    }

    public function test_from_url_rejects_file_scheme(): void
    {
        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('http:// or https://');
        MediaFile::fromUrl('file:///etc/passwd');
    }

    public function test_from_url_rejects_php_scheme(): void
    {
        $this->expectException(MediaFileException::class);
        MediaFile::fromUrl('php://filter/resource=index.php');
    }

    public function test_from_url_rejects_ftp_scheme(): void
    {
        $this->expectException(MediaFileException::class);
        MediaFile::fromUrl('ftp://example.com/a.wav');
    }

    // --- fromUrl: lazy fetch ---

    public function test_from_url_does_not_fetch_at_construction(): void
    {
        MediaFile::setHttpHandlerFactoryForTesting(function (): void {
            self::fail('No HTTP request should be made at construction time.');
        });

        MediaFile::fromUrl('https://example.com/a.wav');

        self::assertTrue(true); // reached without the failing handler firing
    }

    public function test_from_url_fetches_exactly_once_across_two_base64_calls(): void
    {
        $calls = 0;
        $stack = HandlerStack::create(new MockHandler([
            function () use (&$calls) {
                $calls++;
                return new Response(200, ['Content-Type' => 'audio/wav'], 'wavbytes');
            },
        ]));
        MediaFile::setHttpHandlerFactoryForTesting(fn () => $stack);

        $media = MediaFile::fromUrl('https://example.com/a.wav');
        $first  = $media->base64();
        $second = $media->base64();

        self::assertSame($first, $second);
        self::assertSame(base64_encode('wavbytes'), $first);
        self::assertSame(1, $calls);
    }

    public function test_from_url_non_2xx_response_throws(): void
    {
        MediaFile::setHttpHandlerFactoryForTesting($this->mockStack([
            new Response(404, [], 'not found'),
        ]));

        $media = MediaFile::fromUrl('https://example.com/missing.wav');

        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('https://example.com/missing.wav');
        $this->expectExceptionMessage('404');
        $media->base64();
    }

    public function test_from_url_too_large_via_content_length_header(): void
    {
        MediaFile::setHttpHandlerFactoryForTesting($this->mockStack([
            new Response(200, ['Content-Length' => '100'], 'x'),
        ]));

        $media = MediaFile::fromUrl('https://example.com/big.wav', maxBytes: 10);

        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('exceeds the 10 byte limit');
        $media->base64();
    }

    public function test_from_url_too_large_via_actual_body_without_declared_length(): void
    {
        MediaFile::setHttpHandlerFactoryForTesting($this->mockStack([
            new Response(200, [], str_repeat('x', 1000)),
        ]));

        $media = MediaFile::fromUrl('https://example.com/big.wav', maxBytes: 10);

        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('exceeds the 10 byte limit');
        $media->base64();
    }

    public function test_from_url_mime_from_content_type_header(): void
    {
        MediaFile::setHttpHandlerFactoryForTesting($this->mockStack([
            new Response(200, ['Content-Type' => 'audio/mpeg; charset=binary'], 'mp3bytes'),
        ]));

        $media = MediaFile::fromUrl('https://example.com/a');
        self::assertSame('audio/mpeg', $media->mimeType());
    }

    public function test_from_url_mime_from_extension_when_no_content_type(): void
    {
        MediaFile::setHttpHandlerFactoryForTesting($this->mockStack([
            new Response(200, [], 'wavbytes'),
        ]));

        $media = MediaFile::fromUrl('https://example.com/a.wav');
        self::assertSame('audio/wav', $media->mimeType());
    }

    public function test_from_url_filename_from_last_path_segment(): void
    {
        $media = MediaFile::fromUrl('https://example.com/path/to/a.wav');
        self::assertSame('a.wav', $media->filename());
    }

    // --- from(): auto-detect ---

    public function test_from_detects_data_uri(): void
    {
        $media = MediaFile::from('data:audio/wav;base64,' . base64_encode('abc'));
        self::assertSame('audio/wav', $media->mimeType());
        self::assertSame('abc', $media->bytes());
        self::assertFalse($media->isUrl());
    }

    public function test_from_detects_http_url(): void
    {
        $media = MediaFile::from('http://example.com/a.wav');
        self::assertTrue($media->isUrl());
        self::assertSame('http://example.com/a.wav', $media->url());
    }

    public function test_from_detects_https_url_case_insensitive(): void
    {
        $media = MediaFile::from('HTTPS://example.com/a.wav');
        self::assertTrue($media->isUrl());
    }

    public function test_from_rejects_other_schemes(): void
    {
        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('http:// or https://');
        MediaFile::from('file:///etc/passwd');
    }

    public function test_from_detects_existing_file_path_over_base64_lookalike(): void
    {
        // A filename that itself looks like valid base64 must still be treated as a path.
        $path = $this->tmpDir . '/YWJj.wav'; // "YWJj" decodes as base64 too
        file_put_contents($path, 'realwav');

        $media = MediaFile::from($path);
        self::assertFalse($media->isUrl());
        self::assertSame('realwav', $media->bytes());
        self::assertSame('audio/wav', $media->mimeType());
    }

    public function test_from_detects_base64_with_explicit_mime(): void
    {
        $media = MediaFile::from(base64_encode('rawbytes'), 'application/octet-stream');
        self::assertSame('application/octet-stream', $media->mimeType());
        self::assertSame('rawbytes', $media->bytes());
    }

    public function test_from_sniffs_wav_magic_bytes(): void
    {
        $wav = 'RIFF' . pack('V', 36) . 'WAVE' . str_repeat("\x00", 8);
        $media = MediaFile::from(base64_encode($wav));
        self::assertSame('audio/wav', $media->mimeType());
    }

    public function test_from_sniffs_webp_magic_bytes(): void
    {
        $webp = 'RIFF' . pack('V', 36) . 'WEBP' . str_repeat("\x00", 8);
        $media = MediaFile::from(base64_encode($webp));
        self::assertSame('image/webp', $media->mimeType());
    }

    public function test_from_sniffs_mp3_id3_magic_bytes(): void
    {
        $mp3 = "ID3" . str_repeat("\x00", 10);
        $media = MediaFile::from(base64_encode($mp3));
        self::assertSame('audio/mpeg', $media->mimeType());
    }

    public function test_from_sniffs_ogg_magic_bytes(): void
    {
        $media = MediaFile::from(base64_encode('OggS' . str_repeat("\x00", 10)));
        self::assertSame('audio/ogg', $media->mimeType());
    }

    public function test_from_sniffs_flac_magic_bytes(): void
    {
        $media = MediaFile::from(base64_encode('fLaC' . str_repeat("\x00", 10)));
        self::assertSame('audio/flac', $media->mimeType());
    }

    public function test_from_sniffs_png_magic_bytes(): void
    {
        $png = "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 10);
        $media = MediaFile::from(base64_encode($png));
        self::assertSame('image/png', $media->mimeType());
    }

    public function test_from_sniffs_jpeg_magic_bytes(): void
    {
        $jpeg = "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 10);
        $media = MediaFile::from(base64_encode($jpeg));
        self::assertSame('image/jpeg', $media->mimeType());
    }

    public function test_from_sniffs_gif_magic_bytes(): void
    {
        $media = MediaFile::from(base64_encode('GIF89a' . str_repeat("\x00", 10)));
        self::assertSame('image/gif', $media->mimeType());
    }

    public function test_from_rejects_ambiguous_base64_without_mime(): void
    {
        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('MIME type could not be sniffed');
        MediaFile::from(base64_encode('unsniffable-random-bytes'));
    }

    public function test_from_rejects_input_that_is_neither_url_file_nor_base64(): void
    {
        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('neither an http(s) URL');
        MediaFile::from('this is definitely not base64 nor a path @@@###');
    }
}
