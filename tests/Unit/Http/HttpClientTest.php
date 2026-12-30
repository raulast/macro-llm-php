<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Http;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Exception\ProviderRequestException;
use MacroLLM\Exception\ProviderUnreachableException;
use MacroLLM\Http\HttpClient;
use MacroLLM\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit tests for HttpClient using the ?callable $handler seam (Approach C).
 *
 * All tests use GuzzleHttp\Handler\MockHandler + HandlerStack so no real
 * network connection is made. retryDelayMs=0 prevents any real usleep wait.
 */
final class HttpClientTest extends TestCase
{
    // ---------------------------------------------------------------------------
    // Helper: build an HttpClient wired to a MockHandler + request history
    // ---------------------------------------------------------------------------

    /**
     * @param  list<\GuzzleHttp\Psr7\Response|\Throwable>  $queue     Responses or exceptions in order
     * @param  array<int, array{request: \Psr\Http\Message\RequestInterface, response?: mixed}>  &$history  Populated with each sent request
     * @param  int  $retries        Number of retry attempts (not counting the initial attempt)
     * @param  int  $retryDelayMs   Delay in ms between retries; use 0 in tests
     * @param  int|null  $connectTimeout  Optional TCP connect bound; null omits the argument
     */
    private function makeClient(
        array $queue,
        array &$history = [],
        int $retries = 0,
        int $retryDelayMs = 0,
        ?int $connectTimeout = null,
        ?string $providerName = null,
    ): HttpClient {
        $mock  = new MockHandler($queue);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        return new HttpClient(
            baseUrl: 'http://test.example',
            headers: ['Content-Type' => 'application/json'],
            timeout: 5,
            retries: $retries,
            retryDelayMs: $retryDelayMs,
            handler: $stack,
            connectTimeout: $connectTimeout,
            providerName: $providerName,
        );
    }

    // ---------------------------------------------------------------------------
    // ProviderUnreachableException — a connection failure is a MacroLLMException subclass
    // ---------------------------------------------------------------------------

    public function testConnectionFailureThrowsProviderUnreachableExceptionWithProviderName(): void
    {
        $client = $this->makeClient(
            queue: [new ConnectException('cURL error 28: Connection timed out', new Request('POST', 'http://test.example/v1/completions'))],
            retries: 0,
            providerName: 'ollama',
        );

        try {
            $client->post('/completions', ['model' => 'test']);
            $this->fail('expected a ProviderUnreachableException');
        } catch (ProviderUnreachableException $e) {
            $this->assertSame('ollama', $e->providerName);
            $this->assertSame('http://test.example', $e->endpoint);
            $this->assertStringContainsString('Provider "ollama"', $e->getMessage());
            $this->assertStringContainsString('cURL error 28', $e->getMessage());
            $this->assertInstanceOf(ConnectException::class, $e->getPrevious());
        }
    }

    public function testConnectionFailureFallsBackToEndpointWhenProviderNameIsNull(): void
    {
        $client = $this->makeClient(
            queue: [new ConnectException('cURL error 6: Could not resolve host', new Request('POST', 'http://test.example/v1/completions'))],
            retries: 0,
        );

        try {
            $client->post('/completions', ['model' => 'test']);
            $this->fail('expected a ProviderUnreachableException');
        } catch (ProviderUnreachableException $e) {
            $this->assertNull($e->providerName);
            $this->assertStringContainsString('http://test.example', $e->getMessage());
        }
    }

    public function testConnectionFailureIsCaughtAsRuntimeException(): void
    {
        $client = $this->makeClient(
            queue: [new ConnectException('cURL error 28: Connection timed out', new Request('POST', 'http://test.example/v1/completions'))],
            retries: 0,
        );

        $caught = false;

        try {
            $client->post('/completions', ['model' => 'test']);
        } catch (\RuntimeException $e) {
            $caught = true;
        }

        $this->assertTrue($caught, 'ProviderUnreachableException must still be a \RuntimeException.');
    }

    // ---------------------------------------------------------------------------
    // HC-11 — the transport reports an endpoint, never an invented provider identity
    // ---------------------------------------------------------------------------

