<?php

namespace App\Domain\Conversation\Turn;

use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Team\Satisfaction;
use App\Domain\Ai\Workflows\FlowImages;
use App\Domain\Bitrix\BitrixExports;
use App\Domain\Conversation\Enums\MessageStatus;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Delivery\OutboxWriter;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Media\Pdf\PasswordedFiles;
use App\Domain\Memory\StateRepository;
use App\Domain\Support\ConversationLock;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\SuperviseTurnJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Executa um turno (ARCHITECTURE §4): lock da conversa → claim → TurnHandler (sem efeitos) → commit atômico.
 *
 * Commit atômico: com a conversa travada (FOR UPDATE), verifica se chegaram mensagens novas
 * (turno aberto na conversa). Se sim, o turno é "superseded" e suas mensagens voltam para o turno
 * aberto; nada é entregue. Se não, grava respostas, ações, status e outbox na MESMA transação.
 */
final class TurnOrchestrator
{
    public function __construct(
        private readonly TurnHandler $handler,
        private readonly ConversationLock $lock,
        private readonly TurnScheduler $scheduler,
        private readonly TurnMerger $merger,
        private readonly OutboxWriter $outbox,
        private readonly BitrixExports $bitrix,
        private readonly TenantContext $tenants,
        private readonly StateRepository $states,
        private readonly FlowImages $images,
        private readonly Satisfaction $satisfaction,
        private readonly PasswordedFiles $passworded,
    ) {}

    /**
     * @param  Carbon|null  $scheduledFor  instante para o qual o job foi agendado (detecta jobs obsoletos)
     * @return int|null segundos para tentar de novo (release do job), ou null quando não há mais nada a fazer
     */
    public function run(string $turnId, ?Carbon $scheduledFor = null): ?int
    {
        $turn = Turn::query()->find($turnId);
        if ($turn === null || $turn->status->isFinal()) {
            return null;
        }

        Context::add(['turn_id' => $turn->id, 'conversation_id' => $turn->conversation_id]);

        if ($turn->status === TurnStatus::Collecting) {
            $wait = $this->secondsUntilReady($turn, $scheduledFor);
            if ($wait !== 0) {
                return $wait;
            }
            $mediaWait = $this->secondsWaitingForMedia($turn);
            if ($mediaWait > 0) {
                return $mediaWait;
            }
            // O cliente mandou a senha de um PDF fechado: abre, e o turno espera a leitura dele (D-160).
            if ($this->openPasswordedFiles($turn)) {
                return 2;
            }
        }

        $held = $this->lock->acquire('conv:'.$turn->conversation_id, $turn->id, (int) config('ane.turn.lock_ttl_s'));
        if ($held === null) {
            return (int) config('ane.turn.lock_busy_retry_s');
        }

        try {
            $context = $this->claim($turnId);
            if ($context === null) {
                return null;
            }

            try {
                $result = $this->handler->handle($context);
            } catch (Throwable $e) {
                if (! $e instanceof TurnFailed) {
                    report($e);
                }
                $this->fail($context->turn, $e);

                return null;
            }

            try {
                $this->commit($context->turn, $result);
            } catch (Throwable $e) {
                // Falha ao gravar o resultado (nada foi confirmado): conta como falha do turno, com
                // espera e limite de tentativas. Antes o job repetia na hora, rodando o fluxo
                // (e os modelos) de novo a cada tentativa, sem fim.
                report($e);
                $this->fail($context->turn, $e);
            }

            return null;
        } finally {
            $held->release();
        }
    }

    /**
     * 0 = pronto; null = job obsoleto (há outro agendado para o prazo novo); >0 = esperar.
     */
    private function secondsUntilReady(Turn $turn, ?Carbon $scheduledFor): ?int
    {
        $readyAt = $turn->readyAt();
        if (! $readyAt->isFuture()) {
            return 0;
        }

        // O prazo foi estendido depois que este job foi agendado: outro job cuida do prazo novo.
        if ($scheduledFor !== null && $readyAt->greaterThan($scheduledFor->copy()->addSecond())) {
            return null;
        }

        return max(1, (int) ceil(now()->diffInMilliseconds($readyAt) / 1000));
    }

    /**
     * O turno espera a análise dos anexos das suas mensagens (até ane.media.max_wait_s após ficar pronto).
     * Esgotado o prazo, segue sem ela; o resultado entra no próximo turno (análises ainda não aplicadas).
     */
    private function secondsWaitingForMedia(Turn $turn): int
    {
        $pending = MessageAttachment::query()
            ->whereIn('message_id', Message::query()->select('id')->where('turn_id', $turn->id))
            ->whereIn('status', MessageAttachment::IN_PROGRESS)
            ->exists();
        if (! $pending) {
            return 0;
        }

        $deadline = $turn->readyAt()->copy()->addSeconds((int) config('ane.media.max_wait_s'));
        if (! $deadline->isFuture()) {
            Log::warning('turno.seguiu_sem_midia', ['turn_id' => $turn->id]);

            return 0;
        }

        return 2;
    }

