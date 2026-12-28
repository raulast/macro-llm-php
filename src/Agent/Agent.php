<?php

declare(strict_types=1);

namespace MacroLLM\Agent;

use MacroLLM\Exception\GuardrailTrippedException;
use MacroLLM\Exception\HandoffLoopException;
use MacroLLM\Exception\MaxToolIterationsException;
use MacroLLM\Exception\SkillToolConflictException;
use MacroLLM\Guardrail\GuardrailInput;
use MacroLLM\Guardrail\GuardrailStage;
use MacroLLM\MacroLLM;
use MacroLLM\Observability\NullObserver;
use MacroLLM\Observability\Observation;
use MacroLLM\Observability\ObserverInterface;
use MacroLLM\Pricing\Cost;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\Role;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\InternalResponse;
use MacroLLM\Message\StreamChunk;
use MacroLLM\Approval\PendingApproval;
use MacroLLM\Exception\SchemaValidationException;
use MacroLLM\Exception\ToolApprovalRequiredException;
use MacroLLM\Schema\SchemaValidator;
use MacroLLM\Tool\ToolCall;
use MacroLLM\Tool\ToolDefinition;
use MacroLLM\Tool\ToolResult;

final class Agent
{
    private readonly ObserverInterface $observer;

    /** Run total of the most recent {@see run()} or {@see stream()} call; null if any turn's cost was unknown. */
    private ?Cost $lastRunCost = null;

    /** @var list<string> Handoff chain of the most recent {@see run()} or {@see stream()} call. */
    private array $lastRunHandoffs = [];

    public function __construct(
        private readonly MacroLLM $llm,
        private readonly AgentConfig $config,
        ?ObserverInterface $observer = null,
    ) {
        $this->observer = $observer ?? new NullObserver();
    }

    /**
     * Run the agent with automatic tool-call loop.
     *
     * If {@see AgentConfig::$onStep} is set, the callback is invoked at each
     * meaningful event: LlmResponse, ToolCall (before execution), ToolResult
     * (after execution), and FinalResponse (before returning). Callback
     * exceptions propagate to the caller unmodified.
     */
    public function run(string|InternalRequest $input): InternalResponse
    {
        $config = $this->config;
        $providerName = $this->resolveProvider($config);

        // Resolve the offered tool map ONCE per agent in the chain. This is the single source of truth
        // for both building the request payload and executing tool calls. Tools supplied only via
        // AgentConfig::tools are included here and are fully executable without also being registered
        // in the global ToolRegistry. Handoffs (if any) are merged in as transfer_to_<name> tools.
        $handoffMap = $this->buildHandoffMap($config);
        $toolMap = $this->resolveToolMap($config) + $this->handoffToolMap($handoffMap);

        $request = $this->buildInitialRequest($input, array_values($toolMap));
        $this->runInputGuardrails($request);
        $chain = [];
        $iterations = 0;
        $stepIteration = 0;
        $runCost = Cost::zero(\MacroLLM\Pricing\DefaultPrices::AS_OF);
        $runCostUnknown = false;

        do {
            $stepIteration++;

            $turnRequest = $stepIteration === 1 ? $request : $this->withoutToolChoice($request);
            $response = $this->llm->chat($this->fitForSending($turnRequest, $config), $providerName);
            [$runCost, $runCostUnknown] = $this->accumulateCost($runCost, $runCostUnknown, $response->cost);

            if (!$response->hasToolCalls()) {
                $this->runOutputGuardrails($response, $request, $config);
                $this->recordAssistantResponse($response);

                $this->fireStep(new AgentStep(
                    type: AgentStepType::FinalResponse,
                    iteration: $stepIteration,
                    response: $response,
                ));

                $this->lastRunCost = $runCostUnknown ? null : $runCost;
                $this->lastRunHandoffs = $chain;

                return $response;
            }

            $this->recordAssistantResponse($response);

            $transfer = $this->findTransfer($response->toolCalls, $handoffMap);

            if ($transfer !== null) {
                [$toolCall, $handoff] = $transfer;

                if (count($chain) + 1 > $this->config->maxHandoffDepth) {
                    throw new HandoffLoopException([...$chain, $handoff->name], $this->config->maxHandoffDepth);
                }

                $config = $handoff->target;
                $providerName = $this->resolveProvider($config);
                $handoffMap = $this->buildHandoffMap($config);
                $toolMap = $this->resolveToolMap($config) + $this->handoffToolMap($handoffMap);

                [$request, ] = $this->applyHandoff($request, $response, $toolCall, $handoff, $stepIteration, $toolMap);
                $chain[] = $handoff->name;

                continue;
            }

            [$request, ] = $this->runToolTurn($response, $stepIteration, $request, $toolMap, $iterations, $config);
        } while (true);
    }

