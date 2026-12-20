<?php

namespace App\Domain\Panel;

use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Workflows\FlowImages;
use App\Domain\Conversation\Enums\MessageStatus;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\IngestResult;
use App\Domain\Conversation\MessageIngestor;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnCancellation;
use App\Domain\Memory\StateRepository;
use App\Domain\Tenancy\ApiKeys;
use App\Domain\Tenancy\Models\ApiClient;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Simulador do painel (§15): manda mensagens pelo MESMO pipeline da API (MessageIngestor → fila →
 * turno), pelo cliente de API interno do tenant, sem callback. As respostas são lidas do banco.
 * As conversas usam a conta `simulador` na conversation_key.
 */
final class Simulator
{
    public const ACCOUNT = 'simulador';

    public function __construct(
        private readonly MessageIngestor $ingestor,
        private readonly ApiKeys $keys,
        private readonly TenantContext $tenants,
        private readonly AuditLogger $audit,
        private readonly StateRepository $states,
    ) {}

    /**
     * Estado de uma conversa do simulador: mensagens (com anexos), se ainda há turno em andamento,
     * o erro do último turno e a última execução do fluxo.
     *
     * @return array<string, mixed>
     */
    public function state(string $conversationKey): array
    {
        $conversation = Conversation::query()->where('conversation_key', $conversationKey)->first();
        $messages = $conversation === null ? collect() : Message::query()->where('conversation_id', $conversation->id)
            ->with('attachments')->orderBy('created_at')->orderBy('seq')->orderBy('part')->get();
        $lastTurn = $conversation === null ? null : Turn::query()->where('conversation_id', $conversation->id)
            ->where('dry_run', false)->orderByDesc('created_at')->first();
        $state = $conversation !== null ? $this->states->load($conversation) : null;
        $execution = $conversation !== null ? Execution::query()->where('conversation_id', $conversation->id)->where('dry_run', false)->orderByDesc('started_at')->first() : null;

        return [
            'conversationKey' => $conversationKey,
            'conversationId' => $conversation?->id,
            'messages' => $messages->map(fn (Message $m) => [
                'id' => $m->id,
                'direction' => $m->direction,
                'text' => FlowImages::fromToken((string) $m->content) !== null ? '' : (string) $m->content,
                'image' => ($image = FlowImages::fromToken((string) $m->content)) !== null ? app(FlowImages::class)->url($image) : null,
                'status' => $m->status?->value,
                'at' => $m->created_at->toIso8601String(),
                'attachments' => $m->attachments->map(fn (MessageAttachment $a) => ['id' => $a->id, 'kind' => $a->kind, 'name' => $a->filename, 'status' => $a->status, 'problem' => $a->problem])->values(),
            ])->values(),
            'etapa' => $state?->etapa(),
            'agent' => $state !== null ? ($state->core['agente_responsavel'] ?? null) : null,
            'costs' => $conversation !== null ? ConversationCosts::of($conversation->id) : null,
            'waiting' => $lastTurn !== null && ! $lastTurn->status->isFinal(),
            'lastError' => $lastTurn?->error,
            'executionId' => $execution?->id,
            'executionStatus' => $execution?->status,
        ];
    }

    public static function newConversationKey(): string
    {
        return self::ACCOUNT.':'.Str::lower(Str::random(12));
    }

    /** Cliente de API interno do tenant (criado na primeira vez; a chave não é guardada nem usada). */
    public function client(): ApiClient
    {
        $name = (string) config('ane.panel.simulator_client');

        return ApiClient::query()->where('name', $name)->whereNull('revoked_at')->first()
            ?? $this->keys->issue($this->tenants->tenant(), $name)['client'];
    }

    /** Contexto da mensagem que pede o rascunho de um agente no fluxo (só vale em conversas do simulador). */
    public const DRAFT_CONTEXT = 'rascunho_agente';

    /**
     * @param  string|null  $draftAgentId  agente cujo RASCUNHO roda no fluxo (conversa de teste do agente)
     */
    /**
     * Para o turno em aberto da conversa: se ainda está juntando mensagens ou esperando anexos,
     * é descartado na hora; se o fluxo já está rodando, para no próximo passo e não responde.
     */
    public function stop(string $conversationKey): bool
    {
        $conversation = Conversation::query()->where('conversation_key', $conversationKey)->first();
        $turn = $conversation === null ? null : Turn::query()->where('conversation_id', $conversation->id)
            ->whereIn('status', [TurnStatus::Collecting, TurnStatus::Processing])->orderByDesc('created_at')->first();
        if ($turn === null) {
            return false;
        }
        TurnCancellation::request($turn->id);
        $discarded = Turn::query()->whereKey($turn->id)->where('status', TurnStatus::Collecting)
            ->update(['status' => TurnStatus::Discarded, 'finished_at' => now(), 'error' => 'Parada pedida no painel.']);
        if ($discarded > 0) {
            Message::query()->where('turn_id', $turn->id)->where('direction', Message::DIRECTION_IN)->update(['status' => MessageStatus::NoReply]);
        }

        return true;
    }

    public function send(string $conversationKey, ?string $text, ?UploadedFile $file, User $user, ?string $draftAgentId = null): IngestResult
    {
        $payload = [
            'message_id' => 'sim-'.Str::uuid7(),
            'conversation_key' => $conversationKey,
            'timestamp' => now()->toIso8601String(),
            'text' => filled($text) ? $text : null,
            'context' => array_filter(['simulador' => AuditLogger::actor($user), self::DRAFT_CONTEXT => $draftAgentId]),
        ];

        $files = [];
        if ($file !== null) {
            $mime = (string) $file->getMimeType();
            $payload['attachments'] = [[
                'id' => 'f1',
                'kind' => match (true) {
                    str_starts_with($mime, 'image/') => 'image',
                    str_starts_with($mime, 'audio/'), $mime === 'application/ogg', $mime === 'video/ogg' => 'audio',
                    default => 'document',
                },
                'mime' => $mime,
                'filename' => mb_substr($file->getClientOriginalName(), 0, 255),
                'size' => (int) $file->getSize(),
            ]];
            $files = ['f1' => $file];
        }

        $result = $this->ingestor->ingest($this->client(), $payload, $files);

        if ($result->message->seq === 1) {
            $this->audit->log(AuditLogger::SIMULATOR, $result->message->conversation, null, ['conversation_key' => $conversationKey], null, $user);
        }

        return $result;
    }
}
