<?php

declare(strict_types=1);

namespace MacroLLM\Observability;

/** The kind of event an {@see ObserverInterface} is notified of. */
enum ObservationType: string
{
    /** An HTTP call is about to be attempted. */
    case Request = 'request';

    /** An HTTP call finished and produced a response. */
    case Response = 'response';

    /** The agent executed a tool call. */
    case ToolCall = 'tool_call';

    /** A call failed terminally (no further retry or failover). */
    case Error = 'error';

    /** A single HTTP attempt failed and will be retried. */
    case Retry = 'retry';

    /** The provider chain hopped from one provider to another. */
    case Failover = 'failover';
}
