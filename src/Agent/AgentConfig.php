<?php

declare(strict_types=1);

namespace MacroLLM\Agent;

use Closure;
use MacroLLM\Agent\Memory\NullMemory;
use MacroLLM\Approval\Decision;
use MacroLLM\Approval\PendingApproval;
use MacroLLM\Context\ContextWindow;
use MacroLLM\Contract\ConversationMemoryInterface;
use MacroLLM\Guardrail\GuardrailInterface;
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Agent\Handoff;
use MacroLLM\Message\ResponseFormat;
use MacroLLM\Tool\ToolDefinition;

final class AgentConfig
{
    /**
     * @param string|null $provider Provider name override (null → global default)
     * @param string|null $systemPrompt Direct system prompt
     * @param ToolDefinition[] $tools Direct tool definitions
     * @param string[] $skillNames Skill names to resolve from SkillRegistry
     * @param string $skillSeparator Separator for composing skill prompts
     * @param int $maxIterations Maximum tool-call loop iterations
     * @param ConversationMemoryInterface $memory Conversation memory implementation
     * @param Closure(AgentStep): void|null $onStep Optional step callback fired at each
     *        meaningful event in the tool-call loop (LlmResponse, ToolCall, ToolResult,
     *        FinalResponse). Exceptions thrown by the callback propagate to the caller.
     *        Pass null (default) to disable — zero overhead on the hot path.
     * @param ResponseFormat|null $responseFormat Structured output the agent must produce. A format set on the
     *        request passed to `run()` wins over this one, because it is the more specific of the two.
     * @param Closure(PendingApproval): Decision|null $approveToolCalls Consulted before a tool that declares
     *        `requiresApproval` runs; returning anything but `Decision::Approve` denies the call. Leave null when no
     *        tool needs approval. When a tool needs it and this is null, the agent THROWS rather than running the
     *        tool or denying it silently, so a human hears about it.
     * @param GenerationOptions|null $options Generation parameters (temperature, maxTokens, topP, stop, seed)
     *        carried on every request this agent builds. The request's own `options` wins when both are set.
     * @param ContextWindow|null $contextWindow When set, applied to the outgoing request before EVERY model
     *        turn (`run()` and `stream()`) — trims what is sent, never memory. Null (default) is byte-identical
     *        to today's behaviour: the full history is always sent.
     * @param GuardrailInterface[] $inputGuardrails Checked, in order, against the latest user message before
     *        the FIRST model call of a run. First trip wins and throws {@see \MacroLLM\Exception\GuardrailTrippedException}
     *        before any request is sent. Empty (default) is byte-identical to today's behaviour.
     * @param GuardrailInterface[] $outputGuardrails Checked, in order, against the run's final response before it
     *        is appended to memory and returned. A trip throws and the final message is NOT appended to memory.
     *        Empty (default) is byte-identical to today's behaviour.
     * @param Handoff[] $handoffs Model-driven transfers to other agents, each exposed as a tool
     *        `transfer_to_<name>`. Empty (default) is byte-identical to today's behaviour: no transfer tools are
     *        ever sent to the provider.
     * @param int $maxHandoffDepth Maximum number of handoffs in one run before {@see \MacroLLM\Exception\HandoffLoopException}.
     */
    public function __construct(
        public readonly ?string $provider = null,
        public readonly ?string $systemPrompt = null,
        public readonly array $tools = [],
        public readonly array $skillNames = [],
        public readonly string $skillSeparator = "\n\n",
        public readonly int $maxIterations = 10,
        public readonly ConversationMemoryInterface $memory = new NullMemory(),
        public readonly ?Closure $onStep = null,
        public readonly ?ResponseFormat $responseFormat = null,
        public readonly ?Closure $approveToolCalls = null,
        public readonly ?GenerationOptions $options = null,
        public readonly ?ContextWindow $contextWindow = null,
        public readonly array $inputGuardrails = [],
        public readonly array $outputGuardrails = [],
        public readonly array $handoffs = [],
        public readonly int $maxHandoffDepth = 5,
    ) {
        self::assertGuardrails($inputGuardrails, 'inputGuardrails');
        self::assertGuardrails($outputGuardrails, 'outputGuardrails');
        self::assertHandoffs($handoffs, $tools);
    }

    /** @param mixed[] $guardrails */
    private static function assertGuardrails(array $guardrails, string $paramName): void
    {
        foreach ($guardrails as $guardrail) {
            if (!$guardrail instanceof GuardrailInterface) {
                throw new \InvalidArgumentException(
                    sprintf('%s must contain only GuardrailInterface instances.', $paramName),
                );
            }
        }
    }

    /**
     * @param mixed[] $handoffs
     * @param ToolDefinition[] $tools
     */
    private static function assertHandoffs(array $handoffs, array $tools): void
    {
        $toolNames = array_map(static fn (ToolDefinition $t) => $t->name, $tools);
        $seen = [];

        foreach ($handoffs as $handoff) {
            if (!$handoff instanceof Handoff) {
                throw new \InvalidArgumentException('handoffs must contain only Handoff instances.');
            }

            if (isset($seen[$handoff->name])) {
                throw new \InvalidArgumentException(sprintf('Duplicate handoff name "%s".', $handoff->name));
            }
            $seen[$handoff->name] = true;

            if (in_array($handoff->toolName(), $toolNames, true)) {
                throw new \InvalidArgumentException(
                    sprintf('Handoff "%s" collides with tool "%s".', $handoff->name, $handoff->toolName()),
                );
            }
        }
    }
}
