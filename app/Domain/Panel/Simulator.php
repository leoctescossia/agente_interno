<?php

namespace App\Domain\Panel;

use App\Domain\Conversation\IngestResult;
use App\Domain\Conversation\MessageIngestor;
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
    ) {}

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

    public function send(string $conversationKey, ?string $text, ?UploadedFile $file, User $user): IngestResult
    {
        $payload = [
            'message_id' => 'sim-'.Str::uuid7(),
            'conversation_key' => $conversationKey,
            'timestamp' => now()->toIso8601String(),
            'text' => filled($text) ? $text : null,
            'context' => ['simulador' => AuditLogger::actor($user)],
        ];

        $files = [];
        if ($file !== null) {
            $mime = (string) $file->getMimeType();
            $payload['attachments'] = [[
                'id' => 'f1',
                'kind' => str_starts_with($mime, 'image/') ? 'image' : 'document',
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
