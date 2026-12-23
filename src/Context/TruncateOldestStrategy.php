<?php

declare(strict_types=1);

namespace MacroLLM\Context;

use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\Role;

/**
 * Default strategy: drops the oldest non-protected messages first, in "units" so that an assistant
 * tool_calls message and the tool results answering it are always dropped or kept together. System
 * messages and the most recent user message are never dropped, and relative order is preserved.
 */
final class TruncateOldestStrategy implements ContextStrategyInterface
{
    public function fit(array $messages, int $budget, TokenCounterInterface $counter): array
    {
        if ($counter->count($messages) <= $budget) {
            return $messages;
        }

        $units = $this->buildUnits($messages);
        $lastUserIndex = $this->lastUserMessageIndex($messages);

        $kept = [];
        $droppableUnits = [];
        foreach ($units as $unitIndex => $unit) {
            $kept[$unitIndex] = true;
            if (!$this->isProtected($unit, $messages, $lastUserIndex)) {
                $droppableUnits[] = $unitIndex;
            }
        }

        foreach ($droppableUnits as $unitIndex) {
            $kept[$unitIndex] = false;
            $current = $this->flatten($units, $kept, $messages);
            if ($counter->count($current) <= $budget) {
                return $current;
            }
        }

        return $this->flatten($units, $kept, $messages);
    }

    /** @param InternalMessage[] $messages @return list<list<int>> list of units, each a list of original indices */
    private function buildUnits(array $messages): array
    {
        $units = [];
        $i = 0;
        $n = count($messages);

        while ($i < $n) {
            $message = $messages[$i];

            if ($message->role === Role::Assistant && $message->toolCalls !== []) {
                $group = [$i];
                $j = $i + 1;
                while ($j < $n && $messages[$j]->role === Role::Tool) {
                    $group[] = $j;
                    $j++;
                }
                $units[] = $group;
                $i = $j;
            } else {
                $units[] = [$i];
                $i++;
            }
        }

        return $units;
    }

    /** @param InternalMessage[] $messages */
    private function lastUserMessageIndex(array $messages): ?int
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i]->role === Role::User) {
                return $i;
            }
        }

        return null;
    }

    /** @param list<int> $unit @param InternalMessage[] $messages */
    private function isProtected(array $unit, array $messages, ?int $lastUserIndex): bool
    {
        foreach ($unit as $index) {
            if ($messages[$index]->role === Role::System || $index === $lastUserIndex) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<list<int>> $units
     * @param array<int, bool> $kept
     * @param InternalMessage[] $messages
     * @return InternalMessage[]
     */
    private function flatten(array $units, array $kept, array $messages): array
    {
        $result = [];
        foreach ($units as $unitIndex => $unit) {
            if (!$kept[$unitIndex]) {
                continue;
            }
            foreach ($unit as $index) {
                $result[] = $messages[$index];
            }
        }

        return $result;
    }
}