    /** The handoff chain (target agent names, in order) of the most recent {@see run()} or {@see stream()} call. */
    public function lastRunHandoffs(): array
    {
        return $this->lastRunHandoffs;
    }

    /** The run total across every model turn of the most recent {@see run()} or {@see stream()} call. */
    public function lastRunCost(): ?Cost
    {
        return $this->lastRunCost;
    }

    /**
     * Adds a turn's cost to the running total. A partial sum would mislead (it would look like a complete run
     * total while silently omitting a turn), so once any turn's cost is unknown the whole run total stays null.
     *
     * @return array{Cost, bool}
     */
    private function accumulateCost(Cost $runCost, bool $unknown, ?Cost $turnCost): array
    {
        if ($unknown) {
            return [$runCost, true];
        }

        if ($turnCost === null) {
            return [$runCost, true];
        }

        return [$runCost->plus($turnCost), false];
    }

    /**
     * Same tool-call loop as {@see run()}, but each model turn is streamed: text deltas and tool-call fragments are
     * yielded as they arrive. When a turn ends with tool calls, they are executed exactly as `run()` executes them
     * and the next turn is streamed; when a turn ends without tool calls, the final chunk yielded carries the same
     * {@see InternalResponse} `run()` would have returned for the same provider responses.
     *
     * Every chunk this method yields EXCEPT THE LAST has `finished: false` even though it is the end of an
     * intermediate turn — only the caller's final chunk marks the end of the whole agent run. A caller that needs to
     * tell turns apart can do so via `onStep` (a `LlmResponse` step fires at the end of each turn that had tool
     * calls).
     *
     * @return \Generator<int, StreamChunk>
     */
    public function stream(string|InternalRequest $input): \Generator
    {
        $config = $this->config;
        $providerName = $this->resolveProvider($config);
        $handoffMap = $this->buildHandoffMap($config);
        $toolMap = $this->resolveToolMap($config) + $this->handoffToolMap($handoffMap);
        $request = $this->buildInitialRequest($input, array_values($toolMap));
        $this->runInputGuardrails($request);
        $chain = [];
        $iterations = 0;
        $stepIteration = 0;
        $runCost = Cost::zero(\MacroLLM\Pricing\DefaultPrices::AS_OF);
        $runCostUnknown = false;

        do {
            $stepIteration++;

            $turnRequest = $stepIteration === 1 ? $request : $this->withoutToolChoice($request);
            $response = null;
            foreach ($this->llm->stream($this->fitForSending($turnRequest, $config), $providerName) as $chunk) {
                if ($chunk->finished) {
                    $response = $chunk->response;
                    break;
                }

                yield $chunk;
            }

            [$runCost, $runCostUnknown] = $this->accumulateCost($runCost, $runCostUnknown, $response->cost);

            if (!$response->hasToolCalls()) {
                // Already-streamed deltas above cannot be recalled: an output guardrail trip here still throws
                // and still withholds the final message from memory, but a caller that already rendered deltas
                // has effectively seen them. Document this as the streaming trade-off for output guardrails.
                $this->runOutputGuardrails($response, $request, $config);
                $this->recordAssistantResponse($response);

                $this->fireStep(new AgentStep(
                    type: AgentStepType::FinalResponse,
                    iteration: $stepIteration,
                    response: $response,
                ));

                $this->lastRunCost = $runCostUnknown ? null : $runCost;
                $this->lastRunHandoffs = $chain;

                yield new StreamChunk(delta: '', index: 0, finished: true, response: $response);

                return;
            }

            $this->recordAssistantResponse($response);

            $transfer = $this->findTransfer($response->toolCalls, $handoffMap);

            if ($transfer !== null) {
                [$toolCall, $handoff] = $transfer;

                if (count($chain) + 1 > $this->config->maxHandoffDepth) {
                    throw new HandoffLoopException([...$chain, $handoff->name], $this->config->maxHandoffDepth);
                }

                $config = $handoff->target;
                $providerName = $this->resolveProvider($config);
                $handoffMap = $this->buildHandoffMap($config);
                $toolMap = $this->resolveToolMap($config) + $this->handoffToolMap($handoffMap);

                [$request, $toolResults] = $this->applyHandoff($request, $response, $toolCall, $handoff, $stepIteration, $toolMap);
                $chain[] = $handoff->name;

                yield new StreamChunk(delta: '', index: 0, finished: false, response: $response, toolResults: $toolResults);

                continue;
            }

            [$request, $toolResults] = $this->runToolTurn($response, $stepIteration, $request, $toolMap, $iterations, $config);

            // Agent::stream() otherwise never exposes that tools ran at all: this sentinel chunk is how a
            // frontend-protocol consumer (e.g. MacroLLM\Frontend\UiMessageStream) learns the turn's tool calls
            // finished and what they returned, without this method itself knowing about any protocol.
            yield new StreamChunk(delta: '', index: 0, finished: false, response: $response, toolResults: $toolResults);
        } while (true);
    }

