<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Message;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Exception\MediaFileException;
use MacroLLM\Message\MediaFile;
use MacroLLM\Message\MediaPolicy;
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
        array_map('unlink', glob($this->tmpDir . '/*'));
        rmdir($this->tmpDir);
    }

    private function publicPolicy(array $queue): MediaPolicy
    {
        $stack = HandlerStack::create(new MockHandler($queue));

        return MediaPolicy::default()
            ->withHttpHandlerFactory(fn () => $stack)
            ->withDnsResolver(fn () => ['93.184.216.34']);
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

    public function test_from_path_is_unaffected_by_allowed_path_roots(): void
    {
        $path = $this->tmpDir . '/a.wav';
        file_put_contents($path, 'AUDIO');

        // fromPath() is explicit intent: allowed even though $path is not under any configured root.
        $media = MediaFile::fromPath($path);
        self::assertSame('AUDIO', $media->bytes());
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
        $policy = MediaPolicy::default()->withHttpHandlerFactory(function (): void {
            self::fail('No HTTP request should be made at construction time.');
        })->withDnsResolver(function (): void {
            self::fail('No DNS resolution should happen at construction time.');
        });

        MediaFile::fromUrl('https://example.com/a.wav', policy: $policy);

        self::assertTrue(true); // reached without the failing handler firing
    }

    public function test_from_url_fetches_exactly_once_across_two_base64_calls(): void
    {
        $calls = 0;
        $policy = $this->publicPolicy([
            function () use (&$calls) {
                $calls++;
                return new Response(200, ['Content-Type' => 'audio/wav'], 'wavbytes');
            },
        ]);

        $media = MediaFile::fromUrl('https://example.com/a.wav', policy: $policy);
        $first  = $media->base64();
        $second = $media->base64();

        self::assertSame($first, $second);
        self::assertSame(base64_encode('wavbytes'), $first);
        self::assertSame(1, $calls);
    }

    public function test_bytes_does_not_redecode_a_cached_base64_for_url_source(): void
    {
        $policy = $this->publicPolicy([new Response(200, ['Content-Type' => 'audio/wav'], 'wavbytes')]);
        $media  = MediaFile::fromUrl('https://example.com/a.wav', policy: $policy);

        self::assertSame('wavbytes', $media->bytes());
        self::assertSame(base64_encode('wavbytes'), $media->base64());
    }

    public function test_from_url_non_2xx_response_throws(): void
    {
        $policy = $this->publicPolicy([new Response(404, [], 'not found')]);
        $media = MediaFile::fromUrl('https://example.com/missing.wav', policy: $policy);

        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('https://example.com/missing.wav');
        $this->expectExceptionMessage('404');
        $media->base64();
    }

    public function test_from_url_too_large_via_content_length_header(): void
    {
        $policy = $this->publicPolicy([new Response(200, ['Content-Length' => '100'], 'x')]);
        $media = MediaFile::fromUrl('https://example.com/big.wav', maxBytes: 10, policy: $policy);

        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('exceeds the 10 byte limit');
        $media->base64();
    }

    public function test_from_url_too_large_via_actual_body_without_declared_length(): void
    {
        $policy = $this->publicPolicy([new Response(200, [], str_repeat('x', 1000))]);
        $media = MediaFile::fromUrl('https://example.com/big.wav', maxBytes: 10, policy: $policy);

        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('exceeds the 10 byte limit');
        $media->base64();
    }

    public function test_from_url_mime_from_content_type_header(): void
    {
        $policy = $this->publicPolicy([new Response(200, ['Content-Type' => 'audio/mpeg; charset=binary'], 'mp3bytes')]);
        $media = MediaFile::fromUrl('https://example.com/a', policy: $policy);
        self::assertSame('audio/mpeg', $media->mimeType());
    }

    public function test_from_url_mime_from_extension_when_no_content_type(): void
    {
        $policy = $this->publicPolicy([new Response(200, [], 'wavbytes')]);
        $media = MediaFile::fromUrl('https://example.com/a.wav', policy: $policy);
        self::assertSame('audio/wav', $media->mimeType());
    }

    public function test_from_url_filename_from_last_path_segment(): void
    {
        $media = MediaFile::fromUrl('https://example.com/path/to/a.wav');
        self::assertSame('a.wav', $media->filename());
    }

    // --- SSRF: default policy blocks private/reserved networks ---

    /** @return list<array{0: string}> */
    public static function privateIpProvider(): array
    {
        return [
            'loopback v4'          => ['127.0.0.1'],
            'this-network'         => ['0.5.5.5'],
            'rfc1918 10/8'         => ['10.1.2.3'],
            'rfc1918 172.16/12'    => ['172.16.5.5'],
            'rfc1918 192.168/16'   => ['192.168.1.1'],
            'link-local v4'        => ['169.254.169.254'],
            'cgnat 100.64/10'      => ['100.64.0.1'],
            'loopback v6'          => ['::1'],
            'unique-local v6'      => ['fc00::1'],
            'link-local v6'        => ['fe80::1'],
            'v4-mapped-v6 private' => ['::ffff:127.0.0.1'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateIpProvider')]
    public function test_fetch_rejects_private_and_reserved_ip_by_default(string $ip): void
    {
        $stack = HandlerStack::create(new MockHandler([
            function (): void {
                self::fail('No HTTP request should be made for a blocked IP.');
            },
        ]));
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn () => [$ip])
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://blocked.test/a.wav', policy: $policy);

        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('blocked.test');
        $this->expectExceptionMessage('allowPrivateNetworks');
        $media->base64();
    }

    public function test_fetch_rejects_hostname_with_one_public_and_one_private_address(): void
    {
        $calls = 0;
        $stack = HandlerStack::create(new MockHandler([
            function () use (&$calls) {
                $calls++;
                self::fail('No HTTP request should be made when any resolved address is private.');
            },
        ]));
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn () => ['93.184.216.34', '10.0.0.5'])
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://mixed.test/a.wav', policy: $policy);

        try {
            $media->base64();
            self::fail('Expected a MediaFileException.');
        } catch (MediaFileException $e) {
            self::assertStringContainsString('mixed.test', $e->getMessage());
            self::assertStringContainsString('allowPrivateNetworks', $e->getMessage());
        }
        self::assertSame(0, $calls);
    }

    public function test_fetch_allows_private_ip_when_policy_opts_in(): void
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], 'ok')]));
        $policy = MediaPolicy::default()
            ->withAllowPrivateNetworks(true)
            ->withDnsResolver(fn () => ['127.0.0.1'])
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://blocked.test/a.wav', policy: $policy);

        self::assertSame('ok', $media->bytes());
    }

    public function test_fetch_allows_public_ip_by_default(): void
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], 'ok')]));
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn () => ['93.184.216.34'])
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://example.test/a.wav', policy: $policy);

        self::assertSame('ok', $media->bytes());
    }

    public function test_fetch_pins_the_connection_to_the_validated_ip(): void
    {
        $stack = HandlerStack::create(new MockHandler([
            function (\Psr\Http\Message\RequestInterface $request, array $options) {
                self::assertArrayHasKey('curl', $options);
                self::assertArrayHasKey(CURLOPT_RESOLVE, $options['curl']);
                self::assertSame(['pin.test:80:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);

                return new Response(200, [], 'ok');
            },
        ]));
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn () => ['93.184.216.34'])
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://pin.test/a.wav', policy: $policy);

        self::assertSame('ok', $media->bytes());
    }

    // --- SSRF: redirects re-validated per hop ---

    public function test_redirect_to_private_ip_is_rejected_by_default(): void
    {
        $responses = [
            new Response(302, ['Location' => 'http://evil.test/a.wav']),
        ];
        $stack = HandlerStack::create(new MockHandler($responses));
        $policy = MediaPolicy::default()
            ->withDnsResolver(function (string $host) {
                return $host === 'evil.test' ? ['10.0.0.1'] : ['93.184.216.34'];
            })
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://safe.test/a.wav', policy: $policy);

        $this->expectException(MediaFileException::class);
        $media->base64();
    }

    public function test_redirect_to_private_ip_is_allowed_when_policy_opts_in(): void
    {
        $responses = [
            new Response(302, ['Location' => 'http://evil.test/a.wav']),
            new Response(200, [], 'ok'),
        ];
        $stack = HandlerStack::create(new MockHandler($responses));
        $policy = MediaPolicy::default()
            ->withAllowPrivateNetworks(true)
            ->withDnsResolver(function (string $host) {
                return $host === 'evil.test' ? ['10.0.0.1'] : ['93.184.216.34'];
            })
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://safe.test/a.wav', policy: $policy);

        self::assertSame('ok', $media->bytes());
    }

    public function test_redirect_to_file_scheme_is_rejected(): void
    {
        $responses = [new Response(302, ['Location' => 'file:///etc/passwd'])];
        $stack = HandlerStack::create(new MockHandler($responses));
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn () => ['93.184.216.34'])
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://safe.test/a.wav', policy: $policy);

        $this->expectException(MediaFileException::class);
        $media->base64();
    }

    public function test_redirect_to_ftp_scheme_is_rejected(): void
    {
        $responses = [new Response(302, ['Location' => 'ftp://example.com/a.wav'])];
        $stack = HandlerStack::create(new MockHandler($responses));
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn () => ['93.184.216.34'])
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://safe.test/a.wav', policy: $policy);

        $this->expectException(MediaFileException::class);
        $media->base64();
    }

    public function test_fourth_redirect_hop_is_rejected(): void
    {
        $responses = [
            new Response(302, ['Location' => 'http://safe.test/1']),
            new Response(302, ['Location' => 'http://safe.test/2']),
            new Response(302, ['Location' => 'http://safe.test/3']),
            new Response(302, ['Location' => 'http://safe.test/4']),
            new Response(200, [], 'ok'),
        ];
        $stack = HandlerStack::create(new MockHandler($responses));
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn () => ['93.184.216.34'])
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://safe.test/0', policy: $policy);

        $this->expectException(MediaFileException::class);
        $media->bytes();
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

    public function test_from_with_default_policy_never_reads_a_readable_path(): void
    {
        $existing = $this->tmpDir . '/secret.wav';
        file_put_contents($existing, 'SECRET');
        $missing = $this->tmpDir . '/missing.wav';

        $existingMessage = null;
        try {
            MediaFile::from($existing);
        } catch (MediaFileException $e) {
            $existingMessage = $e->getMessage();
        }
        $missingMessage = null;
        try {
            MediaFile::from($missing);
        } catch (MediaFileException $e) {
            $missingMessage = $e->getMessage();
        }

        self::assertNotNull($existingMessage);
        self::assertNotNull($missingMessage);
        self::assertStringContainsString('neither an http(s) URL', $existingMessage);
        self::assertStringContainsString('neither an http(s) URL', $missingMessage);
        // Same wording whether the path exists or not: no existence leak.
        foreach (['readable', 'found'] as $leak) {
            self::assertStringNotContainsStringIgnoringCase($leak, $existingMessage);
            self::assertStringNotContainsStringIgnoringCase($leak, $missingMessage);
        }
    }

    public function test_from_reads_path_inside_an_allowed_root(): void
    {
        $path = $this->tmpDir . '/a.wav';
        file_put_contents($path, 'AUDIO');
        $policy = MediaPolicy::default()->withAllowedPathRoots([$this->tmpDir]);

        $media = MediaFile::from($path, policy: $policy);
        self::assertSame('AUDIO', $media->bytes());
        self::assertFalse($media->isUrl());
    }

    public function test_from_rejects_path_outside_any_allowed_root(): void
    {
        $other = sys_get_temp_dir() . '/mediafile-other-' . uniqid('', true);
        mkdir($other);
        $path = $other . '/a.wav';
        file_put_contents($path, 'AUDIO');
        $policy = MediaPolicy::default()->withAllowedPathRoots([$this->tmpDir]);

        try {
            $this->expectException(MediaFileException::class);
            MediaFile::from($path, policy: $policy);
        } finally {
            unlink($path);
            rmdir($other);
        }
    }

    public function test_from_rejects_prefix_collision_directory(): void
    {
        $evilDir = rtrim($this->tmpDir, '/') . '-evil';
        mkdir($evilDir);
        $path = $evilDir . '/a.wav';
        file_put_contents($path, 'AUDIO');
        $policy = MediaPolicy::default()->withAllowedPathRoots([$this->tmpDir]);

        try {
            $this->expectException(MediaFileException::class);
            MediaFile::from($path, policy: $policy);
        } finally {
            unlink($path);
            rmdir($evilDir);
        }
    }

    public function test_from_rejects_dot_dot_traversal_escaping_the_root(): void
    {
        $outside = sys_get_temp_dir() . '/mediafile-outside-' . uniqid('', true);
        mkdir($outside);
        $path = $outside . '/secret.wav';
        file_put_contents($path, 'SECRET');
        $traversal = $this->tmpDir . '/../' . basename($outside) . '/secret.wav';
        $policy = MediaPolicy::default()->withAllowedPathRoots([$this->tmpDir]);

        try {
            $this->expectException(MediaFileException::class);
            MediaFile::from($traversal, policy: $policy);
        } finally {
            unlink($path);
            rmdir($outside);
        }
    }

    public function test_from_rejects_symlink_escaping_the_root(): void
    {
        $outside = sys_get_temp_dir() . '/mediafile-link-target-' . uniqid('', true);
        mkdir($outside);
        $target = $outside . '/secret.wav';
        file_put_contents($target, 'SECRET');
        $link = $this->tmpDir . '/link.wav';
        symlink($target, $link);
        $policy = MediaPolicy::default()->withAllowedPathRoots([$this->tmpDir]);

        try {
            $this->expectException(MediaFileException::class);
            MediaFile::from($link, policy: $policy);
        } finally {
            unlink($link);
            unlink($target);
            rmdir($outside);
        }
    }

    public function test_from_detects_existing_file_path_over_base64_lookalike(): void
    {
        // A filename that itself looks like valid base64 must still be treated as a path.
        $path = $this->tmpDir . '/YWJj.wav'; // "YWJj" decodes as base64 too
        file_put_contents($path, 'realwav');
        $policy = MediaPolicy::default()->withAllowedPathRoots([$this->tmpDir]);

        $media = MediaFile::from($path, policy: $policy);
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

    // --- redirect hops: per-hop DNS pinning (T8d finding 1) ---

    public function test_redirect_hop_is_rejected_before_the_second_request_when_its_host_resolves_private(): void
    {
        $stack = HandlerStack::create(new MockHandler([
            new Response(302, ['Location' => 'http://evil.test/a.wav']),
            // No second entry: a second request must never be issued.
        ]));
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn (string $host) => $host === 'evil.test' ? ['10.0.0.1'] : ['93.184.216.34'])
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://safe.test/a.wav', policy: $policy);

        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('evil.test');
        $media->base64();
    }

    public function test_each_redirect_hop_is_pinned_to_its_own_validated_host(): void
    {
        $seen = [];
        $stack = HandlerStack::create(new MockHandler([
            function (\Psr\Http\Message\RequestInterface $request, array $options) use (&$seen) {
                $seen[] = $options['curl'][CURLOPT_RESOLVE] ?? null;

                return new Response(302, ['Location' => 'http://hop2.test/b.wav']);
            },
            function (\Psr\Http\Message\RequestInterface $request, array $options) use (&$seen) {
                $seen[] = $options['curl'][CURLOPT_RESOLVE] ?? null;

                return new Response(200, [], 'ok');
            },
        ]));
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn (string $host) => $host === 'hop2.test' ? ['93.184.216.99'] : ['93.184.216.34'])
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://hop1.test/a.wav', policy: $policy);

        self::assertSame('ok', $media->bytes());
        self::assertSame(['hop1.test:80:93.184.216.34'], $seen[0]);
        self::assertSame(['hop2.test:80:93.184.216.99'], $seen[1]);
    }

    public function test_a_relative_redirect_is_resolved_against_the_current_url_and_pinned_as_that_host(): void
    {
        $seen = [];
        $stack = HandlerStack::create(new MockHandler([
            function (\Psr\Http\Message\RequestInterface $request, array $options) use (&$seen) {
                $seen[] = [(string) $request->getUri(), $options['curl'][CURLOPT_RESOLVE] ?? null];

                return new Response(302, ['Location' => '/b.wav']);
            },
            function (\Psr\Http\Message\RequestInterface $request, array $options) use (&$seen) {
                $seen[] = [(string) $request->getUri(), $options['curl'][CURLOPT_RESOLVE] ?? null];

                return new Response(200, [], 'ok');
            },
        ]));
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn () => ['93.184.216.34'])
            ->withHttpHandlerFactory(fn () => $stack);

        self::assertSame('ok', MediaFile::fromUrl('http://hop1.test/dir/a.wav', policy: $policy)->bytes());
        self::assertSame(['http://hop1.test/b.wav', ['hop1.test:80:93.184.216.34']], $seen[1]);
    }

    public function test_a_redirected_fetch_is_cached_and_never_repeated(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(302, ['Location' => 'http://hop2.test/b.wav']),
            new Response(200, ['Content-Type' => 'audio/wav'], 'RIFFdata'),
        ]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn () => ['93.184.216.34'])
            ->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://hop1.test/a.wav', policy: $policy);

        self::assertSame('RIFFdata', $media->bytes());
        self::assertSame(base64_encode('RIFFdata'), $media->base64());
        self::assertSame('RIFFdata', $media->bytes());
        self::assertCount(2, $history, 'one request per hop, and none after the first full fetch');
    }

    public function test_the_default_transport_is_an_explicit_curl_handler(): void
    {
        // Guzzle's own choice wraps curl with a StreamHandler for `stream: true`, which ignores CURLOPT_RESOLVE and
        // would silently drop the DNS pin. The default (no test seam) must therefore be an explicit CurlHandler.
        $media = MediaFile::fromUrl('http://example.test/a.wav', policy: MediaPolicy::default()->withCurlProbe(fn () => true));
        $stack = (new \ReflectionMethod($media, 'resolveHandler'))->invoke($media);

        self::assertInstanceOf(HandlerStack::class, $stack);
        $handler = (new \ReflectionProperty(HandlerStack::class, 'handler'))->getValue($stack);
        self::assertInstanceOf(\GuzzleHttp\Handler\CurlHandler::class, $handler);
    }

    // --- fail-closed transport (T8d finding 2) ---

    public function test_default_transport_requires_curl_when_private_networks_are_not_allowed(): void
    {
        // ext-curl is compiled into the PHP used here, so its absence is simulated per policy instance.
        // No handler factory is set: this is the DEFAULT transport path, and nothing may be sent.
        $policy = MediaPolicy::default()
            ->withDnsResolver(fn () => ['93.184.216.34'])
            ->withCurlProbe(fn () => false);
        $media = MediaFile::fromUrl('http://example.test/a.wav', policy: $policy);

        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('ext-curl');
        $media->bytes();
    }

    public function test_without_curl_private_networks_opt_in_does_not_require_pinning(): void
    {
        // With allowPrivateNetworks the package does not promise pinning, so the missing-curl guard must not fire.
        $history = [];
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'audio/wav'], 'RIFF')]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $policy = MediaPolicy::default()
            ->withAllowPrivateNetworks(true)
            ->withCurlProbe(fn () => false)
            ->withHttpHandlerFactory(fn () => $stack);

        $this->assertSame('RIFF', MediaFile::fromUrl('http://127.0.0.1/a.wav', policy: $policy)->bytes());
        $this->assertCount(1, $history);
    }

    // --- IPv6 literal URLs (T8d finding 5, advisory) ---

    /** @return list<array{0: string}> */
    public static function blockedIpv6LiteralUrlProvider(): array
    {
        return [
            'loopback'     => ['http://[::1]/a.wav'],
            'unique-local' => ['http://[fc00::1]/a.wav'],
            'link-local'   => ['http://[fe80::1]/a.wav'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('blockedIpv6LiteralUrlProvider')]
    public function test_ipv6_literal_url_is_rejected_by_default(string $url): void
    {
        $media = MediaFile::fromUrl($url);

        $this->expectException(MediaFileException::class);
        $this->expectExceptionMessage('allowPrivateNetworks');
        $media->bytes();
    }

    public function test_public_ipv6_literal_url_is_accepted(): void
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], 'ok')]));
        $policy = MediaPolicy::default()->withHttpHandlerFactory(fn () => $stack);
        $media = MediaFile::fromUrl('http://[2001:4860:4860::8888]/a.wav', policy: $policy);

        self::assertSame('ok', $media->bytes());
    }

    public function test_an_ipv6_literal_host_gets_no_resolve_entry(): void
    {
        $seen = [];
        $stack = HandlerStack::create(new MockHandler([
            function (\Psr\Http\Message\RequestInterface $request, array $options) use (&$seen) {
                $seen[] = $options['curl'] ?? [];

                return new Response(200, [], 'ok');
            },
        ]));
        $policy = MediaPolicy::default()->withHttpHandlerFactory(fn () => $stack);

        self::assertSame('ok', MediaFile::fromUrl('http://[2001:4860:4860::8888]/a.wav', policy: $policy)->bytes());
        self::assertArrayNotHasKey(CURLOPT_RESOLVE, $seen[0], 'curl never consults CURLOPT_RESOLVE for a literal IP');
    }
}
