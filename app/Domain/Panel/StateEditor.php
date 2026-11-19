<?php

namespace App\Domain\Panel;

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Flow\CompiledFlow;
use App\Domain\Flow\Models\FlowVersion;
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
    ) {}

    public function flowFor(Conversation $conversation): ?CompiledFlow
    {
        $state = $this->states->load($conversation);
        $versionId = $state->flowVersionId ?? $conversation->flow_version_id;

        return $versionId !== null ? FlowVersion::query()->find($versionId)?->flow() : null;
    }

    /** @throws InvalidArgumentException valor inválido, campo ou etapa inexistente, ou conflito */
    public function setField(Conversation $conversation, string $campo, mixed $raw, Fonte $fonte, string $reason, User $user): void
    {
        $flow = $this->flowFor($conversation) ?? throw new InvalidArgumentException('Conversa sem versão de fluxo.');
        $definition = $flow->fields()[$campo] ?? throw new InvalidArgumentException("Campo `$campo` não existe no fluxo.");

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

    /** Move a conversa para outra etapa. A última pergunta é limpa: ela pertencia à etapa anterior. */
    public function setStep(Conversation $conversation, string $etapa, string $reason, User $user): void
    {
        $flow = $this->flowFor($conversation) ?? throw new InvalidArgumentException('Conversa sem versão de fluxo.');
        if (! $flow->hasStep($etapa)) {
            throw new InvalidArgumentException("Etapa `$etapa` não existe no fluxo.");
        }

        $this->mutate($conversation, $reason, $user, function (StateWorkspace $ws) use ($etapa, $reason) {
            $ws->setCore('etapa', $etapa, 'painel', $reason);
            $ws->setCore('ultima_pergunta', null, 'painel', $reason);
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
            $flowVersionId = $before->flowVersionId ?? $conversation->flow_version_id;
            if (! $this->states->apply($conversation, new StateChange($ws->state(), $mutations, $before->version, $flowVersionId), null, $actor)) {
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