    /**
     * A forced {@see \MacroLLM\Message\ToolChoice} must not force again on every subsequent turn, or the
     * agent loop would never terminate (the model would be forced to call a tool forever). Applied from the
     * second model turn of a run onward; `parallelToolCalls` is unaffected, since it does not cause a loop.
     */
    private function withoutToolChoice(InternalRequest $request): InternalRequest
    {
        $options = $request->options;
        if ($options === null || $options->toolChoice === null) {
            return $request;
        }

        return new InternalRequest(
            messages: $request->messages,
            tools: $request->tools,
            configOverride: $request->configOverride,
            stream: $request->stream,
            responseFormat: $request->responseFormat,
            options: new \MacroLLM\Message\GenerationOptions(
                temperature: $options->temperature,
                maxTokens: $options->maxTokens,
                topP: $options->topP,
                stop: $options->stop,
                seed: $options->seed,
                reasoningEffort: $options->reasoningEffort,
                includeReasoning: $options->includeReasoning,
                toolChoice: null,
                parallelToolCalls: $options->parallelToolCalls,
            ),
        );
    }

    /** Applies {@see AgentConfig::$contextWindow} before a model turn; null → the request is sent as-is. */
    private function fitForSending(InternalRequest $request, AgentConfig $config): InternalRequest
    {
        return $config->contextWindow?->fit($request) ?? $request;
    }

    /**
     * Runs every {@see AgentConfig::$inputGuardrails}, in order, before the first model call of a run. First
     * trip wins (later guardrails are not called) and throws {@see GuardrailTrippedException} — no request is
     * sent at all. An exception thrown by a guardrail's own check() is not a trip and propagates unchanged.
     */
    private function runInputGuardrails(InternalRequest $request): void
    {
        if ($this->config->inputGuardrails === []) {
            return;
        }

        $input = new GuardrailInput(
            stage: GuardrailStage::Input,
            request: $request,
            latestUserText: $this->latestUserText($request),
        );

        foreach ($this->config->inputGuardrails as $guardrail) {
            $result = $guardrail->check($input);
            if ($result->tripped) {
                throw new GuardrailTrippedException(
                    $guardrail->name(),
                    GuardrailStage::Input,
                    $result->reason ?? '',
                    $result->metadata,
                );
            }
        }
    }

