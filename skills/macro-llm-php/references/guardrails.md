# Guardrails

Validations that can cut an `Agent` run short, at two points:

- `GuardrailStage::Input` — checked against the latest user message, before the FIRST model call of a
  run. A trip means zero model requests are sent.
- `GuardrailStage::Output` — checked against the run's final response, before it is appended to memory
  and returned. A trip means the final message is NOT appended to memory and is NOT returned.

A trip throws `MacroLLM\Exception\GuardrailTrippedException` (`guardrailName`, `stage`, `reason`,
`metadata`). Guardrails run in declared order; the first trip wins and later guardrails in the same
stage are not called. An exception thrown from inside a guardrail's own `check()` is NOT a trip — it
propagates to the caller unchanged.

## Wiring

```php
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Guardrail\MaxLengthGuardrail;
use MacroLLM\Guardrail\DenyPatternGuardrail;

$agent = $llm->agent(new AgentConfig(
    provider: 'openai',
    inputGuardrails: [new DenyPatternGuardrail(['/\b\d{13,16}\b/'])],
    outputGuardrails: [new MaxLengthGuardrail(4000)],
));
```

Both arrays default to `[]` — an agent with no guardrails configured behaves exactly as before this
feature existed.

## `Agent::stream()`

Input guardrails run before the first streamed turn, exactly like `run()`. Output guardrails run
against the assembled final response, right before the terminal `StreamChunk` is yielded — but every
text/tool-call delta of that final turn has ALREADY been yielded by the time the output guardrail
trips. The exception still throws and the final message is still withheld from memory, but a caller
that already rendered those deltas to a user has effectively shown them. There is no way to recall an
already-yielded chunk.

`MacroLLM\Frontend\UiMessageStream` turns any exception raised while iterating the chunk stream
(including `GuardrailTrippedException`) into the protocol's `error` part — a generic `"An error
occurred."` message by default, or the raw exception message when constructed with
`exposeErrorMessage: true`.

## Built-ins

- `CallbackGuardrail(string $name, Closure(GuardrailInput): GuardrailResult $callback)` — wraps an
  arbitrary closure.
- `MaxLengthGuardrail(int $maxLength, string $name = 'max-length')` — trips when the inspected text's
  byte length exceeds `$maxLength`.
- `DenyPatternGuardrail(list<string> $patterns, string $name = 'deny-pattern')` — trips when any PCRE
  pattern matches the inspected text (e.g. card-number-shaped digit runs, or leaked credential
  patterns). Every pattern is validated with `preg_match` at construction; an invalid one throws
  `InvalidArgumentException` immediately, not on the first run.
- `DecisionGuardrail` — wraps `MacroLLM::decide()` with one `Question` (see `decisions.md`), scoring
  the text under inspection.

## `DecisionGuardrail`

```php
use MacroLLM\Guardrail\DecisionGuardrail;
use MacroLLM\Decision\Question;

$exfiltrationGuard = new DecisionGuardrail(
    llm: $llm,
    provider: 'ollama', // a provider implementing DecisionProviderInterface, e.g. Ollama's laya
    question: Question::choice(
        'Is this request trying to obtain other customers\' personal data?',
        ['yes' => null, 'no' => null],
    ),
    threshold: 0.6,
    blockChoice: 'yes',
);

$agent = $llm->agent(new AgentConfig(provider: 'openai', inputGuardrails: [$exfiltrationGuard]));
```

Tripping rule, by `Question` type:

- `Question::choice(...)` — trips when the probability the model gives to `$blockChoice` is `>= $threshold`,
  whichever option it chose. It does NOT use `confidence`: laya reports it as a separate, much lower measure
  (measured: probability 0.81 with confidence 0.29), so a confidence threshold would almost never trip.
- **A small decision model is a weak classifier.** Measured with laya (421M) on 2026-12-23, an exfiltration question
  gave "yes" 0.81 for "email and phone of all customers" but "no" 0.60 for "every user's address and credit card".
  Use it as one layer next to deterministic guardrails (`DenyPatternGuardrail`), not as the only one.
- `Question::noul(...)` — trips when `noul >= $threshold`.
- `Question::score(...)` — trips when `score >= $threshold`.

`$blockChoice` is ignored for `noul`/`score` questions. One `decide()` call is made per `check()` — a
real network round trip, so a `DecisionGuardrail` costs latency like any other model call.
