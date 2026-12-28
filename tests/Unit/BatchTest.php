<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Batch\BatchJob;
use MacroLLM\Batch\BatchStatus;
use MacroLLM\Config\Config;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Exception\BatchValidationException;
use MacroLLM\MacroLLM;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\Tests\TestCase;

/**
 * T5/S5: Batch API (Anthropic + OpenAI). Wire shapes per odd/tasks/model-capabilities.md L5.
 *
 * @phpstan-type History array<int, array{request: \Psr\Http\Message\RequestInterface}>
 */
final class BatchTest extends TestCase
{
    /**
     * @param  list<Response|callable>  $queue
     * @param  History  $history
     */
    private function anthropic(array $queue, array &$history = []): AnthropicProvider
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        return new AnthropicProvider(
            new ProviderConfig(apiKey: 'sk-ant-test', defaultModel: 'claude-sonnet-5-6'),
            httpHandlerFactory: fn () => $stack,
        );
    }

    /**
     * @param  list<Response|callable>  $queue
     * @param  History  $history
     */
    private function openai(array $queue, array &$history = []): OpenAIProvider
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        return new OpenAIProvider(
            new ProviderConfig(apiKey: 'sk-test', defaultModel: 'gpt-4o'),
            httpHandlerFactory: fn () => $stack,
        );
    }

    private function requestFor(string $text): InternalRequest
    {
        return new InternalRequest([InternalMessage::user($text)]);
    }

    private function rawBody(array $history, int $index): array
    {
        return json_decode((string) $history[$index]['request']->getBody(), true);
    }

    // ── Anthropic: submit ────────────────────────────────────────────────

    public function test_anthropic_submit_body_matches_chat_payload_minus_stream(): void
    {
        $history = [];
        $provider = $this->anthropic([new Response(200, [], json_encode([
            'id' => 'msgbatch_1',
            'processing_status' => 'in_progress',
            'request_counts' => ['processing' => 2, 'succeeded' => 0, 'errored' => 0, 'canceled' => 0, 'expired' => 0],
            'created_at' => '2026-01-01T00:00:00Z',
            'expires_at' => '2026-01-30T00:00:00Z',
        ]))], $history);

        $requests = ['q1' => $this->requestFor('hi'), 'q2' => $this->requestFor('bye')];
        $expectedParams1 = $provider->toPayload($requests['q1']);
        $expectedParams2 = $provider->toPayload($requests['q2']);

        $job = $provider->submitBatch($requests);

        $this->assertCount(1, $history);
        $this->assertSame('/v1/messages/batches', $history[0]['request']->getUri()->getPath());
        $body = $this->rawBody($history, 0);
        $this->assertSame([
            ['custom_id' => 'q1', 'params' => $expectedParams1],
            ['custom_id' => 'q2', 'params' => $expectedParams2],
        ], $body['requests']);
        $this->assertArrayNotHasKey('stream', $body['requests'][0]['params']);

        $this->assertSame('msgbatch_1', $job->id);
        $this->assertSame('anthropic', $job->provider);
        $this->assertSame(BatchStatus::InProgress, $job->status);
        $this->assertSame('in_progress', $job->rawStatus);
        $this->assertSame(['processing' => 2, 'succeeded' => 0, 'errored' => 0, 'canceled' => 0, 'expired' => 0], $job->requestCounts);
    }

    public function test_anthropic_rejects_invalid_custom_id(): void
    {
        $provider = $this->anthropic([]);

        $this->expectException(BatchValidationException::class);
        $provider->submitBatch(['bad id!' => $this->requestFor('hi')]);
    }

    public function test_anthropic_rejects_stream_request(): void
    {
        $provider = $this->anthropic([]);

        $this->expectException(BatchValidationException::class);
        $provider->submitBatch(['q1' => new InternalRequest([InternalMessage::user('hi')], stream: true)]);
    }

    public function test_anthropic_rejects_too_many_requests(): void
    {
        $provider = $this->anthropic([]);
        $requests = [];
        for ($i = 0; $i <= 100_000; $i++) {
            $requests["r{$i}"] = $this->requestFor('hi');
        }

        $this->expectException(BatchValidationException::class);
        $provider->submitBatch($requests);
    }

    public function test_anthropic_status_mapping(): void
    {
        $provider = $this->anthropic([new Response(200, [], json_encode([
            'id' => 'msgbatch_1',
            'processing_status' => 'canceling',
            'request_counts' => [],
        ]))]);

        $job = $provider->fetchBatchStatus('msgbatch_1');

        $this->assertSame(BatchStatus::Canceling, $job->status);
        $this->assertSame('canceling', $job->rawStatus);
    }

    public function test_anthropic_cancel(): void
    {
        $history = [];
        $provider = $this->anthropic([new Response(200, [], json_encode([
            'id' => 'msgbatch_1',
            'processing_status' => 'canceling',
            'request_counts' => [],
        ]))], $history);

        $job = $provider->cancelBatch('msgbatch_1');

        $this->assertSame('/v1/messages/batches/msgbatch_1/cancel', $history[0]['request']->getUri()->getPath());
        $this->assertSame(BatchStatus::Canceling, $job->status);
    }

    public function test_anthropic_results_shuffled_order_matched_by_custom_id_with_batch_cost(): void
    {
        $lines = [
            json_encode(['custom_id' => 'q2', 'result' => ['type' => 'expired']]),
            json_encode(['custom_id' => 'q1', 'result' => ['type' => 'succeeded', 'message' => [
                'content' => [['type' => 'text', 'text' => 'hello']],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 1000, 'output_tokens' => 500],
            ]]]),
            json_encode(['custom_id' => 'q3', 'result' => ['type' => 'errored', 'error' => ['type' => 'invalid_request_error', 'message' => 'bad']]]),
        ];
        $provider = $this->anthropic([new Response(200, [], implode("\n", $lines))]);

        $job = new BatchJob('msgbatch_1', 'anthropic', 'claude-sonnet-5-6', BatchStatus::Completed, 'ended');

        $config = Config::fromArray(['providers' => ['anthropic' => ['api_key' => 'sk-test', 'default_model' => 'claude-sonnet-5-6']]]);
        $providers = new ProviderRegistry();
        $providers->register($provider);
        $tools = new ToolRegistry();
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools));

        $results = iterator_to_array($llm->batchResults($job));

        $byId = [];
        foreach ($results as $r) {
            $byId[$r->customId] = $r;
        }

        $this->assertTrue($byId['q1']->isSuccess());
        $this->assertSame('hello', $byId['q1']->response->content);
        // 1,000 in / 500 out @ claude-sonnet-5-6 (input 2, output 10 per 1M): (0.002 + 0.005) / 2 = 0.0035.
        $this->assertSame(0.0035, $byId['q1']->response->cost->total);
        $this->assertTrue($byId['q1']->response->cost->batch);

        $this->assertFalse($byId['q2']->isSuccess());
        $this->assertSame('expired', $byId['q2']->errorType);

        $this->assertFalse($byId['q3']->isSuccess());
        $this->assertSame('invalid_request_error', $byId['q3']->errorType);
        $this->assertSame('bad', $byId['q3']->errorMessage);
    }

    // ── OpenAI: submit ───────────────────────────────────────────────────

    public function test_openai_submit_uploads_exact_jsonl_then_creates_batch(): void
    {
        $history = [];
        $provider = $this->openai([
            new Response(200, [], json_encode(['id' => 'file-abc'])),
            new Response(200, [], json_encode([
                'id' => 'batch_1',
                'status' => 'validating',
                'request_counts' => ['total' => 2, 'completed' => 0, 'failed' => 0],
            ])),
        ], $history);

        $requests = ['q1' => $this->requestFor('hi'), 'q2' => $this->requestFor('bye')];
        $expectedBody1 = $provider->toPayload($requests['q1']);
        $expectedBody2 = $provider->toPayload($requests['q2']);

        $job = $provider->submitBatch($requests);

        $this->assertCount(2, $history);
        $this->assertSame('/v1/files', $history[0]['request']->getUri()->getPath());

        $multipartBody = (string) $history[0]['request']->getBody();
        $expectedJsonl = implode("\n", [
            json_encode(['custom_id' => 'q1', 'method' => 'POST', 'url' => '/v1/chat/completions', 'body' => $expectedBody1]),
            json_encode(['custom_id' => 'q2', 'method' => 'POST', 'url' => '/v1/chat/completions', 'body' => $expectedBody2]),
        ]) . "\n";
        $this->assertStringContainsString($expectedJsonl, $multipartBody);
        $this->assertStringContainsString('name="purpose"', $multipartBody);
        $this->assertStringContainsString('batch', $multipartBody);

        $this->assertSame('/v1/batches', $history[1]['request']->getUri()->getPath());
        $this->assertSame([
            'input_file_id' => 'file-abc',
            'endpoint' => '/v1/chat/completions',
            'completion_window' => '24h',
        ], $this->rawBody($history, 1));

        $this->assertSame('batch_1', $job->id);
        $this->assertSame(BatchStatus::Validating, $job->status);
    }

    public function test_openai_status_mapping(): void
    {
        $provider = $this->openai([new Response(200, [], json_encode([
            'id' => 'batch_1',
            'status' => 'finalizing',
            'request_counts' => [],
        ]))]);

        $job = $provider->fetchBatchStatus('batch_1');

        $this->assertSame(BatchStatus::Finalizing, $job->status);
        $this->assertSame('finalizing', $job->rawStatus);
    }

    public function test_openai_cancel(): void
    {
        $history = [];
        $provider = $this->openai([new Response(200, [], json_encode([
            'id' => 'batch_1',
            'status' => 'cancelling',
            'request_counts' => [],
        ]))], $history);

        $job = $provider->cancelBatch('batch_1');

        $this->assertSame('/v1/batches/batch_1/cancel', $history[0]['request']->getUri()->getPath());
        $this->assertSame(BatchStatus::Canceling, $job->status);
    }

    public function test_openai_output_and_error_files_parsed_with_batch_cost(): void
    {
        $outputLines = [
            json_encode(['custom_id' => 'q1', 'response' => ['status_code' => 200, 'body' => [
                'choices' => [['message' => ['content' => 'hi'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 500, 'total_tokens' => 1500],
            ]], 'error' => null]),
        ];
        $errorLines = [
            json_encode(['custom_id' => 'q2', 'response' => null, 'error' => ['code' => 'rate_limit', 'message' => 'too many']]),
        ];

        $provider = $this->openai([
            new Response(200, [], implode("\n", $outputLines)),
            new Response(200, [], implode("\n", $errorLines)),
        ]);

        $job = new BatchJob('batch_1', 'openai', 'gpt-4o', BatchStatus::Completed, 'completed', raw: [
            'output_file_id' => 'file-out',
            'error_file_id' => 'file-err',
        ]);

        $config = Config::fromArray(['providers' => ['openai' => ['api_key' => 'sk-test', 'default_model' => 'gpt-4o']]]);
        $providers = new ProviderRegistry();
        $providers->register($provider);
        $tools = new ToolRegistry();
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools));

        $results = iterator_to_array($llm->batchResults($job));
        $byId = [];
        foreach ($results as $r) {
            $byId[$r->customId] = $r;
        }

        $this->assertTrue($byId['q1']->isSuccess());
        $this->assertSame('hi', $byId['q1']->response->content);
        // 1,000 in / 500 out @ gpt-4o (input 2.5, output 10 per 1M): (0.0025 + 0.005) / 2 = 0.00375.
        $this->assertSame(0.00375, $byId['q1']->response->cost->total);
        $this->assertTrue($byId['q1']->response->cost->batch);

        $this->assertFalse($byId['q2']->isSuccess());
        $this->assertSame('rate_limit', $byId['q2']->errorType);
        $this->assertSame('too many', $byId['q2']->errorMessage);
    }

    public function test_openai_rejects_stream_request(): void
    {
        $provider = $this->openai([]);

        $this->expectException(BatchValidationException::class);
        $provider->submitBatch(['q1' => new InternalRequest([InternalMessage::user('hi')], stream: true)]);
    }

    public function test_openai_rejects_too_many_requests(): void
    {
        $provider = $this->openai([]);
        $requests = [];
        for ($i = 0; $i <= 50_000; $i++) {
            $requests["r{$i}"] = $this->requestFor('hi');
        }

        $this->expectException(BatchValidationException::class);
        $provider->submitBatch($requests);
    }

    // ── MacroLLM: unsupported provider ──────────────────────────────────

    public function test_unsupported_provider_rejected_before_any_http(): void
    {
        $config = Config::fromArray(['providers' => ['gemini' => ['api_key' => 'g-test', 'default_model' => 'gemini-2.5-flash']]]);
        $providers = new ProviderRegistry();
        $providers->register(new GeminiProvider($config->provider('gemini')));
        $tools = new ToolRegistry();
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Provider 'gemini' does not support batch submission. Use a provider that implements BatchProviderInterface.");
        $llm->batchSubmit(['q1' => $this->requestFor('hi')], provider: 'gemini');
    }

    /**
     * Only OpenAI's own API has /v1/batches. The other OpenAI-compatible servers (Ollama, Groq, DeepSeek, ...)
     * and Azure (its batch wire format was not verified) must not advertise batch support: they would fail with
     * a 404 instead of the clear "does not support batch" error.
     *
     * @return array<string, array{0: class-string}>
     */
    public static function nonBatchOpenAiCompatibleProviders(): array
    {
        return array_map(fn (string $c) => ["MacroLLM\\Provider\\{$c}"], [
            'ollama' => 'OllamaProvider', 'groq' => 'GroqProvider', 'deepseek' => 'DeepSeekProvider',
            'mistral' => 'MistralProvider', 'xai' => 'XAIProvider', 'openrouter' => 'OpenRouterProvider',
            'llamacpp' => 'LlamaCppProvider', 'opencode-zen-go' => 'OpenCodeZenGoProvider', 'azure' => 'AzureOpenAIProvider',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonBatchOpenAiCompatibleProviders')]
    public function test_openai_compatible_servers_other_than_openai_do_not_claim_batch_support(string $class): void
    {
        $this->assertFalse((new \ReflectionClass($class))->implementsInterface(\MacroLLM\Contract\BatchProviderInterface::class));
    }

    public function test_openai_and_anthropic_claim_batch_support(): void
    {
        $this->assertTrue((new \ReflectionClass(OpenAIProvider::class))->implementsInterface(\MacroLLM\Contract\BatchProviderInterface::class));
        $this->assertTrue((new \ReflectionClass(AnthropicProvider::class))->implementsInterface(\MacroLLM\Contract\BatchProviderInterface::class));
    }
}
