<?php

namespace App\Http\Api\V1\Controllers;

use App\Domain\Conversation\ConversationKey;
use App\Domain\Conversation\HandoffService;
use App\Domain\Conversation\Models\Conversation;
use App\Http\Api\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;

final class ConversationController
{
    public function show(string $key): JsonResponse
    {
        return $this->respond($this->find($key));
    }

    public function handoff(Request $request, string $key, HandoffService $handoffs): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
            'agent' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->respond($handoffs->handoff($this->find($key), $data['reason'] ?? null, $data['agent'] ?? null, 'api'));
    }

    public function resume(Request $request, string $key, HandoffService $handoffs): JsonResponse
    {
        $data = $request->validate([
            'reply_now' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        return $this->respond($handoffs->resume($this->find($key), (bool) ($data['reply_now'] ?? false), $data['reason'] ?? null, 'api'));
    }

    private function find(string $key): Conversation
    {
        if (! ConversationKey::isValid($key)) {
            throw Problem::badRequest('conversation_key fora do formato <conta>:<identificador>.', 'invalid_conversation_key');
        }

        return Conversation::query()->where('conversation_key', $key)->first() ?? throw Problem::notFound('Conversa');
    }

    private function respond(Conversation $conversation): JsonResponse
    {
        // Etapa, fluxo, documentos e dados entram com o motor de fluxo e a memória (Fases 2 e 3).
        return new JsonResponse([
            'conversation_key' => $conversation->conversation_key,
            'status' => $conversation->status->value,
            'etapa' => null,
            'flow_version' => null,
            'aguardando_resposta' => false,
            'tempo_inativo_s' => $conversation->last_inbound_at !== null ? (int) $conversation->last_inbound_at->diffInSeconds(now()) : null,
            'documentos' => new stdClass,
            'dados' => new stdClass,
            'last_seq' => $conversation->last_seq,
            'updated_at' => $conversation->updated_at->toIso8601ZuluString('millisecond'),
        ], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