    private function openPasswordedFiles(Turn $turn): bool
    {
        try {
            return $this->passworded->open($turn);
        } catch (Throwable $e) {
            report($e); // sem abrir, o agente pede para conferir a senha

            return false;
        }
    }

    /** Congela o intervalo de mensagens e marca o turno como em execução. */
    private function claim(string $turnId): ?TurnContext
    {
        return DB::transaction(function () use ($turnId): ?TurnContext {
            /** @var Turn|null $turn */
            $turn = Turn::query()->with('conversation')->find($turnId);
            if ($turn === null) {
                return null;
            }
            $conversation = $turn->conversation->lockForUpdateFresh();
            $turn = $turn->fresh() ?? $turn;

            if ($turn->status->isFinal()) {
                return null;
            }
            if ($turn->status === TurnStatus::Collecting && $turn->readyAt()->isFuture()) {
                return null; // prazo estendido entre a leitura e o lock; o job do prazo novo assume
            }

            $turn->status = TurnStatus::Processing;
            $turn->attempts++;
            $turn->started_at = now();
            $turn->save();

            Message::query()->where('turn_id', $turn->id)->where('direction', Message::DIRECTION_IN)
                ->update(['status' => MessageStatus::Processing]);

            $messages = Message::query()->where('turn_id', $turn->id)->where('direction', Message::DIRECTION_IN)
                ->orderBy('seq')->get();

            return new TurnContext($this->tenants->tenant(), $conversation, $turn, $messages);
        });
    }

    private function commit(Turn $turn, TurnResult $result): void
    {
        $scheduleTurn = null;

        DB::transaction(function () use ($turn, $result, &$scheduleTurn): void {
            $conversation = $turn->conversation->lockForUpdateFresh();
            $turn = Turn::query()->whereKey($turn->id)->lockForUpdate()->firstOrFail();

            if ($turn->status !== TurnStatus::Processing) {
                return; // outro executor já concluiu este turno
            }

            // (a) mensagens novas chegaram durante o turno → reprocessar tudo junto, sem entregar nada.
            $open = $this->merger->openTurn($conversation);
            if ($open !== null && $turn->supersede_count < (int) config('ane.turn.max_supersede')) {
                $scheduleTurn = $this->merger->reopen($conversation, $turn, null, countAsSupersede: true);
                Execution::query()->where('turn_id', $turn->id)->whereIn('status', [Execution::OK, Execution::NO_REPLY])->update(['status' => Execution::DISCARDED]);
                Log::info('turno.superseded', ['turn_id' => $turn->id, 'novo_turno' => $scheduleTurn->id]);

                return;
            }

            // (b) o estado mudou desde a leitura (ex.: edição no painel) → reprocessar com o estado novo.
            if (! $this->apply($conversation, $turn, $result)) {
                $scheduleTurn = $this->merger->reopen($conversation, $turn, null, countAsSupersede: false);
                Log::info('turno.conflito_de_estado', ['turn_id' => $turn->id]);
            }
        });

        if ($scheduleTurn !== null) {
            $this->scheduler->dispatch($scheduleTurn);
        }
    }

