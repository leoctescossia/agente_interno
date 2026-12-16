<?php

namespace App\Domain\Response;

use App\Domain\Support\Parameters\ParameterSnapshot;

/** O que o validador precisa saber sobre o turno. */
final readonly class ValidationContext
{
    /**
     * @param  list<string>  $knownValues  dados desta conversa (valores do estado e falas do cliente)
     * @param  list<string>  $prompts  conteúdo dos prompts usados no turno (detecção de vazamento)
     * @param  list<array{type: string, pattern: string}>  $rules  regras do tenant
     */
    public function __construct(
        public ParameterSnapshot $params,
        public bool $mayRequestMedia,
        public array $knownValues,
        public array $prompts,
        public array $rules,
        public bool $mayDenyBeingAi = false,
    ) {}
}
