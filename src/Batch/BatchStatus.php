<?php

declare(strict_types=1);

namespace MacroLLM\Batch;

/**
 * Normalized batch status across Anthropic (`in_progress`/`canceling`/`ended`) and OpenAI
 * (`validating`/`failed`/`in_progress`/`finalizing`/`completed`/`expired`/`cancelling`/`cancelled`),
 * per L5. The provider's own raw string is kept separately on {@see BatchJob::$rawStatus}.
 */
enum BatchStatus: string
{
    case Validating = 'validating';
    case InProgress = 'in_progress';
    case Finalizing = 'finalizing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Expired = 'expired';
    case Canceling = 'canceling';
    case Cancelled = 'cancelled';

    public static function fromAnthropic(string $raw): self
    {
        return match ($raw) {
            'in_progress' => self::InProgress,
            'canceling' => self::Canceling,
            'ended' => self::Completed,
            default => self::Failed,
        };
    }

    public static function fromOpenAI(string $raw): self
    {
        return match ($raw) {
            'validating' => self::Validating,
            'in_progress' => self::InProgress,
            'finalizing' => self::Finalizing,
            'completed' => self::Completed,
            'expired' => self::Expired,
            'cancelling' => self::Canceling,
            'cancelled' => self::Cancelled,
            default => self::Failed,
        };
    }
}
