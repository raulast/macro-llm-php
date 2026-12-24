# Handoffs

A model-driven transfer of the conversation to another agent, as in the OpenAI Agents SDK. The model
itself decides to call `transfer_to_<name>`; this is distinct from `MacroLLM\Orchestration`, which
routes code-driven, before any model call is made.

## Concept vs `Orchestrator`

- `Orchestration` picks the agent BEFORE the first model call, by code (e.g. keyword routing, a
  classifier). The chosen agent's `AgentConfig` is used from the start.
- `Handoff` lets a running agent's OWN model decide, mid-conversation, that a different agent should
  take over — e.g. a triage agent recognizing a billing question and calling `transfer_to_billing`.

## Configuration

```php
use MacroLLM\Agent\AgentConfig;
use MacroLLM\Agent\Handoff;

$billing = new AgentConfig(
    provider: 'openai',
    systemPrompt: 'You are the billing agent. Answer billing questions briefly.',
);

$support = new AgentConfig(
    provider: 'openai',
    systemPrompt: 'You are the support agent. Help with account and login issues.',
);

$triage = new AgentConfig(
    provider: 'openai',
    systemPrompt: 'You are the triage agent. Route billing questions to billing and account issues to support.',
    handoffs: [
        new Handoff('billing', $billing, 'Transfer to the billing agent for payment/refund questions.'),
        new Handoff('support', $support, 'Transfer to the support agent for account/login issues.'),
    ],
);

$agent = $llm->agent($triage);
$response = $agent->run('I was charged twice, can you refund one?');

$agent->lastRunHandoffs(); // ['billing']
```

Each `Handoff` is exposed to the model as a tool named `transfer_to_<name>` with one optional string
parameter `reason`, and the handoff's `description` as the tool description. `Handoff::$name` must
match `/^[a-z0-9_-]{1,48}$/`. `AgentConfig::$handoffs` rejects duplicate names and any name whose tool
name collides with a regular tool already offered to the agent.

An optional `inputFilter` closure (`list<InternalMessage> → list<InternalMessage>`) can trim or
redact the carried history before the target agent sees it:

```php
new Handoff('billing', $billing, 'Transfer to billing.', inputFilter: fn (array $messages) => array_slice($messages, -6));
```

## Semantics

- **One transfer wins.** If a turn's tool calls include a transfer together with other tool calls, the
  transfer wins: the other calls are NOT executed and get an error `ToolResult` ("not executed:
  handoff to `<name>`"). The transfer itself gets an ok `ToolResult` ("Transferred to `<name>`") so the
  transcript stays valid for every provider.
- **The target replaces the source.** The target's system prompt replaces the source's, the target's
  tools and handoffs apply from that point on, and the carried history (after the optional
  `inputFilter`) continues into the target's turns.
- **Depth limit.** `AgentConfig::$maxHandoffDepth` (default 5, on the FIRST agent of the chain) bounds
  how many transfers one run may make. Exceeding it throws `MacroLLM\Exception\HandoffLoopException`
  with the full chain (`$chain`, `$maxDepth`).
- **Guardrails.** Input guardrails run exactly once, at the very start of the run, against the first
  agent's input. Output guardrails are those of the agent that produced the FINAL response (the last
  agent in the chain), checked once before that response is returned.
- **Memory.** The run's memory is always the FIRST agent's `AgentConfig::$memory` — handoffs never
  switch memory implementations mid-run.
- **Cost.** `Agent::lastRunCost()` sums every model turn of the WHOLE run, across every agent in the
  chain.
- **Observability.** The transfer itself emits a `ToolCall` `Observation` with `outcome: 'handoff'` and
  `context: ['target' => '<name>']`.
- **Streaming.** `Agent::stream()` supports handoffs with no extra protocol concept: the transfer
  appears as the same tool-call/tool-result `StreamChunk` an ordinary tool turn produces (reusing the
  existing `toolResults` chunk from the frontend streaming protocol), then the target agent's turns
  stream normally. `MacroLLM\Frontend\UiMessageStream` needs no handoff-specific code — its existing
  step boundaries already separate the transfer's step from the target's.
- **No handoffs configured** (`handoffs: []`, the default) is byte-identical to today's behaviour: no
  `transfer_to_*` tool is ever added to the request sent to the provider.
