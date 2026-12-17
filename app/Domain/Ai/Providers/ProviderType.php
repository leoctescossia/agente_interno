<?php

namespace App\Domain\Ai\Providers;

/** Tipos de conexão (docs/AGENTES.md §8). */
enum ProviderType: string
{
    case OpenAi = 'openai';
    case Anthropic = 'anthropic';
    case OpenRouter = 'openrouter';
    /** Qualquer serviço com API compatível com a da OpenAI (OpenCode, Ollama, LM Studio, vLLM...). */
    case OpenAiCompatible = 'openai_compatible';

    public function label(): string
    {
        return match ($this) {
            self::OpenAi => 'OpenAI',
            self::Anthropic => 'Anthropic',
            self::OpenRouter => 'OpenRouter',
            self::OpenAiCompatible => 'Compatível com OpenAI',
        };
    }

    public function defaultBaseUrl(): ?string
    {
        return match ($this) {
            self::OpenAi => 'https://api.openai.com/v1',
            self::Anthropic => null, // o SDK usa o endereço oficial
            self::OpenRouter => 'https://openrouter.ai/api/v1',
            self::OpenAiCompatible => null,
        };
    }

    public function requiresBaseUrl(): bool
    {
        return $this === self::OpenAiCompatible;
    }

    /** Serviços locais (Ollama, LM Studio) costumam funcionar sem chave. */
    /** Variável do .env com a chave do servidor para este tipo, se houver (config ane.provider_keys). */
    public function serverKeyEnv(): ?string
    {
        return match ($this) {
            self::OpenAi => 'OPENAI_API_KEY',
            self::Anthropic => 'ANTHROPIC_API_KEY',
            self::OpenRouter => 'OPENROUTER_API_KEY',
            default => null,
        };
    }

    /** Chave do servidor para este tipo (vazia = não configurada). */
    public function serverKey(): ?string
    {
        $key = config('ane.provider_keys.'.$this->value);

        return is_string($key) && $key !== '' ? $key : null;
    }

    public function requiresApiKey(): bool
    {
        return $this !== self::OpenAiCompatible;
    }
}
