<?php

namespace App\Domain\Llm;

/** Capacidades declaradas de um modelo (config ane.llm.models). Não presumir que todos aceitam os mesmos parâmetros. */
final readonly class ModelCapabilities
{
    public function __construct(
        public bool $structuredOutput,
        public bool $vision,
        public bool $reasoningEffort,
        public bool $temperature,
        public bool $promptCacheKey,
    ) {}

    public static function for(string $model): self
    {
        // Nomes de modelo têm pontos (gpt-6.1-terra): ler o mapa inteiro, nunca config("…models.$model").
        /** @var array<string, array<string, bool>> $models */
        $models = config('ane.llm.models');
        $caps = $models[$model] ?? $models['default'];

        return new self(
            (bool) ($caps['structured_output'] ?? false),
            (bool) ($caps['vision'] ?? false),
            (bool) ($caps['reasoning_effort'] ?? false),
            (bool) ($caps['temperature'] ?? false),
            (bool) ($caps['prompt_cache_key'] ?? false),
        );
    }
}