    /**
     * HttpClient is provider-agnostic: it is handed a base URL, not a provider. Before this
     * change the base URL was passed as `providerName`, so a failure read
     * `Provider "http://test.example" returned HTTP 400` — a URL presented as a provider.
     * The provider identity is attached by the layer that resolved the provider.
     */
    public function testTransportFailureReportsTheEndpointAndLeavesTheProviderUnknown(): void
    {
        $client = $this->makeClient([new Response(400, [], '{"error":"bad request"}')]);

        try {
            $client->post('/completions', ['model' => 'test']);
            $this->fail('Expected a ProviderRequestException.');
        } catch (ProviderRequestException $e) {
            $this->assertNull($e->providerName, 'HttpClient must not invent a provider name.');
            $this->assertSame('http://test.example', $e->endpoint);
            $this->assertSame(400, $e->statusCode);
            $this->assertSame('{"error":"bad request"}', $e->responseBody);
            $this->assertStringContainsString('http://test.example', $e->getMessage());
        }
    }

    /** HC-11 — the streaming path carries the same contract as the JSON path. */
    public function testStreamTransportFailureAlsoReportsTheEndpointOnly(): void
    {
        $client = $this->makeClient([new Response(400, [], '{"error":"bad request"}')]);

        try {
            $client->streamEvents('/completions', ['model' => 'test']);
            $this->fail('Expected a ProviderRequestException.');
        } catch (ProviderRequestException $e) {
            $this->assertNull($e->providerName, 'HttpClient must not invent a provider name.');
            $this->assertSame('http://test.example', $e->endpoint);
            $this->assertSame(400, $e->statusCode);
        }
    }

    /**
     * `stream()` is public API documented with HttpClient; it must keep returning the raw SSE body after
     * streamEvents() was added, so code written against it does not break.
     */
    public function testStreamStillReturnsTheRawBodyForBackwardCompatibility(): void
    {
        $sse = "data: {\"a\":1}\r\n\r\ndata: [DONE]\n\n"; // byte-exact, CRLF included
        $client = $this->makeClient([new Response(200, ['Content-Type' => 'text/event-stream'], $sse)]);

        $this->assertSame($sse, $client->stream('/completions', ['model' => 'test']));
    }

    // ---------------------------------------------------------------------------
    // HC-12 — multipart and unparsed-body requests over the same transport
    // ---------------------------------------------------------------------------

    /**
     * Reads a request body the way a transport does: from wherever it is, to the end.
     *
     * Deliberately NOT `(string) $request->getBody()`. Casting a PSR-7 stream to string seeks it back
     * to 0 first (`Stream::__toString()`), which REWINDS the multipart file handles as a side effect —
     * the exact defect the retry test exists to detect. Using that cast as the instrument repairs the
     * bug under test and makes the test unfailable; it was measured, not assumed. This reader drains
     * without seeking.
     *
     * @param  list<string>  $bodies
     * @return callable(\Psr\Http\Message\RequestInterface): Response
     */
    private function captureBodyThenRespond(array &$bodies, int $status, string $body = ''): callable
    {
        return function ($request) use (&$bodies, $status, $body): Response {
            $stream = $request->getBody();
            $captured = '';

            while (! $stream->eof()) {
                $chunk = $stream->read(8192);

                if ($chunk === '') {
                    break;
                }

                $captured .= $chunk;
            }

            $bodies[] = $captured;

            return new Response($status, [], $body);
        };
    }

