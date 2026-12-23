<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\Config;
use MacroLLM\Message\TranslationRequest;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Registry\ProviderRegistry;
use MacroLLM\Registry\SkillRegistry;
use MacroLLM\Registry\ToolRegistry;
use MacroLLM\MacroLLM;
use MacroLLM\Tests\TestCase;

final class MacroLLMTranslateTest extends TestCase
{
    public function test_translate_routes_to_ollama(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"text":"Bonjour"}')]));
        $stack->push(Middleware::history($history));

        $config = Config::fromArray([
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['default_model' => 'lfm3-omni:latest', 'base_url' => 'http://ollama.test/v1']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OllamaProvider($config->provider('ollama'), httpHandlerFactory: fn () => $stack));
        $tools = new ToolRegistry();
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools));

        $path = tempnam(sys_get_temp_dir(), 'macro-llm-translate-');
        file_put_contents($path, 'AUDIO');

        try {
            $response = $llm->translate(new TranslationRequest($path, toLanguage: 'fr'), provider: 'ollama');
        } finally {
            unlink($path);
        }

        $this->assertSame('Bonjour', $response->text);
        $this->assertCount(1, $history);
    }

    public function test_translate_throws_for_unsupported_provider(): void
    {
        $config = Config::fromArray([
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => 'sk-test']],
        ]);
        $providers = new ProviderRegistry();
        $providers->register(new OpenAIProvider($config->provider('openai')));
        $tools = new ToolRegistry();
        $llm = new MacroLLM($config, $providers, $tools, new SkillRegistry($tools));

        $path = tempnam(sys_get_temp_dir(), 'macro-llm-translate-');
        file_put_contents($path, 'AUDIO');

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage("Provider 'openai' does not support translation. Use a provider that implements TranslationProviderInterface.");
            $llm->translate(new TranslationRequest($path), provider: 'openai');
        } finally {
            unlink($path);
        }
    }
}
