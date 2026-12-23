# Context window management

Memory does not recorte or resume on its own: `ConversationMemoryInterface` just stores everything
it is given (see `core-types.md`). With a small local model — the Ollama `laya` decision model has
a 512-token context — a few turns of real conversation is enough to overflow it, and nothing in the
package protected against that until `MacroLLM\Context`.

## The pieces

| Class | Namespace | Role |
| --- | --- | --- |
| `TokenCounterInterface` | `MacroLLM\Context\TokenCounterInterface` | `count(InternalMessage[]): int` |
| `EstimatingTokenCounter` | `MacroLLM\Context\EstimatingTokenCounter` | Default counter: no tokenizer dependency |
| `ContextStrategyInterface` | `MacroLLM\Context\ContextStrategyInterface` | `fit(messages, budget, counter): InternalMessage[]` |
| `TruncateOldestStrategy` | `MacroLLM\Context\TruncateOldestStrategy` | Default strategy: drops oldest messages first |
| `SummarizeOldestStrategy` | `MacroLLM\Context\SummarizeOldestStrategy` | Opt-in: summarizes the dropped prefix with an LLM call |
| `ContextWindow` | `MacroLLM\Context\ContextWindow` | Value object `AgentConfig` carries; `fit(InternalRequest): InternalRequest` |
| `ContextOverflowException` | `MacroLLM\Exception\ContextOverflowException` | Thrown when even the protected minimum does not fit |

## `EstimatingTokenCounter` — an estimate, not a real tokenizer

It errs **high on purpose**: an undercount would let a budget meant to protect a small context overflow the
model anyway. Calibrated against real tokenizers (Ollama `prompt_tokens`, qwen3:0.6b and lfm3:1.7b):

| Content | Real bytes/token | Estimate |
|---|---|---|
| Spanish text | 3.3-3.6 | `ceil(bytes / 3)` |
| English text | 5.2 | `ceil(bytes / 3)` (overestimates ~1.7x: safe, some budget unused) |
| Tool-call arguments and tool results (JSON) | 2.2-2.4 | `ceil(bytes / 2)` |
| Per-message template | 6-7 tokens | 8 |

An earlier `chars / 4` rule undercounted Spanish by ~20% and JSON by ~45%. An image or
audio `ContentPart` counts as a fixed estimate (85) regardless of its real size — the actual
provider cost is not knowable without calling the provider. This is deliberately NOT a real
tokenizer: it has no model-specific vocabulary dependency, so it is wrong by some margin for every
real provider. Use it to stay safely under a budget, not to predict exact billed tokens — for that,
read the provider's own `Usage` from the response (`core-types.md`).

## `TruncateOldestStrategy` (default)

Invariants, always:

- Every **system** message is kept, in place.
- The most recent **user** message is kept.
- An assistant message with `tool_calls` and the tool-result messages answering it are dropped or
  kept together — never one without the other.
- Relative order of kept messages is preserved.
- If the conversation already fits the budget, it is returned unchanged (same array).

It drops the oldest non-protected message group first, one group at a time, until the result fits.

## `SummarizeOldestStrategy` (opt-in)

Needs a `MacroLLM` instance (and optionally a provider name and a custom prompt). When the
conversation does not fit:

1. Figures out what `TruncateOldestStrategy` would have dropped.
2. Makes ONE chat call asking the model to summarize that dropped prefix.
3. Inserts the summary as a single **system** message, placed right after the existing system
   messages (before the rest of the truncated conversation).

If the summary call throws, or the result (with the summary inserted) still does not fit the
budget, this strategy falls back to plain truncation. It never throws for a failed summary — a
context-management strategy failing must not turn into a request failure.

```php
use MacroLLM\Context\ContextWindow;
use MacroLLM\Context\SummarizeOldestStrategy;

$contextWindow = new ContextWindow(
    maxTokens: 400, // e.g. the laya 512-token budget, leaving headroom for the reply
    strategy: new SummarizeOldestStrategy($llm, provider: 'ollama'),
);
```

## Wiring it into an agent

`AgentConfig::$contextWindow` is `null` by default, which is byte-identical to today's behaviour —
the full memory history is always sent. Set it to trim what is SENT before every model turn,
without ever mutating what memory holds:

```php
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Context\ContextWindow;

$agent = $llm->agent(new AgentConfig(
    provider: 'ollama',
    memory: $memory,
    contextWindow: new ContextWindow(maxTokens: 400),
));
```

`Agent::run()` and `Agent::stream()` both call `ContextWindow::fit()` on the outgoing request
before every model turn (including every turn inside a tool-call loop). Memory itself (`$memory`)
always keeps the full, untrimmed conversation; only the request the provider actually sees is
shortened.

## `ContextOverflowException`

Raised by `ContextWindow::fit()` when the protected minimum — system messages, the latest user
turn, and any tool-call/tool-result pair it depends on — still exceeds `maxTokens` after the
strategy has dropped everything else it could. There is nothing left to trim, so the request is
never sent silently truncated below what it needs: the caller must raise `maxTokens`, shorten the
system prompt, or shorten the latest turn.
