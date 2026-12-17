<?php

namespace App\Domain\Ai\Providers;

use App\Domain\Ai\Providers\Contracts\ChatDriver;
use App\Domain\Ai\Providers\Drivers\AnthropicDriver;
use App\Domain\Ai\Providers\Drivers\ClaudeCodeDriver;
use App\Domain\Ai\Providers\Drivers\OpenAiCompatibleDriver;
use App\Domain\Ai\Providers\Drivers\OpenAiDriver;
use Illuminate\Contracts\Container\Container;

/** Tipo de conexão → implementação. Os testes trocam um tipo por um driver falso com `fake()`. */
final class DriverRegistry
{
    /** @var array<string, ChatDriver> */
    private array $overrides = [];

    public function __construct(private readonly Container $container) {}

    public function for(ProviderType $type): ChatDriver
    {
        return $this->overrides[$type->value] ?? $this->container->make(match ($type) {
            ProviderType::OpenAi => OpenAiDriver::class,
            ProviderType::Anthropic => AnthropicDriver::class,
            ProviderType::OpenRouter, ProviderType::OpenAiCompatible => OpenAiCompatibleDriver::class,
            ProviderType::ClaudeCode => ClaudeCodeDriver::class,
        });
    }

    public function fake(ProviderType $type, ChatDriver $driver): void
    {
        $this->overrides[$type->value] = $driver;
    }
}