    /**
     * Runs every {@see AgentConfig::$outputGuardrails}, in order, against the run's final response, before it is
     * appended to memory or returned. First trip wins and throws; the final message is never appended to memory.
     * Earlier tool-turn messages of the same run were already appended by {@see runToolTurn()} and stay in memory.
     */
    private function runOutputGuardrails(InternalResponse $response, InternalRequest $request, AgentConfig $config): void
    {
        if ($config->outputGuardrails === []) {
            return;
        }

        $input = new GuardrailInput(
            stage: GuardrailStage::Output,
            request: $request,
            response: $response,
        );

        foreach ($config->outputGuardrails as $guardrail) {
            $result = $guardrail->check($input);
            if ($result->tripped) {
                throw new GuardrailTrippedException(
                    $guardrail->name(),
                    GuardrailStage::Output,
                    $result->reason ?? '',
                    $result->metadata,
                );
            }
        }
    }

    private function latestUserText(InternalRequest $request): ?string
    {
        for ($i = count($request->messages) - 1; $i >= 0; $i--) {
            $message = $request->messages[$i];
            if ($message->role === \MacroLLM\Message\Role::User && is_string($message->content)) {
                return $message->content;
            }
        }

        return null;
    }

    /**
     * Appends the assistant's message (content + any tool calls) to memory. Shared by `run()` and `stream()` so
     * memory sees the exact same message regardless of how the turn was produced.
     */
    private function recordAssistantResponse(InternalResponse $response): void
    {
        $this->config->memory->append(
            InternalMessage::assistant($response->content, $response->toolCalls, $response->providerState)
        );
    }

    /**
     * Fires the LlmResponse step, enforces maxIterations, executes every tool call the response carries, and
     * returns the request with the assistant and tool messages appended — the SAME bookkeeping `run()` always did,
     * now shared with `stream()` so neither path can drift from the other.
     *
     * @param array<string, ToolDefinition> $toolMap
     */
    /**
     * @param array<string, ToolDefinition> $toolMap
     * @return array{InternalRequest, ToolResult[]}
     */
    private function runToolTurn(
        InternalResponse $response,
        int $stepIteration,
        InternalRequest $request,
        array $toolMap,
        int &$iterations,
        AgentConfig $config,
    ): array {
        $this->fireStep(new AgentStep(
            type: AgentStepType::LlmResponse,
            iteration: $stepIteration,
            response: $response,
        ));

        if (++$iterations >= $config->maxIterations) {
            throw new MaxToolIterationsException($iterations, $response);
        }

        // Append assistant message (with tool calls) to request first. The provider's reasoning state (T7b)
        // travels with it, so the next turn re-sends it unchanged.
        $request = $request->appended(
            InternalMessage::assistant($response->content, $response->toolCalls, $response->providerState)
        );

        // Execute each tool call using the scoped tool map, not the global registry.
        // If the model requests a tool that was not offered to this agent, produce
        // an error result and continue — the model can self-correct on the next turn.
        $toolResults = [];
        foreach ($response->toolCalls as $toolCall) {
            $this->fireStep(new AgentStep(
                type: AgentStepType::ToolCall,
                iteration: $stepIteration,
                toolCall: $toolCall,
            ));
            $toolStart = microtime(true);
            $outcome = 'ok';

            if (!isset($toolMap[$toolCall->name])) {
                // Defense-in-depth: tool was not offered to this agent.
                // Return a descriptive error so the model can recover.
                $toolResult = ToolResult::error(
                    $toolCall->id,
                    $toolCall->name,
                    "Tool '{$toolCall->name}' is not available to this agent.",
                );
                $outcome = 'denied';
            } else {
                $definition = $toolMap[$toolCall->name];

                // Asked OUTSIDE the try below, and that placement is load-bearing: the generic `catch
                // (\Throwable)` would swallow the approval requirement, turning "a human must decide" into "the
                // tool errored" and letting the loop continue as though nothing needed deciding.
                $denial = $this->approvalFor($toolCall, $definition, $request, $config);

                if ($denial !== null) {
                    $toolResult = $denial;
                    $outcome = 'denied';
                } else {
                    try {
                        // The schema a tool declares is enforced BEFORE its callable runs. A schema the package
                        // accepts and never checks is worse than no schema at all: it looks like a contract while
                        // enforcing nothing, and a model can then hand a tool arguments the tool never asked for.
                        (new SchemaValidator())->validate($toolCall->arguments, $definition->parameters);

                        $result = ($definition->callable)($toolCall->arguments);
                        $toolResult = ToolResult::ok($toolCall->id, $toolCall->name, $result);
                    } catch (SchemaValidationException $e) {
                        // Not a crash: the loop exists so the model can correct itself, and the message carries the
                        // failing path for exactly that reason.
                        $toolResult = ToolResult::error(
                            $toolCall->id,
                            $toolCall->name,
                            'Invalid arguments: ' . $e->getMessage(),
                        );
                        $outcome = 'error';
                    } catch (\Throwable $e) {
                        $toolResult = ToolResult::error($toolCall->id, $toolCall->name, $e->getMessage());
                        $outcome = 'error';
                    }
                }
            }

            $this->fireStep(new AgentStep(
                type: AgentStepType::ToolResult,
                iteration: $stepIteration,
                toolCall: $toolCall,
                toolResult: $toolResult,
            ));

            $this->emit(Observation::toolCall(
                bin2hex(random_bytes(8)),
                $toolCall->name,
                (microtime(true) - $toolStart) * 1000,
                $outcome,
            ));

            $toolMessage = InternalMessage::tool($toolResult);
            $this->config->memory->append($toolMessage);
            $request = $request->appended($toolMessage);
            $toolResults[] = $toolResult;
        }

        return [$request, $toolResults];
    }

