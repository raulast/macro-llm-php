<?php

declare(strict_types=1);

namespace MacroLLM\Provider;

use MacroLLM\Context\TokenCount;
use MacroLLM\Contract\AudioProviderInterface;
use MacroLLM\Contract\DecisionProviderInterface;
use MacroLLM\Contract\EmbeddingProviderInterface;
use MacroLLM\Contract\TokenCountingProviderInterface;
use MacroLLM\Contract\TranslationProviderInterface;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Decision\Answer;
use MacroLLM\Decision\DecisionRequest;
use MacroLLM\Decision\DecisionResponse;
use MacroLLM\Exception\UnsupportedAudioFormatException;
use MacroLLM\Message\AudioRequest;
use MacroLLM\Message\AudioResponse;
use MacroLLM\Message\TranscriptionRequest;
use MacroLLM\Message\TranscriptionResponse;
use MacroLLM\Message\TranslationRequest;

final class OllamaProvider extends OpenAICompatibleProvider implements AudioProviderInterface, DecisionProviderInterface, EmbeddingProviderInterface, TokenCountingProviderInterface, TranslationProviderInterface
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
     * Ollama rejects image URLs on the wire (odd/tasks/ollama-local-support.md L12: chat `image_url`
     * with an http URL → 400 "image URLs are not currently supported"), so every image is sent as a
     * base64 data URI regardless of how the MediaFile was constructed.
     */
    protected function imageUrlAllowed(): bool
    {
        return false;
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
     * `POST /v1/audio/speech`, wire contract measured live (odd/tasks/ollama-local-support.md L8). Only
     * "wav" and "pcm" are accepted by Ollama as `response_format`; anything else is a 400, so it is
     * refused up front instead of sent. `voice` defaults to Ollama's own "default" when omitted — sending
     * OpenAI's "alloy" 400s.
     */
    public function synthesize(AudioRequest $request): AudioResponse
    {
        $format = $request->format ?? 'wav';
        if ($format !== 'wav' && $format !== 'pcm') {
            throw new UnsupportedAudioFormatException($this->name(), $format);
        }

        $payload = [
            'model' => $request->model ?? $this->config->defaultModel,
            'input' => $request->text,
        ];
        if ($request->voice !== null) {
            $payload['voice'] = $request->voice;
        }
        if ($request->format !== null) {
            $payload['response_format'] = $format;
        }
        if ($request->instructions !== null) {
            $payload['instructions'] = $request->instructions;
        }

        $audio = $this->httpClient($this->config->timeout ?? 120)->postRaw('audio/speech', $payload);

        return new AudioResponse($audio, $format);
    }

    /**
     * `POST /v1/audio/transcriptions`, wire contract measured live (L8). Never defaults the model to
     * OpenAI's "whisper-1" — Ollama has no such model.
     */
    public function transcribe(TranscriptionRequest $request): TranscriptionResponse
    {
        $multipart = [
            ['name' => 'model', 'contents' => $request->model ?? $this->config->defaultModel],
            self::filePart($request->filePath, $request->media(...)),
        ];
        if ($request->language !== null) {
            $multipart[] = ['name' => 'language', 'contents' => $request->language];
        }

        $data = $this->httpClient($this->config->timeout ?? 120)
            ->postMultipart('audio/transcriptions', $multipart);

        return new TranscriptionResponse($data['text'] ?? '');
    }

    /**
     * `POST /v1/audio/translations`, wire contract measured live (L10). Same multipart shape as
     * transcribe(), plus an optional `to_language`; Ollama rejects `to_language` on transcriptions.
     */
    public function translate(TranslationRequest $request): TranscriptionResponse
    {
        $multipart = [
            ['name' => 'model', 'contents' => $request->model ?? $this->config->defaultModel],
            self::filePart($request->filePath, $request->media(...)),
        ];
        if ($request->language !== null) {
            $multipart[] = ['name' => 'language', 'contents' => $request->language];
        }
        if ($request->toLanguage !== null) {
            $multipart[] = ['name' => 'to_language', 'contents' => $request->toLanguage];
        }

        $data = $this->httpClient($this->config->timeout ?? 120)
            ->postMultipart('audio/translations', $multipart);

        return new TranscriptionResponse($data['text'] ?? '');
    }

    /**
     * S6/L5 (L7 finding): Ollama's internal `/v1/tokenize` is not a public route (404 measured live). A
     * chat completion with `max_tokens: 1` runs the model for exactly one output token and returns the
     * real `usage.prompt_tokens` — exact, local, and free (just one generated token), unlike a dedicated
     * counting endpoint.
     */
    public function countTokens(InternalRequest $request, array $providerFields = []): TokenCount
    {
        // The count IS a chat call, so it carries the same provider fields chat() sends: exact for the real request.
        $payload = [...$this->toPayload($request), ...$providerFields];
        $payload['max_tokens'] = 1;
        $payload['stream'] = false;
        unset($payload['stream_options']);

        $data = $this->httpClient($this->config->timeout ?? 60)->post($this->endpointPath(), $payload);

        return new TokenCount(
            inputTokens: $data['usage']['prompt_tokens'] ?? 0,
            source: 'provider',
            provider: $this->name(),
            model: $this->config->defaultModel,
        );
    }

    /**
     * The multipart `file` part. For a path (old constructor or `::from()` with a path), the file is
     * re-opened per attempt via a Closure (HC-12). For base64/URL input, the bytes are already resolved
     * and cached on the `MediaFile`, so a string part is retry-safe by itself.
     */
    private static function filePart(string $filePath, \Closure $media): array
    {
        if ($filePath !== '') {
            return ['name' => 'file', 'contents' => fn () => fopen($filePath, 'r'), 'filename' => basename($filePath)];
        }

        $media = $media();

        return [
            'name'     => 'file',
            'contents' => $media->bytes(),
            'filename' => $media->filename(),
            'headers'  => ['Content-Type' => $media->mimeType()],
        ];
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
