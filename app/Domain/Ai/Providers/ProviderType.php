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
    /**
     * Claude Code CLI local com o login do plano do usuário (claude.ai). Só para uso pessoal em
     * desenvolvimento: desligado por padrão (ANE_CLAUDE_CODE_ENABLED); em produção só para teste, com
     * ANE_CLAUDE_CODE_ALLOW_PRODUCTION.
     */
    case ClaudeCode = 'claude_code';

    public function label(): string
    {
        return match ($this) {
            self::OpenAi => 'OpenAI',
            self::Anthropic => 'Anthropic',
            self::OpenRouter => 'OpenRouter',
            self::OpenAiCompatible => 'Compatível com OpenAI',
            self::ClaudeCode => 'Claude Code (plano pessoal)',
        };
    }

    public function defaultBaseUrl(): ?string
    {
        return match ($this) {
            self::OpenAi => 'https://api.openai.com/v1',
            self::Anthropic => null, // o SDK usa o endereço oficial
            self::OpenRouter => 'https://openrouter.ai/api/v1',
            self::OpenAiCompatible, self::ClaudeCode => null,
        };
    }

    public function requiresBaseUrl(): bool
    {
        return $this === self::OpenAiCompatible;
    }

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

    /** Serviços locais (Ollama, LM Studio) costumam funcionar sem chave; o Claude Code usa o login do plano. */
    public function requiresApiKey(): bool
    {
        return $this !== self::OpenAiCompatible && $this !== self::ClaudeCode;
    }

    /** Usa um programa local (sem endereço nem chave). */
    public function isLocalCli(): bool
    {
        return $this === self::ClaudeCode;
    }

    /** Disponível neste servidor (o Claude Code só quando ligado por variável; ver claudeCodeAllowed). */
    public function isAvailable(): bool
    {
        return $this !== self::ClaudeCode || self::claudeCodeAllowed();
    }

    public static function claudeCodeAllowed(): bool
    {
        return (bool) config('ane.claude_code.enabled') && (! app()->isProduction() || (bool) config('ane.claude_code.allow_production'));
    }

    /** Em produção não há login interativo no container: a conexão precisa de um token do plano. */
    public function requiresPlanToken(): bool
    {
        return $this === self::ClaudeCode && app()->isProduction() && blank(config('ane.claude_code.oauth_token'));
    }
}