    /** A temporary file with known contents. The caller deletes it. */
    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'macro-llm-http-');
        file_put_contents($path, $contents);

        return $path;
    }

    public function testMultipartRequestSendsTheDeclaredParts(): void
    {
        $bodies = [];
        $client = $this->makeClient([$this->captureBodyThenRespond($bodies, 200, '{"text":"hola"}')]);
        $path = $this->tempFile('AUDIO-BYTES');

        try {
            $data = $client->postMultipart('/audio/transcriptions', [
                ['name' => 'model', 'contents' => 'whisper-1'],
                ['name' => 'file', 'contents' => fopen($path, 'r'), 'filename' => 'sample.mp3'],
            ]);
        } finally {
            unlink($path);
        }

        $this->assertSame(['text' => 'hola'], $data);
        $this->assertCount(1, $bodies);
        $this->assertStringContainsString('name="model"', $bodies[0]);
        $this->assertStringContainsString('whisper-1', $bodies[0]);
        $this->assertStringContainsString('filename="sample.mp3"', $bodies[0]);
        $this->assertStringContainsString('AUDIO-BYTES', $bodies[0]);
    }

    /**
     * HC-12 — the trap this method exists for.
     *
     * Building a multipart body consumes the file stream. A retry that re-sent the same parts would
     * upload an EMPTY file part and still report success; the failure is silent, which is what makes
     * it worth its own test. Guzzle does not help: `MultipartStream::addElement()` calls
     * `Utils::streamFor()` on whatever `contents` holds, with no callable branch and no rewind.
     */
    public function testMultipartRetrySendsTheWholeFileAgainInsteadOfAnEmptyPart(): void
    {
        $bodies = [];
        $client = $this->makeClient(
            [
                $this->captureBodyThenRespond($bodies, 503),
                $this->captureBodyThenRespond($bodies, 200, '{"text":"ok"}'),
            ],
            retries: 1,
        );
        $path = $this->tempFile('AUDIO-BYTES');

        try {
            $client->postMultipart('/audio/transcriptions', [
                ['name' => 'model', 'contents' => 'whisper-1'],
                ['name' => 'file', 'contents' => fopen($path, 'r'), 'filename' => 'sample.mp3'],
            ]);
        } finally {
            unlink($path);
        }

        $this->assertCount(2, $bodies, 'a 503 must be retried once');
        $this->assertStringContainsString('AUDIO-BYTES', $bodies[0], 'the first attempt carries the file');
        $this->assertStringContainsString(
            'AUDIO-BYTES',
            $bodies[1],
            'the retry must carry the WHOLE file: a consumed stream sends an empty part and still succeeds',
        );
        $this->assertStringContainsString('filename="sample.mp3"', $bodies[1]);
    }

    public function testClosurePartContentsAreResolvedAgainOnEveryAttempt(): void
    {
        $bodies = [];
        $calls = 0;
        $client = $this->makeClient(
            [
                $this->captureBodyThenRespond($bodies, 503),
                $this->captureBodyThenRespond($bodies, 200, '{"text":"ok"}'),
            ],
            retries: 1,
        );
        $path = $this->tempFile('FRESH-BYTES');

        try {
            $client->postMultipart('/audio/transcriptions', [
                [
                    'name' => 'file',
                    'contents' => function () use ($path, &$calls) {
                        $calls++;

                        return fopen($path, 'r');
                    },
                    'filename' => 'sample.mp3',
                ],
            ]);
        } finally {
            unlink($path);
        }

        $this->assertSame(2, $calls, 'the Closure must run once per attempt, not once per call');
        $this->assertStringContainsString('FRESH-BYTES', $bodies[0]);
        $this->assertStringContainsString('FRESH-BYTES', $bodies[1]);
    }

    /**
     * A string that happens to name a function must be SENT, not called: `is_callable('trim')` is
     * true, so matching by callable-ness would silently replace the field value with trim()'s output.
     */
    public function testStringPartContentsThatNamesAFunctionAreSentVerbatim(): void
    {
        $bodies = [];
        $client = $this->makeClient([$this->captureBodyThenRespond($bodies, 200, '{}')]);

        $client->postMultipart('/upload', [['name' => 'value', 'contents' => 'trim']]);

        $this->assertStringContainsString('trim', $bodies[0]);
    }

    public function testRawResponseBodyIsReturnedUnparsed(): void
    {
        $audio = "\x49\x44\x33\x00\x01" . 'mp3-bytes';
        $client = $this->makeClient([new Response(200, ['Content-Type' => 'audio/mpeg'], $audio)]);

        $this->assertSame($audio, $client->postRaw('/audio/speech', ['input' => 'hi']));
    }

    public function testRawResponseKeepsTheSharedRetryAndFailureContract(): void
    {
        $retried = $this->makeClient(
            [new Response(503, [], ''), new Response(200, [], 'BYTES')],
            retries: 1,
        );
        $this->assertSame('BYTES', $retried->postRaw('/audio/speech', ['input' => 'hi']));

        $failing = $this->makeClient([new Response(400, [], '{"error":"bad"}')]);

        try {
            $failing->postRaw('/audio/speech', ['input' => 'hi']);
            $this->fail('Expected a ProviderRequestException.');
        } catch (ProviderRequestException $e) {
            $this->assertSame(400, $e->statusCode);
            $this->assertSame('http://test.example', $e->endpoint);
        }
    }

    // ---------------------------------------------------------------------------
    // Seam integration: null handler and callable handler
    // ---------------------------------------------------------------------------

    /** T7 — null handler: HttpClient constructed without $handler uses default Guzzle behavior */
    public function testNullHandlerConstructsWithoutError(): void
    {
        // This just tests that constructing without the 6th param does not throw.
        $client = new HttpClient(
            baseUrl: 'http://localhost',
            headers: [],
            timeout: 5,
        );

        $this->assertInstanceOf(HttpClient::class, $client);
    }

    /** T7 — callable handler injected: MockHandler processes the request, no real network */
    public function testCallableHandlerIsUsedByGuzzle(): void
    {
        $body = json_encode(['id' => 'chatcmpl-1', 'choices' => [['message' => ['content' => 'Hello']]]]);
        $history = [];

        $client = $this->makeClient(
            queue: [new Response(200, [], $body)],
            history: $history,
        );

        $result = $client->post('/chat/completions', ['model' => 'gpt-4o']);

        $this->assertSame('chatcmpl-1', $result['id']);
        $this->assertCount(1, $history, 'Exactly one HTTP request should have been recorded.');
    }

    /** T7 — backward compat: 5-argument callers (no $handler) must not cause errors */
    public function testFiveArgumentConstructorIsBackwardCompatible(): void
    {
        $client = new HttpClient(
            baseUrl: 'http://localhost',
            headers: ['Authorization' => 'Bearer test'],
            timeout: 10,
            retries: 2,
            retryDelayMs: 100,
        );

        $this->assertInstanceOf(HttpClient::class, $client);
    }

    // ---------------------------------------------------------------------------
    // HC-1 / HC-8 — the opt-in TCP connect bound (append-only, conditional key)
    // ---------------------------------------------------------------------------

    /**
     * HC-1, the change's central negative assertion. An omitted connect bound MUST leave the
     * Guzzle request options with no `connect_timeout` key at all — not `0`, not `null`, not a
     * placeholder. `assertArrayNotHasKey` is deliberate: `$options['connect_timeout'] ?? null`
     * cannot distinguish an absent key from a present key carrying null, and the second is
     * exactly the silent behaviour change this change must not introduce. Since every other
     * construction site in the package omits the argument, this assertion is also the
     * mechanism-level proof of HC-10's "only the MCP client opts into a connect bound".
     */
    public function testOmittedConnectTimeoutAddsNoConnectTimeoutRequestOption(): void
    {
        $history = [];

        $this->makeClient([new Response(200, [], '{}')], history: $history)
            ->post('/completions', ['model' => 'test']);

        $this->assertCount(1, $history);
        $this->assertArrayNotHasKey(
            'connect_timeout',
            $history[0]['options'],
            'an omitted $connectTimeout must not put any connect_timeout key into the request options',
        );
    }

    /** HC-1. A supplied bound is forwarded verbatim and reaches the Guzzle request options. */
    public function testSuppliedConnectTimeoutReachesTheGuzzleRequestOptions(): void
    {
        $history = [];

        $this->makeClient([new Response(200, [], '{}')], history: $history, connectTimeout: 10)
            ->post('/completions', ['model' => 'test']);

        $this->assertCount(1, $history);
        $this->assertArrayHasKey('connect_timeout', $history[0]['options']);
        $this->assertSame(10, $history[0]['options']['connect_timeout']);
        // The pre-existing keys are unaffected by the added one (HC-1 keeps base_uri/timeout/headers).
        $this->assertSame(5, $history[0]['options']['timeout']);
    }

    /**
     * HC-1 + HC-8. The positive append-only shape pin that replaces the retired reflection pin
     * (MCPC-11). Asserting the full ordered name list — not merely the count — is what makes a
     * reorder (the breaking change HC-8 forbids) detectable, which the retired
     * `assertCount(6, …)` + `assertNotContains(…)` pair could not do in either direction.
     */
    public function testConstructorAppendsConnectTimeoutWithoutReordering(): void
    {
        $parameters = (new \ReflectionClass(HttpClient::class))->getConstructor()->getParameters();

        $this->assertCount(10, $parameters);
        $this->assertSame(
            ['baseUrl', 'headers', 'timeout', 'retries', 'retryDelayMs', 'handler', 'connectTimeout', 'observer', 'requestId', 'providerName'],
            array_map(static fn(\ReflectionParameter $parameter): string => $parameter->getName(), $parameters),
            'each addition (connectTimeout, then the T3 observability seam) must be appended last: no parameter added, removed or reordered before it',
        );

        $connectTimeout = $parameters[6];
        $type = $connectTimeout->getType();

        $this->assertTrue($connectTimeout->isOptional());
        $this->assertNull($connectTimeout->getDefaultValue(), 'null is how the bound is omitted');
        $this->assertInstanceOf(\ReflectionNamedType::class, $type);
        $this->assertSame('int', $type->getName());
        $this->assertTrue($type->allowsNull(), 'the bound must stay nullable, or omitting it becomes impossible');
    }

    /**
     * HC-8. A six-argument positional caller still reaches `$handler` with its sixth argument —
     * the behavioural counterpart of the reflection pin above, and the direct mutation detector
     * for "the connect bound was inserted before the handler seam": that mistake makes this test
     * fail with a TypeError instead of silently remapping the sixth positional argument.
     *
     * GREEN before the implementation by construction: this is a regression guard, not a RED test.
     */
    public function testSixArgumentPositionalConstructorKeepsTheHandlerInPositionSix(): void
    {
        $body = json_encode(['ok' => true]);
        $mock = new MockHandler([new Response(200, [], $body)]);

        $client = new HttpClient(
            'http://test.example',
            ['Content-Type' => 'application/json'],
            5,
            0,
            0,
            HandlerStack::create($mock),
        );

        $this->assertSame(['ok' => true], $client->post('/completions', ['model' => 'test']));
    }

    // ---------------------------------------------------------------------------
    // Retry: 429 → 200 (single retry succeeds)
    // ---------------------------------------------------------------------------

    /** T7 — 429 then 200: retry fires once and returns the successful response body */
    public function test429ThenSuccessRetriesOnce(): void
    {
        $successBody = json_encode(['result' => 'ok']);
        $history     = [];

        $client = $this->makeClient(
            queue: [
                new Response(429, [], 'Rate limited'),
                new Response(200, [], $successBody),
            ],
            history: $history,
            retries: 1,
            retryDelayMs: 0,
        );

        $result = $client->post('/completions', ['model' => 'test']);

        $this->assertSame('ok', $result['result']);
        $this->assertCount(2, $history, 'Two requests expected: initial 429 + 1 retry.');
    }

    // ---------------------------------------------------------------------------
    // Retry: 503 exhausted
    // ---------------------------------------------------------------------------

    /** T7 — 503 exhausted: ProviderRequestException thrown with status 503 after all retries */
    public function test503ExhaustedThrowsProviderException(): void
    {
        $history = [];

        $client = $this->makeClient(
            queue: [
                new Response(503, [], 'Service Unavailable'),
                new Response(503, [], 'Service Unavailable'),
                new Response(503, [], 'Service Unavailable'),
            ],
            history: $history,
            retries: 2,
            retryDelayMs: 0,
        );

        $this->expectException(ProviderRequestException::class);
        $this->expectExceptionCode(503);

        try {
            $client->post('/completions', ['model' => 'test']);
        } finally {
            $this->assertCount(3, $history, '3 requests expected: 1 initial + 2 retries.');
        }
    }

    // ---------------------------------------------------------------------------
    // Retry: ConnectException → retry → 200
    // ---------------------------------------------------------------------------

    /** T7 — ConnectException triggers retry: succeeds on second attempt */
    public function testConnectExceptionTriggersRetry(): void
    {
        $successBody = json_encode(['answer' => 42]);
        $history     = [];

        $connectException = new ConnectException(
            'cURL error 6: Could not resolve host',
            new Request('POST', 'http://test.example/v1/completions'),
        );

        $client = $this->makeClient(
            queue: [
                $connectException,
                new Response(200, [], $successBody),
            ],
            history: $history,
            retries: 1,
            retryDelayMs: 0,
        );

        $result = $client->post('/completions', ['model' => 'test']);

        $this->assertSame(42, $result['answer']);
        $this->assertCount(2, $history, '2 requests expected: ConnectException + successful retry.');
    }

    // ---------------------------------------------------------------------------
    // Non-retryable 400
    // ---------------------------------------------------------------------------

    /** T7 — 400 does not retry: only one request sent, exception thrown immediately */
    public function testNonRetryable400ThrowsImmediately(): void
    {
        $history = [];

        $client = $this->makeClient(
            queue: [
                new Response(400, [], 'Bad Request'),
                new Response(200, [], '{}'), // Should never be reached
            ],
            history: $history,
            retries: 3,
            retryDelayMs: 0,
        );

        $this->expectException(ProviderRequestException::class);
        $this->expectExceptionCode(400);

        try {
            $client->post('/completions', ['model' => 'test']);
        } finally {
            $this->assertCount(1, $history, 'Only 1 request should be sent for a non-retryable 400.');
        }
    }

    // ---------------------------------------------------------------------------
    // Retry count correctness
    // ---------------------------------------------------------------------------

    /** T7 — retry count: exactly retries+1 requests sent when all fail */
    public function testRetryCountIsExactlyRetriesPlusOne(): void
    {
        $history = [];
        $retries = 3;

        $queue = array_fill(0, $retries + 1, new Response(500, [], 'Internal Server Error'));

        $client = $this->makeClient(
            queue: $queue,
            history: $history,
            retries: $retries,
            retryDelayMs: 0,
        );

        $this->expectException(ProviderRequestException::class);

        try {
            $client->post('/completions', ['model' => 'test']);
        } finally {
            $this->assertCount(
                $retries + 1,
                $history,
                "Expected exactly {$retries} retries + 1 initial = " . ($retries + 1) . ' total requests.',
            );
        }
    }

    // ---------------------------------------------------------------------------
    // ProviderRequestException wrapping: correct status codes
    // ---------------------------------------------------------------------------

    /**
     * T7 — ProviderRequestException wraps retryable status codes
     */
    #[DataProvider('retryableStatusCodesProvider')]
    public function testRetryableStatusCodesAreWrappedInProviderRequestException(int $status): void
    {
        $history = [];

        $client = $this->makeClient(
            queue: [new Response($status, [], 'Error')],
            history: $history,
            retries: 0,
            retryDelayMs: 0,
        );

        $this->expectException(ProviderRequestException::class);
        $this->expectExceptionCode($status);

        $client->post('/completions', ['model' => 'test']);
    }

    /** @return array<string, array{int}> */
    public static function retryableStatusCodesProvider(): array
    {
        return [
            '429 Too Many Requests'    => [429],
            '500 Internal Server Error' => [500],
            '502 Bad Gateway'           => [502],
            '503 Service Unavailable'   => [503],
        ];
    }

    /**
     * T7 — ProviderRequestException wraps non-retryable 4xx codes without retry
     */
    #[DataProvider('nonRetryableStatusCodesProvider')]
    public function testNonRetryableStatusCodesThrowWithCorrectCode(int $status): void
    {
        $history = [];

        $client = $this->makeClient(
            queue: [
                new Response($status, [], 'Error'),
                new Response(200, [], '{}'), // Must never be reached
            ],
            history: $history,
            retries: 2,
            retryDelayMs: 0,
        );

        $this->expectException(ProviderRequestException::class);
        $this->expectExceptionCode($status);

        try {
            $client->post('/completions', ['model' => 'test']);
        } finally {
            $this->assertCount(1, $history, "Status {$status} must not trigger any retry.");
        }
    }

    /** @return array<string, array{int}> */
    public static function nonRetryableStatusCodesProvider(): array
    {
        return [
            '400 Bad Request'  => [400],
            '404 Not Found'    => [404],
            '422 Unprocessable' => [422],
        ];
    }

    // ---------------------------------------------------------------------------
    // Exponential delay: verify retry count with retryDelayMs=0 (no actual sleep)
    //
    // NOTE: PHP's usleep() is a native built-in and cannot be mocked without a
    // test-double wrapper or a runkit/uopz extension. We verify the retry count
    // (behavior proof) rather than the exact microsecond values. The formula
    // retryDelayMs * 2^n is covered by code review; the behavioral contract
    // (retries fire and re-throw after exhaustion) is proven by the count.
    // ---------------------------------------------------------------------------

    /** T7 — exponential delay: retry fires in correct count order (retryDelayMs=0 → no real wait) */
    public function testExponentialDelaySequenceRetryCountIsCorrect(): void
    {
        $history = [];
        $retries = 3;

        // Queue enough 503 to exhaust retries
        $queue = array_fill(0, $retries + 1, new Response(503, [], 'Service Unavailable'));

        $client = $this->makeClient(
            queue: $queue,
            history: $history,
            retries: $retries,
            retryDelayMs: 0, // Formula: 0 * 2^n = 0µs each — no real sleep
        );

        $this->expectException(ProviderRequestException::class);

        try {
            $client->post('/completions', ['test' => 'delay']);
        } finally {
            // 3 retries + 1 initial = 4 total requests proves all retry slots fired
            $this->assertCount($retries + 1, $history);
        }
    }
}