    /** @return bool false se houve conflito de versão do estado (nada foi gravado) */
    private function apply(Conversation $conversation, Turn $turn, TurnResult $result): bool
    {
        $now = now();

        if ($result->stateChange !== null) {
            if (! $this->states->apply($conversation, $result->stateChange, $turn->id)) {
                return false;
            }
        }
        $turn->workflow_version_id = $result->workflowVersionId;

        foreach ($result->messages as $i => $message) {
            Message::create([
                'conversation_id' => $conversation->id,
                'turn_id' => $turn->id,
                'part' => $i + 1,
                'direction' => Message::DIRECTION_OUT,
                'role' => 'ane',
                'content' => $message->image !== null ? FlowImages::token($message->image) : $message->text,
                'received_at' => $now,
                'shadow' => $turn->shadow,
            ]);
        }

        $this->satisfaction->commit($conversation, $turn, $result->audit['csat'] ?? null);

        if ($result->status !== null) {
            $conversation->status = $result->status;
        }
        if ($result->messages !== []) {
            $conversation->last_outbound_at = $now;
        }
        $conversation->save();

        $delivered = false;
        if (! $result->isEmpty()) {
            $this->outbox->write($conversation, Delivery::EVENT_RESPONSE_READY, $this->responseBody($conversation, $turn, $result), $turn, $turn->shadow);
            $delivered = true;
        }

        Message::query()->where('turn_id', $turn->id)->where('direction', Message::DIRECTION_IN)
            ->update(['status' => $delivered ? MessageStatus::Answered : MessageStatus::NoReply]);

        $turn->status = TurnStatus::Committed;
        $turn->finished_at = $now;
        $turn->latency_ms = (int) $turn->last_message_at->diffInMilliseconds($now);
        if ($result->mediaAnalysisIds !== []) {
            MediaAnalysis::query()->whereIn('id', $result->mediaAnalysisIds)->whereNull('applied_at')
                ->update(['applied_at' => $now, 'applied_turn_id' => $turn->id]);
        }

        $turn->cost_micros = (int) LlmCall::query()->where('turn_id', $turn->id)->sum('cost_micros');
        $conversation->cost_total_micros = (int) LlmCall::query()->where('conversation_id', $conversation->id)->sum('cost_micros');
        $conversation->save();
        $turn->decision = [...$result->toArray(), ...($result->audit['decision'] ?? [])];
        // Agentes de supervisão revisam o turno depois do commit (D-120).
        $executionId = $result->audit['decision']['execution_id'] ?? null;
        if (is_string($executionId) && ! $turn->dry_run) {
            $tenantId = $turn->tenant_id;
            DB::afterCommit(fn () => SuperviseTurnJob::dispatch($tenantId, $executionId));
        }
        if ($result->exportToBitrix) {
            $this->bitrix->schedule($conversation, $turn);
        }
        $turn->interpretation = $result->audit['interpretation'] ?? null;
        $turn->parameters_snapshot = $result->audit['parameters'] ?? null;
        $turn->save();

        return true;
    }

    /** @return array<string, mixed> */
    private function responseBody(Conversation $conversation, Turn $turn, TurnResult $result): array
    {
        $inReplyTo = Message::query()->where('turn_id', $turn->id)->where('direction', Message::DIRECTION_IN)
            ->whereNotNull('external_message_id')->orderBy('seq')->pluck('external_message_id')->all();

        $messages = [];
        foreach ($result->messages as $i => $message) {
            $messages[] = $message->image !== null
                ? ['seq' => $i + 1, 'type' => 'image', 'text' => '', 'image_url' => $this->images->url($message->image), 'mime' => FlowImages::mime($message->image), 'delay_ms' => $message->delayMs]
                : ['seq' => $i + 1, 'type' => 'text', 'text' => $message->text, 'delay_ms' => $message->delayMs];
        }

        return [
            'in_reply_to' => $inReplyTo,
            'messages' => $messages,
            'actions' => $result->actions,
            'state' => ['etapa' => $result->etapa, 'status' => $conversation->status->value],
            'flow_version' => $result->flowVersion,
        ];
    }

    /**
     * Falha do handler: nada é confirmado. Reagenda com backoff; depois de max_failures, desiste:
     * o turno é confirmado sem resposta (a falha fica visível em Execuções; não há atendimento humano).
     */
    private function fail(Turn $turn, Throwable $error): void
    {
        $scheduleTurn = null;
        $giveUp = false;

        DB::transaction(function () use ($turn, $error, &$scheduleTurn, &$giveUp): void {
            $conversation = $turn->conversation->lockForUpdateFresh();
            $turn = Turn::query()->whereKey($turn->id)->lockForUpdate()->firstOrFail();
            if ($turn->status !== TurnStatus::Processing) {
                return;
            }

            $turn->failures++;
            $turn->error = mb_substr($error::class.': '.$error->getMessage(), 0, 2000);
            $turn->save();

            /** @var list<int> $backoff */
            $backoff = config('ane.turn.failure_backoff_s');
            if ($turn->failures >= (int) config('ane.turn.max_failures')) {
                $giveUp = true;

                return;
            }

            $delay = $backoff[min($turn->failures - 1, count($backoff) - 1)];
            $scheduleTurn = $this->merger->reopen($conversation, $turn, now()->addSeconds($delay), countAsSupersede: false);
        });

        Log::warning('turno.falhou', ['turn_id' => $turn->id, 'falhas' => $turn->failures + 1, 'desistiu' => $giveUp, 'erro' => $error->getMessage()]);

        if ($giveUp) {
            $this->commit($turn, TurnResult::noReply());
        }

        if ($scheduleTurn !== null) {
            $this->scheduler->dispatch($scheduleTurn);
        }
    }
}
