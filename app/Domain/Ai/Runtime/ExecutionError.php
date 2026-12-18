<?php

namespace App\Domain\Ai\Runtime;

use RuntimeException;

/** Falha num nó ou proteção estourada. Segue pela saída `erro` do nó, se houver. */
final class ExecutionError extends RuntimeException
{
    public const AGENT_FAILED = 'agente_falhou';

    public const INVALID_OUTPUT = 'saida_invalida';

    public const MAX_STEPS = 'limite_passos';

    public const MAX_TRANSFERS = 'limite_transferencias';

    public const MAX_COST = 'limite_custo';

    public const MAX_TIME = 'limite_tempo';

    public const CYCLE = 'ciclo';

    public const VALIDATION = 'validacao_saida';

    public const CONFIG = 'configuracao';

    /** Parada pedida no painel (botão parar da conversa de teste). */
    public const CANCELLED = 'parada';

    public function __construct(public readonly string $reason, string $message, public readonly ?string $nodeId = null)
    {
        parent::__construct($message);
    }

    /** Proteções globais do turno: não adianta seguir por outra saída. */
    public function isGuard(): bool
    {
        return in_array($this->reason, [self::MAX_STEPS, self::MAX_COST, self::MAX_TIME, self::CANCELLED], true);
    }
}
