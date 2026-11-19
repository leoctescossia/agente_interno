<?php

namespace App\Domain\Panel;

use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnContext;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\DryRunTurnJob;
use App\Models\User;
use InvalidArgumentException;
use Throwable;

/**
 * Dry-run (§15): reexecuta um turno já confirmado com as mesmas mensagens, contra o estado ATUAL
 * da conversa e a versão de fluxo escolhida (prompts e parâmetros atuais). O histórico e a mídia
 * são os que o turno original viu.
 *
 * O resultado vai para um turno próprio (`dry_run = true`, status final `discarded`): o orquestrador
 * e os sweepers o ignoram, nada é gravado no estado e nada é entregue. As chamadas ao modelo são reais
 * e ficam em llm_calls ligadas ao turno de dry-run.
 */
final class DryRunner
{
    public function __construct(
        private readonly TurnHandler $handler,
        private readonly TenantContext $tenants,
        private readonly AuditLogger $audit,
    ) {}

    public function start(Turn $original, FlowVersion $version, User $user): Turn
    {
        if ($original->dry_run || $original->status !== TurnStatus::Committed) {
            throw new InvalidArgumentException('Só turnos confirmados podem ser reexecutados em dry-run.');
        }

        $dry = Turn::create([
            'conversation_id' => $original->conversation_id,
            'status' => TurnStatus::Discarded,
            'input_from_seq' => $original->input_from_seq,
            'input_to_seq' => $original->input_to_seq,
            'first_message_at' => $original->first_message_at,
            'last_message_at' => $original->last_message_at,
            'debounce_deadline' => $original->debounce_deadline,
            'flow_version_id' => $version->id,
            'shadow' => true,
            'dry_run' => true,
            'dry_run_of' => $original->id,
            'dry_run_by' => AuditLogger::actor($user),
            'started_at' => now(),
        ]);

        $this->audit->log(AuditLogger::DRY_RUN, $original, null, ['dry_run_turn' => $dry->id, 'flow_version' => $version->label()], null, $user);

        DryRunTurnJob::dispatch($dry->tenant_id, $dry->id);

        return $dry;
    }

    /** Executa o dry-run (no job). Nunca grava estado, mensagens nem entregas. */
    public function run(string $dryTurnId): void
    {
        $dry = Turn::query()->with('conversation')->find($dryTurnId);
        if ($dry === null || ! $dry->dry_run || $dry->dry_run_of === null || $dry->finished_at !== null) {
            return;
        }

        $messages = Message::query()->where('turn_id', $dry->dry_run_of)
            ->where('direction', Message::DIRECTION_IN)->orderBy('seq')->get();

        // A conversa vai "fixada" na versão escolhida só em memória: a cópia nunca é salva.
        $conversation = clone $dry->conversation;
        $conversation->flow_version_id = $dry->flow_version_id;

        $started = hrtime(true);
        try {
            $result = $this->handler->handle(new TurnContext($this->tenants->tenant(), $conversation, $dry, $messages));
            $dry->decision = [...$result->toArray(), ...($result->audit['decision'] ?? [])];
            $dry->interpretation = $result->audit['interpretation'] ?? null;
            $dry->parameters_snapshot = $result->audit['parameters'] ?? null;
        } catch (Throwable $e) {
            $dry->error = mb_substr($e::class.': '.$e->getMessage(), 0, 2000);
        }

        $dry->latency_ms = (int) ((hrtime(true) - $started) / 1_000_000);
        $dry->cost_micros = (int) LlmCall::query()->where('turn_id', $dry->id)->sum('cost_micros');
        $dry->finished_at = now();
        $dry->save();
    }
}