    /**
     * Invoke the onStep callback if configured. Exceptions propagate to caller.
     */
    private function fireStep(AgentStep $step): void
    {
        if ($this->config->onStep !== null) {
            ($this->config->onStep)($step);
        }
    }

    /** Observer failures never break the run: every `observe()` is wrapped here (L7). */
    private function emit(Observation $observation): void
    {
        try {
            $this->observer->observe($observation);
        } catch (\Throwable) {
        }
    }



    /**
     * Build the initial InternalRequest from user input.
     *
     * @param ToolDefinition[] $tools Pre-resolved tool list to include in the request.
     */
    /**
     * A tool that declares itself dangerous does not run until a human says so.
     *
     * Returns the denial to hand back to the model, or null when the call may proceed. The no-approver case THROWS
     * instead of denying, because a silent denial would let the agent keep working while the human who marked the
     * tool as dangerous never learns it was about to fire.
     *
     * @return ToolResult|null
     */
    private function approvalFor(ToolCall $toolCall, ToolDefinition $definition, InternalRequest $request, AgentConfig $config): ?ToolResult
    {
        if (!$definition->requiresApproval) {
            return null;
        }

        $pending = new PendingApproval(
            toolCallId: $toolCall->id,
            toolName: $toolCall->name,
            arguments: $toolCall->arguments,
            description: $definition->description,
        );

        $approver = $config->approveToolCalls;

        if ($approver === null) {
            throw ToolApprovalRequiredException::noApprover($pending, $request->messages);
        }

        if ($approver($pending)->allowsExecution()) {
            return null;
        }

        // A denial is a result the model can act on, not an exception: it can ask for something else, or explain why
        // this call is the one it needs.
        return ToolResult::error(
            $toolCall->id,
            $toolCall->name,
            sprintf(
                'The call to "%s" was declined, so it did not run. Try another approach, or explain why this call is '
                . 'needed.',
                $toolCall->name,
            ),
        );
    }

