<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Message;

use MacroLLM\Message\Usage;
use MacroLLM\Tests\TestCase;

/** S5/T5 — Usage::$reported / Usage::$breakdownReported distinguish "0 tokens" from "not informed". */
final class UsageReportedFlagsTest extends TestCase
{
    public function test_defaults_are_true_so_every_existing_construction_keeps_meaning_reported(): void
    {
        $usage = new Usage(10, 5, 15);

        $this->assertTrue($usage->reported);
        $this->assertTrue($usage->breakdownReported);
    }

    public function test_flags_can_be_set_false_explicitly(): void
    {
        $usage = new Usage(reported: false, breakdownReported: false);

        $this->assertFalse($usage->reported);
        $this->assertFalse($usage->breakdownReported);
        $this->assertSame(0, $usage->promptTokens);
        $this->assertSame(0, $usage->completionTokens);
    }
}
