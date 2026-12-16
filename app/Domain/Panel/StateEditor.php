<?php

namespace App\Domain\Panel;

use App\Domain\Ai\Workflows\Graph;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Memory\FieldValidator;
use App\Domain\Memory\FieldValue;
use App\Domain\Memory\Fonte;
use App\Domain\Memory\StateChange;
use App\Domain\Memory\StateRepository;
use App\Domain\Memory\StateWorkspace;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Edição manual do estado pelo painel (§15): motivo obrigatório, validação pelo schema do fluxo,
 * state_events com origem `painel` e auditoria. Grava com optimistic locking: um turno em execução
 * que leu o estado antigo detecta o conflito no commit e reprocessa com o estado novo.
 */
final class StateEditor
{
    public function __construct(
        private readonly StateRepository $states,
        private readonly FieldValidator $validator,
        private readonly AuditLogger $audit,
        private readonly WorkflowRepository $workflows,
    ) {}

    /** Grafo que atendeu o último turno da conversa (ou o do fluxo ativo). */
    public function graphFor(Conversation $conversation): ?Graph
    {
        $versionId = Turn::query()->where('conversation_id', $conversation->id)->whereNotNull('workflow_version_id')
            ->where('dry_run', false)->orderByDesc('created_at')->value('workflow_version_id');
        $version = is_string($versionId) ? WorkflowVersion::query()->find($versionId) : $this->workflows->activeVersion();

        return $version?->toGraph();
    }

    /** @throws InvalidArgumentException valor inválido, campo ou etapa inexistente, ou conflito */
    public function setField(Conversation $conversation, string $campo, mixed $raw, Fonte $fonte, string $reason, User $user): void
    {
        $graph = $this->graphFor($conversation) ?? throw new InvalidArgumentException('Nenhum fluxo publicado.');
        if ($graph->field($campo) === null) {
            throw new InvalidArgumentException("Campo `$campo` não existe no fluxo.");
        }
        $definition = $graph->fieldDefinition($campo);

        $result = $this->validator->validate($definition, self::coerce($definition, $raw));
        if (! $result['ok']) {
            throw new InvalidArgumentException("Valor inválido para `$campo`: {$result['error']}.");
        }

        $this->mutate($conversation, $reason, $user, function (StateWorkspace $ws) use ($campo, $result, $fonte, $reason) {
            $ws->setField($campo, new FieldValue($result['value'], $fonte, 1.0, now()->toIso8601String()), 'painel', $reason);
        });
    }

    public function removeField(Conversation $conversation, string $campo, string $reason, User $user): void
    {
        $this->mutate($conversation, $reason, $user, function (StateWorkspace $ws) use ($campo, $reason) {
            if ($ws->field($campo) === null) {
                throw new InvalidArgumentException("Campo `$campo` não está preenchido.");
            }
            $ws->removeField($campo, 'painel', $reason);
        });
    }

    /** Move a conversa para outra etapa (os agentes seguem a partir dela). */
    public function setStep(Conversation $conversation, string $etapa, string $reason, User $user): void
    {
        $graph = $this->graphFor($conversation) ?? throw new InvalidArgumentException('Nenhum fluxo publicado.');
        if ($graph->stage($etapa) === null) {
            throw new InvalidArgumentException("Etapa `$etapa` não existe no fluxo.");
        }

        $this->mutate($conversation, $reason, $user, function (StateWorkspace $ws) use ($etapa, $reason) {
            $ws->setCore('etapa', $etapa, 'painel', $reason);
            $ws->setCore('motivo_etapa', 'definida no painel: '.$reason, 'painel', $reason);
        });
    }

    /**
     * @param  Closure(StateWorkspace): void  $change
     */
    private function mutate(Conversation $conversation, string $reason, User $user, Closure $change): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Motivo obrigatório.');
        }

        DB::transaction(function () use ($conversation, $reason, $user, $change) {
            $conversation = $conversation->lockForUpdateFresh();
            $before = $this->states->load($conversation);
            $ws = new StateWorkspace($before);
            $change($ws);

            $mutations = $ws->mutations();
            if ($mutations === []) {
                return; // nada mudou
            }

            $actor = AuditLogger::actor($user);
            if (! $this->states->apply($conversation, new StateChange($ws->state(), $mutations, $before->version, $before->flowVersionId), null, $actor)) {
                throw new InvalidArgumentException('O estado mudou enquanto você editava. Recarregue e tente de novo.');
            }

            $this->audit->log(
                AuditLogger::EDIT_STATE,
                $conversation,
                array_map(fn ($m) => [$m->path => $m->before], $mutations),
                array_map(fn ($m) => [$m->path => $m->after], $mutations),
                $reason,
                $user,
            );
        });
    }

    /**
     * O formulário manda texto: converte para o tipo declarado antes de validar.
     *
     * @param  array<string, mixed>  $definition
     */
    private static function coerce(array $definition, mixed $raw): mixed
    {
        if (! is_string($raw)) {
            return $raw;
        }
        $raw = trim($raw);

        return match ($definition['type'] ?? 'string') {
            'boolean' => match (mb_strtolower($raw)) {
                'true', 'sim', '1' => true,
                'false', 'não', 'nao', '0' => false,
                default => $raw,
            },
            'integer', 'number' => str_replace(',', '.', $raw),
            default => $raw,
        };
    }
}
