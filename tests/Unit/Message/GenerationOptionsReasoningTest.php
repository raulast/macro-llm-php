<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Message;

use MacroLLM\Exception\InvalidGenerationOptionsException;
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class GenerationOptionsReasoningTest extends TestCase
{
    public function test_defaults_to_null(): void
    {
        $options = new GenerationOptions();
        $this->assertNull($options->reasoningEffort);
        $this->assertNull($options->includeReasoning);
    }

    #[DataProvider('validEffortsProvider')]
    public function test_valid_reasoning_effort_accepted(string $value): void
    {
        $this->assertSame($value, (new GenerationOptions(reasoningEffort: $value))->reasoningEffort);
    }

    public static function validEffortsProvider(): array
    {
        return [['none'], ['minimal'], ['low'], ['medium'], ['high'], ['xhigh'], ['max']];
    }

    public function test_invalid_reasoning_effort_rejected(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);
        $this->expectExceptionMessage(
            'reasoningEffort must be one of none|minimal|low|medium|high|xhigh|max, got "ultra".',
        );
        new GenerationOptions(reasoningEffort: 'ultra');
    }

    public function test_include_reasoning_true_accepted(): void
    {
        $this->assertTrue((new GenerationOptions(includeReasoning: true))->includeReasoning);
    }
}
