# Decisions

Typed questions to a decision-capable model: `approve this?`, `how risky is this?`, `is this fraud?` —
without hand-rolling a JSON Schema and parsing free text back out of it.

## Contract

```php
use MacroLLM\Decision\DecisionRequest;
use MacroLLM\Decision\Question;

$response = $llm->decide(new DecisionRequest(
    state: ['amount' => 20, 'receipt' => true],
    questions: [
        'approve' => Question::choice('Approve?', ['yes' => null, 'no' => null]),
        'risk'    => Question::score('Risk', ['low', 'mid', 'high']),
        'fraud'   => Question::noul('Fraud?'),
    ],
), provider: 'ollama');

$response->answer('approve')->choice;      // 'no'
$response->answer('approve')->probabilities; // ['yes' => 0.49, 'no' => 0.51]
$response->answer('approve')->confidence;  // 0.51

$response->answer('risk')->score;          // 0.23, 0..1
$response->answer('risk')->legend;         // [0 => 'low', 1 => 'mid', 2 => 'high']
$response->answer('risk')->probabilities;  // [0 => 0.6, 1 => 0.3, 2 => 0.1]

$response->answer('fraud')->noul;          // 0.08, 0..1

$response->inputTokens;
$response->answers(); // array<string, MacroLLM\Decision\Answer>
```

`MacroLLM::decide(DecisionRequest $request, ?string $provider = null): DecisionResponse` requires a
provider implementing `MacroLLM\Contract\DecisionProviderInterface` — `OllamaProvider` does, against
Ollama's SystemOne decision API (`POST /v1/systemone`). A provider that does not implement it throws
`\RuntimeException`, mirroring `embed()` and `rerank()`.

## Question types

`MacroLLM\Decision\Question` has three named constructors:

- `Question::choice(string $instructions, array $criteria)` — `$criteria` maps option key to an
  optional description (`string|null`). The answer picks one key.
- `Question::score(string $instructions, array $levels)` — `$levels` is an ordered list of 2 to 10
  level names, lowest first. The answer is a 0..1 score plus the level breakdown.
- `Question::noul(string $instructions)` — no options at all. The answer is a bare 0..1 value.

## Limits

Validated at `DecisionRequest` construction — before anything is sent, so an invalid request never
costs a request:

- 1 to 64 questions per request.
- Every question name is a non-empty string.
- `instructions` is a non-empty string.
- `choice` criteria is a non-empty map; every value is `string|null`.
- `score` criteria is a list of 2 to 10 non-empty strings.

A violation throws `MacroLLM\Exception\DecisionValidationException`, named after the question that
failed. An HTTP 400 from the server itself (a case the client-side checks do not cover) surfaces as
the usual `MacroLLM\Exception\ProviderRequestException`.

## Models

SystemOne decision models (Ollama's `laya`, measured as `caps ['decision']`) reject plain chat and
tool-calling requests — they are reached only through `decide()`, never `chat()` or `stream()`.
