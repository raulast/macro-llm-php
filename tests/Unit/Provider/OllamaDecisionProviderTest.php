<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\Decision\DecisionRequest;
use MacroLLM\Decision\Question;
use MacroLLM\Exception\ProviderRequestException;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Tests\TestCase;

/**
 * Wire contract for Ollama SystemOne, `POST /v1/systemone`, measured live (odd/tasks/ollama-local-support.md
 * L6, Engram observation 1324: "Ollama SystemOne decision API (laya) wire contract").
 */
final class OllamaDecisionProviderTest extends TestCase
{
    /** @param list<Response> $queue @param array<int, mixed> $history */
    private function makeProvider(array $queue, array &$history = []): OllamaProvider
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'providers' => ['ollama' => ['default_model' => 'laya', 'base_url' => 'http://ollama.test/v1']],
        ])->provider('ollama');

        return new OllamaProvider($config, httpHandlerFactory: fn () => $stack);
    }

    private function decisionRequest(): DecisionRequest
    {
        return new DecisionRequest(
            state: ['amount' => 20, 'receipt' => true],
            questions: [
                'approve' => Question::choice('Approve?', ['yes' => null, 'no' => null]),
                'risk'    => Question::score('Risk', ['low', 'mid', 'high']),
                'fraud'   => Question::noul('Fraud?'),
            ],
        );
    }

    public function test_the_request_body_matches_the_wire_contract(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], $this->sampleResponse())], $history);

        $provider->decide($this->decisionRequest());

        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $this->assertSame('/v1/systemone', $request->getUri()->getPath());

        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([
            'model' => 'laya',
            'state' => ['amount' => 20, 'receipt' => true],
            'questions' => [
                'approve' => ['type' => 'choice', 'instructions' => 'Approve?', 'criteria' => ['yes' => null, 'no' => null]],
                'risk'    => ['type' => 'score', 'instructions' => 'Risk', 'criteria' => ['low', 'mid', 'high']],
                'fraud'   => ['type' => 'noul', 'instructions' => 'Fraud?'],
            ],
        ], $body);

        // Raw bytes, not the decoded array, prove the {} / "criteria":{...} object shapes survive encoding.
        $raw = (string) $request->getBody();
        $this->assertStringContainsString('"criteria":{"yes":null,"no":null}', $raw);
    }

    public function test_an_empty_state_encodes_as_an_empty_object(): void
    {
        $history = [];
        $provider = $this->makeProvider([new Response(200, [], $this->sampleResponse())], $history);

        $provider->decide(new DecisionRequest(state: [], questions: ['fraud' => Question::noul('Fraud?')]));

        $raw = (string) $history[0]['request']->getBody();
        $this->assertStringContainsString('"state":{}', $raw);
    }

    public function test_parses_choice_score_and_noul_answers(): void
    {
        $provider = $this->makeProvider([new Response(200, [], $this->sampleResponse())]);

        $response = $provider->decide($this->decisionRequest());

        $approve = $response->answer('approve');
        $this->assertSame('choice', $approve->type);
        $this->assertSame('no', $approve->choice);
        $this->assertSame(['yes' => 0.49, 'no' => 0.51], $approve->probabilities);
        $this->assertSame(0.51, $approve->confidence);

        $risk = $response->answer('risk');
        $this->assertSame('score', $risk->type);
        $this->assertSame(0.23, $risk->score);
        $this->assertSame([0 => 'low', 1 => 'mid', 2 => 'high'], $risk->legend);
        $this->assertSame([0 => 0.6, 1 => 0.3, 2 => 0.1], $risk->probabilities);

        $fraud = $response->answer('fraud');
        $this->assertSame('noul', $fraud->type);
        $this->assertSame(0.08, $fraud->noul);

        $this->assertSame(42, $response->inputTokens);
    }

    public function test_a_400_response_surfaces_as_provider_request_exception(): void
    {
        $provider = $this->makeProvider([new Response(400, [], '{"error":"question \"risk\": score criteria must be an array of 2-10 levels"}')]);

        $this->expectException(ProviderRequestException::class);
        $provider->decide($this->decisionRequest());
    }

    private function sampleResponse(): string
    {
        return json_encode([
            'model' => 'laya',
            'answers' => [
                'approve' => ['type' => 'choice', 'choice' => 'no', 'probabilities' => ['yes' => 0.49, 'no' => 0.51], 'confidence' => 0.51],
                'risk' => ['type' => 'score', 'score' => 0.23, 'legend' => ['0' => 'low', '1' => 'mid', '2' => 'high'], 'probabilities' => ['0' => 0.6, '1' => 0.3, '2' => 0.1], 'confidence' => 0.6],
                'fraud' => ['type' => 'noul', 'noul' => 0.08],
            ],
            'usage' => ['input_tokens' => 42, 'output_tokens' => 0],
            'prompt_eval_cached_count' => 0,
        ], JSON_THROW_ON_ERROR);
    }
}
