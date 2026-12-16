<?php

namespace App\Http\Api\V1\Controllers;

use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Conversation\ConversationKey;
use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Memory\StateRepository;
use App\Domain\Panel\StateEditor;
use App\Http\Api\Problem;
use Illuminate\Http\JsonResponse;
use stdClass;

final class ConversationController
{
    public function show(string $key): JsonResponse
    {
        return $this->respond($this->find($key));
    }

    private function find(string $key): Conversation
    {
        if (! ConversationKey::isValid($key)) {
            throw Problem::badRequest('conversation_key fora do formato <conta>:<identificador>.', 'invalid_conversation_key');
        }

        return Conversation::query()->where('conversation_key', $key)->first() ?? throw Problem::notFound('Conversa');
    }

    /** Fluxo (nome e versão) que atendeu o último turno. */
    private function flowVersion(Conversation $conversation): ?string
    {
        $versionId = Turn::query()->where('conversation_id', $conversation->id)->where('dry_run', false)
            ->whereNotNull('workflow_version_id')->orderByDesc('created_at')->value('workflow_version_id');

        return is_string($versionId) ? WorkflowVersion::query()->with('workflow')->find($versionId)?->label() : null;
    }

    private function respond(Conversation $conversation): JsonResponse
    {
        $state = app(StateRepository::class)->load($conversation);
        $graph = app(StateEditor::class)->graphFor($conversation);

        // Dados pessoais (campos marcados no fluxo) saem mascarados; revelar é função do painel, com permissão e auditoria.
        $dados = [];
        foreach ($state->dados as $campo => $envelope) {
            $pii = $graph?->field($campo)['pii'] ?? true;
            $dados[$campo] = [
                'valor' => $pii && $envelope['valor'] !== null ? '***' : $envelope['valor'],
                'fonte' => $envelope['fonte'],
                'confianca' => $envelope['confianca'] ?? null,
                'confirmado_em' => $envelope['confirmado_em'] ?? null,
            ];
        }

        return new JsonResponse([
            'conversation_key' => $conversation->conversation_key,
            'status' => $conversation->status->value,
            'etapa' => $state->etapa(),
            'flow_version' => $this->flowVersion($conversation),
            'aguardando_resposta' => $conversation->status === ConversationStatus::AguardandoCliente,
            'agente_responsavel' => $state->core['agente_responsavel'] ?? null,
            'tempo_inativo_s' => $conversation->last_inbound_at !== null ? (int) $conversation->last_inbound_at->diffInSeconds(now()) : null,
            'documentos' => (object) ($state->core['documentos'] ?? []),
            'dados' => $dados === [] ? new stdClass : $dados,
            'last_seq' => $conversation->last_seq,
            'updated_at' => $conversation->updated_at->toIso8601ZuluString('millisecond'),
        ], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
