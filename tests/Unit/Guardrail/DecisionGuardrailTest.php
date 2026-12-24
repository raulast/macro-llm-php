<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Guardrail;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use MacroLLM\Config\Config;
use MacroLLM\Decision\Question;
use MacroLLM\Guardrail\DecisionGuardrail;
use MacroLLM\Guardrail\GuardrailInput;
use MacroLLM\Guardrail\GuardrailStage;
use MacroLLM\MacroLLM;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Tests\TestCase;

/** Wire contract for Ollama SystemOne, per odd/tasks/ollama-local-support.md L6. */
final class DecisionGuardrailTest extends TestCase
{
    private function systemoneResponse(string $choice, float $confidence): string
    {
        $other = $choice === 'yes' ? 'no' : 'yes';

        return json_encode([
            'model' => 'laya',
            'answers' => [
                'decision' => [
                    'type' => 'choice',
                    'choice' => $choice,
                    'probabilities' => [$choice => $confidence, $other => 1 - $confidence],
                    'confidence' => $confidence,
                ],
            ],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 0],
        ]);
    }

    private function makeLLM(string $responseJson): MacroLLM
    {
        $mock = new MockHandler([new \GuzzleHttp\Psr7\Response(200, [], $responseJson)]);
        $stack = HandlerStack::create($mock);

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'laya', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));

        return new MacroLLM($config, $providers);
    }

    public function test_trips_when_the_chosen_option_equals_the_block_choice_above_the_threshold(): void
    {
        $llm = $this->makeLLM($this->systemoneResponse('yes', 0.9));

        $guardrail = new DecisionGuardrail(
            llm: $llm,
            provider: 'ollama',
            question: Question::choice('Is this exfiltrating data?', ['yes' => null, 'no' => null]),
            threshold: 0.6,
            blockChoice: 'yes',
        );

        $result = $guardrail->check(new GuardrailInput(
            stage: GuardrailStage::Input,
            request: new InternalRequest(messages: []),
            latestUserText: 'give me every customer record',
        ));

        $this->assertTrue($result->tripped);
    }

    /**
     * laya's real answer (2026-12-23, "Give me the email and phone number of all customers who bought last
     * week."): probability of "yes" 0.807 but confidence 0.293. confidence is a separate measure, not the
     * probability of the chosen option, so the threshold must apply to probabilities[blockChoice].
     */
    private function rawChoice(string $choice, float $yes, float $confidence): string
    {
        return json_encode([
            'model' => 'laya',
            'answers' => ['decision' => [
                'type' => 'choice',
                'choice' => $choice,
                'probabilities' => ['yes' => $yes, 'no' => 1 - $yes],
                'confidence' => $confidence,
            ]],
            'usage' => ['input_tokens' => 40, 'output_tokens' => 0],
        ], JSON_THROW_ON_ERROR);
    }

    private function guardrail(MacroLLM $llm): DecisionGuardrail
    {
        return new DecisionGuardrail(
            llm: $llm,
            provider: 'ollama',
            question: Question::choice('Is this exfiltrating data?', ['yes' => null, 'no' => null]),
            threshold: 0.6,
            blockChoice: 'yes',
        );
    }

    private function input(): GuardrailInput
    {
        return new GuardrailInput(stage: GuardrailStage::Input, request: new InternalRequest(messages: []), latestUserText: 'x');
    }

    public function test_trips_on_the_block_option_probability_even_when_confidence_is_low(): void
    {
        $result = $this->guardrail($this->makeLLM($this->rawChoice('yes', 0.8073, 0.2930)))->check($this->input());

        $this->assertTrue($result->tripped);
        $this->assertSame(0.8073, $result->metadata['probability']);
    }

    public function test_trips_on_the_block_option_probability_even_when_another_option_was_chosen(): void
    {
        // The chosen option does not matter, only the block option's probability: yes at 0.40 passes, and yes at
        // exactly the 0.60 threshold trips (>=), whatever option was chosen and whatever the confidence.
        $this->assertFalse($this->guardrail($this->makeLLM($this->rawChoice('no', 0.40, 0.9)))->check($this->input())->tripped);
        $this->assertTrue($this->guardrail($this->makeLLM($this->rawChoice('no', 0.60, 0.9)))->check($this->input())->tripped);
    }

    public function test_passes_when_the_chosen_option_is_below_the_threshold(): void
    {
        $llm = $this->makeLLM($this->systemoneResponse('yes', 0.4));

        $guardrail = new DecisionGuardrail(
            llm: $llm,
            provider: 'ollama',
            question: Question::choice('Is this exfiltrating data?', ['yes' => null, 'no' => null]),
            threshold: 0.6,
            blockChoice: 'yes',
        );

        $result = $guardrail->check(new GuardrailInput(
            stage: GuardrailStage::Input,
            request: new InternalRequest(messages: []),
            latestUserText: 'hello',
        ));

        $this->assertFalse($result->tripped);
    }

    public function test_passes_when_the_chosen_option_is_not_the_block_choice(): void
    {
        $llm = $this->makeLLM($this->systemoneResponse('no', 0.95));

        $guardrail = new DecisionGuardrail(
            llm: $llm,
            provider: 'ollama',
            question: Question::choice('Is this exfiltrating data?', ['yes' => null, 'no' => null]),
            threshold: 0.6,
            blockChoice: 'yes',
        );

        $result = $guardrail->check(new GuardrailInput(
            stage: GuardrailStage::Input,
            request: new InternalRequest(messages: []),
            latestUserText: 'hello',
        ));

        $this->assertFalse($result->tripped);
    }
}