    private function buildInitialRequest(string|InternalRequest $input, array $tools): InternalRequest
    {
        if (is_string($input)) {
            $input = new InternalRequest(
                messages: [InternalMessage::user($input)],
            );
        }

        // Prepend memory history
        $historyMessages = $this->config->memory->getHistory();

        // Assemble system prompt
        $systemPrompt = $this->assembleSystemPrompt($this->config);

        $messages = [];
        if ($systemPrompt !== '') {
            $messages[] = InternalMessage::system($systemPrompt);
        }
        $messages = array_merge($messages, $historyMessages, $input->messages);

        return new InternalRequest(
            messages: $messages,
            tools: $tools,
            configOverride: $input->configOverride,
            stream: false,
            // The request's own format wins over the agent's: it is the more specific of the two, and it is what
            // the caller passed for THIS call. Without this line the format was dropped here, so structured
            // output was unreachable from an agent even on a provider that supports it.
            responseFormat: $input->responseFormat ?? $this->config->responseFormat,
            options: $input->options ?? $this->config->options,
        );
    }

    /**
     * Resolve provider: AgentConfig > skill config override > global default.
     */
    private function resolveProvider(AgentConfig $config): string
    {
        if ($config->provider !== null) {
            return $config->provider;
        }

        // Check skill config overrides (first skill with a provider wins)
        foreach ($config->skillNames as $skillName) {
            $skill = $this->llm->skills()->get($skillName);
            $override = $skill->getConfigOverride();
            if ($override !== null && $override->defaultProvider() !== null) {
                return $override->defaultProvider();
            }
        }

        $default = $this->llm->config()->defaultProvider();
        if ($default !== null) {
            return $default;
        }

        $all = $this->llm->providers()->all();
        if (count($all) > 0) {
            return array_key_first($all);
        }

        throw new \RuntimeException('No provider available for agent.');
    }

    /**
     * Assemble system prompt: AgentConfig prompt first, then skill prompts.
     */
    private function assembleSystemPrompt(AgentConfig $config): string
    {
        $parts = [];

        if ($config->systemPrompt !== null && $config->systemPrompt !== '') {
            $parts[] = $config->systemPrompt;
        }

        foreach ($config->skillNames as $skillName) {
            $skill = $this->llm->skills()->get($skillName);
            $prompt = $skill->getSystemPrompt();
            if ($prompt !== '') {
                $parts[] = $prompt;
            }
        }

        return implode($config->skillSeparator, $parts);
    }

    /**
     * Resolve tools offered to this agent, keyed by tool name.
     *
     * Precedence (highest → lowest):
     * - Skill tools, in skill composition order. Two skills declaring the same name throw.
     * - Direct AgentConfig::tools, appended after skill tools. Skill wins silently on collision.
     *
     * Direct tools in AgentConfig::tools are intentionally NOT required to be registered
     * in the global ToolRegistry — they are resolved from the config object directly and
     * are fully executable by this agent.
     *
     * @return array<string, ToolDefinition>
     * @throws SkillToolConflictException
     */
    private function resolveToolMap(AgentConfig $config): array
    {
        /** @var array<string, ToolDefinition> $resolved */
        $resolved = [];

        /** @var array<string, string> $toolOwners tool name → skill name */
        $toolOwners = [];

        // Skill tools first (in order) — looked up from global registry as before
        foreach ($config->skillNames as $skillName) {
            $skill = $this->llm->skills()->get($skillName);

            foreach ($skill->getTools() as $toolName) {
                if (isset($toolOwners[$toolName])) {
                    throw new SkillToolConflictException(
                        $toolName,
                        $toolOwners[$toolName],
                        $skillName,
                    );
                }

                $toolOwners[$toolName] = $skillName;
                $resolved[$toolName] = $this->llm->tools()->get($toolName);
            }
        }

        // Then append direct tools (skill wins silently on name collision)
        foreach ($config->tools as $tool) {
            if (!isset($resolved[$tool->name])) {
                $resolved[$tool->name] = $tool;
            }
        }

        return $resolved;
    }

    /**
     * Resolve tools as an ordered list for use in the request payload.
     *
     * @return ToolDefinition[]
     */
    private function resolveTools(): array
    {
        return array_values($this->resolveToolMap($this->config));
    }

