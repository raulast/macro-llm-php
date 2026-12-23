# Observability

PSR-3 logging plus a small observer interface — ~6 event types, one value object, one
interface. This reverses the earlier "no events" decision deliberately: the surface stays small
on purpose rather than growing into a full tracing framework.

## The event table

| `ObservationType` | Emitted by | Key fields | PSR-3 level (`LoggingObserver` default) |
| --- | --- | --- | --- |
| `Request` | `MacroLLM::chat()`, `MacroLLM::stream()` | `requestId`, `provider`, `model` | info |
| `Response` | `MacroLLM::chat()`, `MacroLLM::stream()` | `requestId`, `provider`, `model`, `durationMs`, `usage`, `finishReason` | info |
| `ToolCall` | `Agent::run()`, `Agent::stream()` | `toolName`, `durationMs`, `outcome` (`ok`/`error`/`denied`) | info |
| `Error` | `MacroLLM::chat()`, `MacroLLM::stream()` | `requestId`, `provider`, `model`, `durationMs`, `error` | error |
| `Retry` | `HttpClient` | `requestId`, `provider`, `attempt`, `reason`, `durationMs` (delay) | warning |
| `Failover` | `MacroLLM` (`throughChain()`) | `fromProvider`, `toProvider`, `reason` | warning |

Every field is on `MacroLLM\Observability\Observation`, a single `readonly` value object with
named static constructors (`Observation::request()`, `::response()`, `::error()`, `::retry()`,
`::failover()`, `::toolCall()`). Unused fields are `null`.

## Correlation

`chat()` and `stream()` each generate one random `requestId` (16 hex chars) shared by every
`Request`/`Response`/`Error`/`Retry` observation produced while serving that call — including
retries on the same provider. A `Failover` observation carries both `fromProvider` and
`toProvider` instead of a single `provider`, since it describes the hop itself. `ToolCall`
observations are per-tool-call, not per-request, and carry their own identity via `toolName`.

## The never-break guarantee

An observer must never break the call it is watching. `MacroLLM` and `Agent` wrap every
`observe()` call in `try { ... } catch (\Throwable) {}`; a throwing observer is silently
swallowed. `HttpClient` does the same around its `Retry` emission. This means a bug in your own
observer can never turn a working request into a failed one — but it also means a broken observer
fails silently, so test it the way `LoggingObserver` is tested: by injecting a recording logger or
observer in your own test suite.

## Wiring an observer

```php
use MacroLLM\Observability\CallbackObserver;

$llm = MacroLLM::standalone($config, new CallbackObserver(function ($observation) {
    // $observation->type, ->provider, ->model, ->durationMs, ->usage, ...
}));

// Or via the constructor directly:
$llm = new MacroLLM($config, $providers, observer: $observer);

// Agents inherit the MacroLLM instance's observer automatically:
$agent = $llm->agent(new AgentConfig(provider: 'openai'));
```

The default, with no observer passed, is `NullObserver` — zero overhead, nothing recorded.

## PSR-3 example (works with any PSR-3 logger, e.g. Monolog)

```php
use MacroLLM\Observability\LoggingObserver;
// use Monolog\Logger; use Monolog\Handler\StreamHandler;
// $logger = new Logger('macro-llm');
// $logger->pushHandler(new StreamHandler('php://stderr'));

$observer = new LoggingObserver($logger); // any Psr\Log\LoggerInterface
$llm = MacroLLM::standalone($config, $observer);
```

Pass a second constructor argument (`new LoggingObserver($logger, 'debug')`) to force every
observation to one PSR-3 level instead of the per-type defaults above.

## Callback example: a latency/tokens dashboard

```php
use MacroLLM\Observability\CallbackObserver;
use MacroLLM\Observability\ObservationType;

$metrics = []; // e.g. push to a time-series store instead

$observer = new CallbackObserver(function ($observation) use (&$metrics) {
    if ($observation->type === ObservationType::Response) {
        $metrics[] = [
            'provider' => $observation->provider,
            'model' => $observation->model,
            'latency_ms' => $observation->durationMs,
            'prompt_tokens' => $observation->usage?->promptTokens,
            'completion_tokens' => $observation->usage?->completionTokens,
        ];
    }
});
```

Combine a `LoggingObserver` and a `CallbackObserver` with `CompositeObserver` when you need both:

```php
use MacroLLM\Observability\CompositeObserver;

$observer = new CompositeObserver($loggingObserver, $callbackObserver);
```

## Not covered yet

`embed()`, `image()`, `audio()`, `transcribe()`, `translate()`, `decide()` and `rerank()` do not
emit observations yet — only `chat()`, `stream()`, the `Agent` tool loop, HTTP retries, and
provider failover do.
