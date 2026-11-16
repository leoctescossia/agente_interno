<?php

namespace App\Domain\Response;

use App\Domain\Flow\ParameterSnapshot;

/** O que o validador precisa saber sobre o turno. */
final readonly class ValidationContext
{
    /**
     * @param  list<string>  $mediaAllowed  tipos de mídia que a etapa permite pedir
     * @param  list<string>  $knownValues  dados desta conversa (valores do estado e falas do cliente)
     * @param  list<string>  $prompts  conteúdo dos prompts ativos (detecção de vazamento)
     * @param  list<array{type: string, pattern: string}>  $rules  regras do tenant
     */
    public function __construct(
        public ParameterSnapshot $params,
        public array $mediaAllowed,
        public array $knownValues,
        public array $prompts,
        public array $rules,
        public bool $mayDenyBeingAi = false,
    ) {}
}
