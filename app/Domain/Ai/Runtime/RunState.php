<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Workflows\Graph;
use App\Domain\Conversation\Turn\TurnCancellation;
use App\Domain\Conversation\Turn\TurnContext;
use App\Domain\Knowledge\Tools\ToolContext;
use App\Domain\Memory\StateWorkspace;
use App\Domain\Support\Parameters\ParameterSnapshot;
use Carbon\CarbonInterface;
use Closure;

/**
 * Estado de uma execução em andamento: contexto compartilhado (no StateWorkspace, persiste entre
 * turnos), rascunho da resposta, linha do tempo entre agentes e contadores das proteções.
 */
final class RunState
{
    /** @var list<string> mensagens em rascunho para o cliente */
    public array $drafts = [];

    /** @var list<string|null> agente dono de cada mensagem do rascunho */
    public array $draftOwners = [];

    public ?string $draftedBy = null;

    /** A resposta é a mensagem padrão de impedimento documental (D-139: a supervisão não a reescreve). */
    public bool $impediment = false;

    /** O fluxo passou pelo nó Bitrix24: o envio é registrado no commit do turno (D-170). */
    public bool $exportToBitrix = false;

    /** Limite da memória dos agentes (D-171) e se ele deixou mensagens de fora. */
    public ?CarbonInterface $memorySince = null;

    public bool $forgotMessages = false;

    public int $steps = 0;

    public int $transfers = 0;

    public int $costMicros = 0;

    /** @var list<string> passagens de vez feitas neste turno (`origem>destino`) */
    public array $transferPairs = [];

    /** @var list<array{de: string, tipo: string, texto: string, para?: string}> o "chat entre agentes" deste turno */
    public array $timeline = [];

    /** @var list<array{id: string, texto: string}> trechos da base trazidos pelo nó Base de conhecimento */
    public array $knowledge = [];

    /** @var list<string> situação dos arquivos com senha (D-160) */
    public array $fileNotes = [];

    /** Chave do atendente que a distribuição deu a esta conversa (null = não se aplica). */
    public ?string $assignedKey = null;

    /** @var list<string> atendentes da equipe do webhook: só um deles, como agente de entrada do fluxo, é trocado pelo escolhido */
    public array $distributionPool = [];

    /** O atendente de entrada já foi definido neste turno (retomado, trocado pelo da distribuição ou deixado como está). */
    public bool $entryDone = false;

    public ?string $lastAction = null;

    public bool $finished = false;

    /** @var array{node: string, reason: string, message: string}|null erro que levou à saída `erro` */
    public ?array $error = null;

    /** @var list<string> prompts usados no turno (detecção de vazamento pelo validador) */
    public array $prompts = [];

    /** Agente de follow-up que assumiu esta conversa (fora do fluxo) e o nó que ele ocupou neste turno. */
    public ?LoadedAgent $followUp = null;

    public ?string $followUpNode = null;

    /** @var Closure(LoadedAgent, string, string): string|null consulta a outro agente (do GraphRunner) */
    public ?Closure $consult = null;

    private float $startedAt;

    /**
     * @param  array<string, LoadedAgent>  $agents  por id do agente
     * @param  list<array<string, mixed>>  $media  resumo das análises de mídia do turno (sem os valores lidos)
     * @param  list<array<string, mixed>>  $mediaDetails  análises completas (com valores; só o backend usa)
     * @param  list<array{papel: string, texto: string, seq: int|null, em: string}>  $history
     */
    public function __construct(
        public readonly TurnContext $turn,
        public readonly Graph $graph,
        public readonly ParameterSnapshot $params,
        public readonly StateWorkspace $ws,
        public readonly ExecutionRecorder $recorder,
        public readonly ToolContext $tools,
        public readonly array $agents,
        public readonly array $media,
        public readonly array $mediaDetails,
        public readonly array $history,
        public readonly string $clientText,
    ) {
        $this->startedAt = microtime(true);
    }

    public function agentByKey(string $key): ?LoadedAgent
    {
        foreach ($this->agents as $agent) {
            if ($agent->key() === $key) {
                return $agent;
            }
        }

        return null;
    }

    public function agentAt(string $nodeId): ?LoadedAgent
    {
        foreach ($this->agents as $agent) {
            if ($agent->nodeId === $nodeId) {
                return $agent;
            }
        }

        return null;
    }

    /** @return list<LoadedAgent> */
    public function linkedAgents(LoadedAgent $agent, string $type): array
    {
        return array_values(array_filter(array_map(fn (string $node) => $this->agentAt($node), $this->graph->linked($agent->nodeId, $type))));
    }

    public function addCost(?int $micros): void
    {
        $this->costMicros += (int) $micros;
    }

    /** @throws ExecutionError */
    public function checkGuards(?string $nodeId): void
    {
        if (TurnCancellation::requested($this->turn->turn->id)) {
            throw new ExecutionError(ExecutionError::CANCELLED, 'Parada pedida no painel.', $nodeId);
        }
        // Em tratamento de erro (saída `erro`), a contingência ganha uma folga para resolver o turno.
        $grace = $this->error !== null;
        if ($this->steps >= (int) $this->params->get('execucao.max_passos') + ($grace ? 2 : 0)) {
            throw new ExecutionError(ExecutionError::MAX_STEPS, 'Limite de passos por turno atingido.', $nodeId);
        }
        $maxCost = (int) $this->params->get('execucao.max_custo_micros');
        if ($maxCost > 0 && $this->costMicros >= ($grace ? (int) ($maxCost * 1.5) : $maxCost)) {
            throw new ExecutionError(ExecutionError::MAX_COST, 'Limite de custo por turno atingido.', $nodeId);
        }
        if (microtime(true) - $this->startedAt >= (int) $this->params->get('execucao.max_segundos')) {
            throw new ExecutionError(ExecutionError::MAX_TIME, 'Tempo máximo do turno atingido.', $nodeId);
        }
    }

    // Contexto compartilhado (persistido no estado da conversa, core.*)

    public function etapa(): ?string
    {
        $etapa = $this->ws->core('etapa');

        return is_string($etapa) ? $etapa : null;
    }

    public function responsible(): ?string
    {
        $key = $this->ws->core('agente_responsavel');

        return is_string($key) ? $key : null;
    }

    /** @return list<array{agente: string, texto: string, em: string}> */
    public function notes(): array
    {
        return array_values((array) $this->ws->core('notas', []));
    }

    public function addNote(string $agentKey, string $text): void
    {
        if (trim($text) === '') {
            return;
        }
        $notes = [...$this->notes(), ['agente' => $agentKey, 'texto' => mb_substr(trim($text), 0, 1000), 'em' => now()->toIso8601String()]];
        $this->ws->setCore('notas', array_slice($notes, -20), $agentKey, 'nota_do_agente');
    }

    /** @return array<string, mixed> valores atuais dos dados do cliente */
    public function dataValues(): array
    {
        $values = [];
        foreach ($this->graph->fields() as $field) {
            $value = $this->ws->field($field['key']);
            if ($value !== null) {
                $values[$field['key']] = $value->valor;
            }
        }

        return $values;
    }
}
