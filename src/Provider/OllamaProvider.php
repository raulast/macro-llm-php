<?php

declare(strict_types=1);

namespace MacroLLM\Provider;

use MacroLLM\Contract\DecisionProviderInterface;
use MacroLLM\Contract\EmbeddingProviderInterface;
use MacroLLM\Decision\Answer;
use MacroLLM\Decision\DecisionRequest;
use MacroLLM\Decision\DecisionResponse;

final class OllamaProvider extends OpenAICompatibleProvider implements DecisionProviderInterface, EmbeddingProviderInterface
{
    use OpenAICapabilitiesTrait;

    public function name(): string
    {
        return 'ollama';
    }

    protected function defaultBaseUrl(): string
    {
        return 'http://localhost:11434/v1';
    }

    /**
     * Auth is optional for Ollama — only include Bearer header if apiKey is set.
     */
    public function headers(): array
    {
        $headers = ['Content-Type' => 'application/json'];
        $key = $this->config->apiKey;
        if ($key !== null && $key !== '') {
            $headers['Authorization'] = 'Bearer ' . $key;
        }
        return $headers;
    }

    /**
     * SystemOne decision API: `POST /v1/systemone`. Wire contract measured live against Ollama's `laya`
     * model (Engram observation 1324). `questions` and choice `criteria` must reach the wire as JSON
     * objects even though a PHP associative array with string keys already encodes that way; only the
     * empty-map case (an empty `state`) needs an explicit cast.
     */
    public function decide(DecisionRequest $request): DecisionResponse
    {
        $questions = [];
        foreach ($request->questions as $name => $question) {
            $entry = ['type' => $question->type, 'instructions' => $question->instructions];
            if ($question->criteria !== null) {
                $entry['criteria'] = $question->type === 'choice' ? (object) $question->criteria : $question->criteria;
            }
            $questions[$name] = $entry;
        }

        $payload = [
            'model'     => $this->config->defaultModel,
            'state'     => $request->state === [] ? new \stdClass() : $request->state,
            'questions' => (object) $questions,
        ];

        $response = $this->httpClient($this->config->timeout ?? 30)->post('systemone', $payload);

        $answers = [];
        foreach ($response['answers'] ?? [] as $name => $a) {
            $answers[$name] = match ($a['type']) {
                'choice' => new Answer(
                    type: 'choice',
                    choice: $a['choice'],
                    probabilities: $a['probabilities'] ?? [],
                    confidence: isset($a['confidence']) ? (float) $a['confidence'] : null,
                ),
                'score' => new Answer(
                    type: 'score',
                    score: (float) $a['score'],
                    legend: self::withIntKeys($a['legend'] ?? []),
                    probabilities: self::withIntKeys($a['probabilities'] ?? []),
                    confidence: isset($a['confidence']) ? (float) $a['confidence'] : null,
                ),
                'noul' => new Answer(type: 'noul', noul: (float) $a['noul']),
                default => new Answer(type: (string) $a['type']),
            };
        }

        return new DecisionResponse($answers, (int) ($response['usage']['input_tokens'] ?? 0));
    }

    /**
     * The server returns `legend`/`probabilities` keys as strings ("0", "1", ...) because JSON object
     * keys are always strings; score levels are addressed by their integer index everywhere else in
     * this package's API.
     *
     * @param  array<string, mixed>  $values
     * @return array<int, mixed>
     */
    private static function withIntKeys(array $values): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            $result[(int) $key] = $value;
        }

        return $result;
    }
}
