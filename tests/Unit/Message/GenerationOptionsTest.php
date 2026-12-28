<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Message;

use MacroLLM\Exception\InvalidGenerationOptionsException;
use MacroLLM\Message\GenerationOptions;
use MacroLLM\Tests\TestCase;

final class GenerationOptionsTest extends TestCase
{
    public function test_valid_values_construct_without_error(): void
    {
        $options = new GenerationOptions(temperature: 0.0, maxTokens: 1, topP: 1.0, stop: ['a', 'b', 'c', 'd'], seed: -5);
        $this->assertSame(0.0, $options->temperature);
        $this->assertSame(1, $options->maxTokens);
        $this->assertSame(1.0, $options->topP);
        $this->assertSame(['a', 'b', 'c', 'd'], $options->stop);
        $this->assertSame(-5, $options->seed);
    }

    public function test_no_options_defaults_to_all_null_and_empty_stop(): void
    {
        $options = new GenerationOptions();
        $this->assertNull($options->temperature);
        $this->assertNull($options->maxTokens);
        $this->assertNull($options->topP);
        $this->assertSame([], $options->stop);
        $this->assertNull($options->seed);
    }

    public function test_temperature_below_zero_rejected(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);
        $this->expectExceptionMessage('temperature must be between 0 and 2, got -0.1.');
        new GenerationOptions(temperature: -0.1);
    }

    public function test_temperature_zero_accepted(): void
    {
        $this->assertSame(0.0, (new GenerationOptions(temperature: 0.0))->temperature);
    }

    public function test_temperature_two_accepted(): void
    {
        $this->assertSame(2.0, (new GenerationOptions(temperature: 2.0))->temperature);
    }

    public function test_temperature_above_two_rejected(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);
        $this->expectExceptionMessage('temperature must be between 0 and 2, got 2.1.');
        new GenerationOptions(temperature: 2.1);
    }

    public function test_topP_zero_rejected(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);
        $this->expectExceptionMessage('topP must be greater than 0 and at most 1, got 0.');
        new GenerationOptions(topP: 0.0);
    }

    public function test_topP_one_accepted(): void
    {
        $this->assertSame(1.0, (new GenerationOptions(topP: 1.0))->topP);
    }

    public function test_topP_above_one_rejected(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);
        $this->expectExceptionMessage('topP must be greater than 0 and at most 1, got 1.1.');
        new GenerationOptions(topP: 1.1);
    }

    public function test_maxTokens_zero_rejected(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);
        $this->expectExceptionMessage('maxTokens must be at least 1, got 0.');
        new GenerationOptions(maxTokens: 0);
    }

    public function test_maxTokens_one_accepted(): void
    {
        $this->assertSame(1, (new GenerationOptions(maxTokens: 1))->maxTokens);
    }

    public function test_stop_four_entries_accepted(): void
    {
        $options = new GenerationOptions(stop: ['a', 'b', 'c', 'd']);
        $this->assertSame(['a', 'b', 'c', 'd'], $options->stop);
    }

    public function test_stop_five_entries_rejected(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);
        $this->expectExceptionMessage("stop accepts at most 4 entries (OpenAI's limit), got 5.");
        new GenerationOptions(stop: ['a', 'b', 'c', 'd', 'e']);
    }

    public function test_stop_empty_string_entry_rejected(): void
    {
        $this->expectException(InvalidGenerationOptionsException::class);
        $this->expectExceptionMessage('stop entries must be non-empty strings.');
        new GenerationOptions(stop: ['']);
    }

    /**
     * Dropping the tool choice for later agent turns must keep every other option. It was rebuilt field by field,
     * so each option added later (prompt cache, web search) was silently lost from the second turn on.
     */
    public function test_without_tool_choice_keeps_every_other_option(): void
    {
        $ctor = (new \ReflectionClass(\MacroLLM\Message\GenerationOptions::class))->getConstructor();
        $names = array_map(fn (\ReflectionParameter $p) => $p->getName(), $ctor->getParameters());

        $options = new \MacroLLM\Message\GenerationOptions(
            temperature: 0.3, maxTokens: 50, topP: 0.9, stop: ['x'], seed: 7,
            toolChoice: \MacroLLM\Message\ToolChoice::required(), parallelToolCalls: false,
            webSearch: new \MacroLLM\Message\WebSearch(maxUses: 2),
        );
        $without = $options->withoutToolChoice();

        $this->assertNull($without->toolChoice);
        foreach ($names as $name) {
            if ($name !== 'toolChoice') {
                $this->assertEquals($options->{$name}, $without->{$name}, "option {$name} must survive");
            }
        }
    }
}