    /** @return array<string, Handoff> keyed by `transfer_to_<name>` tool name */
    private function buildHandoffMap(AgentConfig $config): array
    {
        $map = [];
        foreach ($config->handoffs as $handoff) {
            $map[$handoff->toolName()] = $handoff;
        }

        return $map;
    }

    /**
     * @param array<string, Handoff> $handoffMap
     * @return array<string, ToolDefinition>
     */
    private function handoffToolMap(array $handoffMap): array
    {
        $tools = [];
        foreach ($handoffMap as $toolName => $handoff) {
            $tools[$toolName] = new ToolDefinition(
                name: $toolName,
                description: $handoff->description,
                parameters: ['type' => 'object', 'properties' => ['reason' => ['type' => 'string']]],
                callable: static fn (array $args) => null,
            );
        }

        return $tools;
    }

    /**
     * @param ToolCall[] $toolCalls
     * @param array<string, Handoff> $handoffMap
     * @return array{ToolCall, Handoff}|null
     */
    private function findTransfer(array $toolCalls, array $handoffMap): ?array
    {
        foreach ($toolCalls as $toolCall) {
            if (isset($handoffMap[$toolCall->name])) {
                return [$toolCall, $handoffMap[$toolCall->name]];
            }
        }

        return null;
    }

    /**
     * Executes a handoff: records every tool call of the turn (the transfer gets an ok ToolResult, any other
     * call in the same turn gets an error ToolResult — the transfer wins), then rebuilds the request for the
     * target agent: its system prompt replaces the source's, its tools apply, and the carried history (after the
     * handoff's optional input filter) is kept. Memory is always the root agent's — the run's memory never changes.
     *
     * @param array<string, ToolDefinition> $targetToolMap
     * @return array{InternalRequest, ToolResult[]}
     */
    private function applyHandoff(
        InternalRequest $request,
        InternalResponse $response,
        ToolCall $transferCall,
        Handoff $handoff,
        int $stepIteration,
        array $targetToolMap,
    ): array {
        $request = $request->appended(
            InternalMessage::assistant($response->content, $response->toolCalls, $response->providerState)
        );

        $toolResults = [];

        foreach ($response->toolCalls as $toolCall) {
            $this->fireStep(new AgentStep(type: AgentStepType::ToolCall, iteration: $stepIteration, toolCall: $toolCall));

            if ($toolCall->id === $transferCall->id) {
                $toolResult = ToolResult::ok($toolCall->id, $toolCall->name, "Transferred to {$handoff->name}");
                $this->emit(Observation::toolCall(
                    bin2hex(random_bytes(8)),
                    $toolCall->name,
                    0.0,
                    'handoff',
                    ['target' => $handoff->name],
                ));
            } else {
                $toolResult = ToolResult::error(
                    $toolCall->id,
                    $toolCall->name,
                    "not executed: handoff to {$handoff->name}",
                );
            }

            $this->fireStep(new AgentStep(
                type: AgentStepType::ToolResult,
                iteration: $stepIteration,
                toolCall: $toolCall,
                toolResult: $toolResult,
            ));

            $toolMessage = InternalMessage::tool($toolResult);
            $this->config->memory->append($toolMessage);
            $request = $request->appended($toolMessage);
            $toolResults[] = $toolResult;
        }

        $messages = $handoff->inputFilter !== null ? ($handoff->inputFilter)($request->messages) : $request->messages;
        $messages = array_values(array_filter($messages, static fn (InternalMessage $m) => $m->role !== Role::System));

        $targetSystemPrompt = $this->assembleSystemPrompt($handoff->target);
        if ($targetSystemPrompt !== '') {
            array_unshift($messages, InternalMessage::system($targetSystemPrompt));
        }

        $newRequest = new InternalRequest(
            messages: $messages,
            tools: array_values($targetToolMap),
            configOverride: $request->configOverride,
            stream: $request->stream,
            responseFormat: $handoff->target->responseFormat ?? $request->responseFormat,
            options: $handoff->target->options ?? $request->options,
        );

        return [$newRequest, $toolResults];
    }
}
