<?php

namespace App\Domain\Conversation;

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Enums\MessageStatus;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Exceptions\IdempotencyConflict;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnScheduler;
use App\Domain\Tenancy\Models\ApiClient;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\AnalyzeAttachmentJob;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Ingestão de mensagens (ARCHITECTURE §4.1): idempotência, número de sequência, anexos e debounce.
 *
 * Tudo que importa vai para o PostgreSQL ANTES de responder 202. A fila é só o gatilho:
 * se o Redis estiver fora, o TurnSweeper despacha o turno depois.
 */
final class MessageIngestor
{
    public function __construct(
        private readonly TenantContext $tenants,
        private readonly TurnScheduler $scheduler,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  payload já validado (MessageInput do OpenAPI)
     * @param  array<string, UploadedFile>  $files  anexos enviados por multipart, por id de anexo
     * @param  bool  $respond  false: entra no histórico, mas nenhum agente responde (atendimento humano)
     *
     * @throws IdempotencyConflict
     */
    public function ingest(ApiClient $client, array $payload, array $files = [], bool $respond = true): IngestResult
    {
        $fileHashes = array_map(fn (UploadedFile $f) => (string) hash_file('sha256', (string) $f->getRealPath()), $files);
        $hash = PayloadHasher::hash($payload, $fileHashes);

        if (($existing = $this->find($payload['message_id'])) !== null) {
            return $this->replay($existing, $hash);
        }

        $storedFiles = $this->storeFiles($files, $fileHashes);

        try {
            return DB::transaction(fn () => $this->persist($client, $payload, $hash, $storedFiles, $respond));
        } catch (UniqueConstraintViolationException $e) {
            // Corrida: outra requisição gravou o mesmo message_id entre a busca e o insert.
            $existing = $this->find($payload['message_id']) ?? throw $e;

            return $this->replay($existing, $hash);
        }
    }

    /** @phpstan-impure consulta o banco: o resultado muda entre chamadas (corrida de idempotência). */
    private function find(string $externalId): ?Message
    {
        return Message::query()->where('external_message_id', $externalId)->first();
    }

    private function replay(Message $existing, string $hash): IngestResult
    {
        if (! hash_equals((string) $existing->payload_hash, $hash)) {
            throw new IdempotencyConflict('message_id já usado com conteúdo diferente.');
        }

        return new IngestResult($existing, created: false);
    }

    /**
     * Arquivos são endereçados pelo conteúdo (sha256), então gravar antes da transação é seguro:
     * se a transação falhar, o arquivo fica órfão mas não corrompe nada (expurgo na Fase 5).
     *
     * @param  array<string, UploadedFile>  $files
     * @param  array<string, string>  $hashes
     * @return array<string, array{path: string, sha256: string, size: int, mime: string|null}>
     */
    private function storeFiles(array $files, array $hashes): array
    {
        $disk = (string) config('ane.media.disk');
        $stored = [];

        foreach ($files as $id => $file) {
            $sha = $hashes[$id];
            $path = $this->tenants->id().'/'.now()->format('Y/m').'/'.$sha;
            if (! Storage::disk($disk)->exists($path)) {
                Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path));
            }
            $stored[$id] = ['path' => $path, 'sha256' => $sha, 'size' => (int) $file->getSize(), 'mime' => $file->getMimeType()];
        }

        return $stored;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, array{path: string, sha256: string, size: int, mime: string|null}>  $storedFiles
     */
    private function persist(ApiClient $client, array $payload, string $hash, array $storedFiles, bool $respond): IngestResult
    {
        $now = now();
        $shadow = (bool) ($payload['shadow'] ?? false);
        $author = $payload['author'] ?? 'cliente';

        $conversation = $this->lockConversation($client, $payload['conversation_key'], $shadow);

        $conversation->last_seq++;
        $conversation->last_inbound_at = $now;
        if ($author === 'cliente' && in_array($conversation->status, [ConversationStatus::AguardandoCliente, ConversationStatus::Encerrada], true)) {
            $conversation->status = ConversationStatus::EmAndamento;
        }
        $conversation->save();

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'api_client_id' => $client->id,
            'seq' => $conversation->last_seq,
            'direction' => Message::DIRECTION_IN,
            'role' => $author,
            'content' => $payload['text'] ?? null,
            'external_message_id' => $payload['message_id'],
            'payload_hash' => $hash,
            'sent_at' => $payload['timestamp'],
            'received_at' => $now,
            'caller_context' => $payload['context'] ?? null,
            'status' => MessageStatus::Queued,
            'shadow' => $shadow,
        ]);

        $attachments = $this->createAttachments($conversation, $message, $payload['attachments'] ?? [], $storedFiles);
        DB::afterCommit(function () use ($attachments): void {
            foreach ($attachments as $attachment) {
                AnalyzeAttachmentJob::dispatchSafely($attachment);
            }
        });

        // Mensagem que não é do cliente (ex.: enviada por outro sistema) ou com a IA desligada: só histórico.
        if ($author !== 'cliente' || ! $respond) {
            $message->update(['status' => MessageStatus::NoReply]);

            return new IngestResult($message, created: true);
        }

        $turn = $this->attachToOpenTurn($conversation, $message, $shadow);
        $message->update(['turn_id' => $turn->id]);

        DB::afterCommit(fn () => $this->scheduler->dispatch($turn));

        return new IngestResult($message, created: true);
    }

    private function lockConversation(ApiClient $client, string $key, bool $shadow): Conversation
    {
        $now = now();

        // INSERT … ON CONFLICT DO NOTHING: duas primeiras mensagens simultâneas não criam duas conversas.
        Conversation::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $this->tenants->id(),
            'api_client_id' => $client->id,
            'conversation_key' => $key,
            'status' => ConversationStatus::EmAndamento->value,
            'shadow' => $shadow,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /** @var Conversation */
        return Conversation::query()->where('conversation_key', $key)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, array{path: string, sha256: string, size: int, mime: string|null}>  $storedFiles
     */
    /**
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, array{path: string, sha256: string, size: int, mime: string|null}>  $storedFiles
     * @return list<MessageAttachment>
     */
    private function createAttachments(Conversation $conversation, Message $message, array $attachments, array $storedFiles): array
    {
        $created = [];
        foreach ($attachments as $attachment) {
            $file = $storedFiles[$attachment['id']] ?? null;
            $url = $attachment['url'] ?? null;

            $created[] = MessageAttachment::create([
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'external_id' => $attachment['id'],
                'kind' => $attachment['kind'],
                'declared_mime' => $attachment['mime'] ?? null,
                'filename' => $attachment['filename'] ?? null,
                'declared_size' => $attachment['size'] ?? null,
                'size' => $file['size'] ?? null,
                'sha256' => $file['sha256'] ?? null,
                'storage_disk' => $file !== null ? config('ane.media.disk') : null,
                'storage_path' => $file['path'] ?? null,
                'source_url' => $url,
                'fallback_url' => $attachment['fallback_url'] ?? null,
                'source_host' => $url !== null ? parse_url($url, PHP_URL_HOST) : null,
                'source_expires_at' => $attachment['expires_at'] ?? null,
                'status' => $file !== null ? MessageAttachment::STATUS_STORED : MessageAttachment::STATUS_PENDING,
            ]);
        }

        return $created;
    }

    /** Coloca a mensagem no turno aberto (estende o debounce) ou abre um turno novo. */
    private function attachToOpenTurn(Conversation $conversation, Message $message, bool $shadow): Turn
    {
        $tenant = $this->tenants->tenant();

        /** @var Turn|null $turn */
        $turn = Turn::query()->where('conversation_id', $conversation->id)
            ->where('status', TurnStatus::Collecting)->lockForUpdate()->first();

        if ($turn === null) {
            return Turn::create([
                'conversation_id' => $conversation->id,
                'status' => TurnStatus::Collecting,
                'input_from_seq' => $message->seq,
                'input_to_seq' => $message->seq,
                'first_message_at' => $message->received_at,
                'last_message_at' => $message->received_at,
                'debounce_deadline' => $this->scheduler->deadline($tenant, $message->received_at, $message->received_at),
                'shadow' => $shadow,
            ]);
        }

        $turn->input_to_seq = (int) $message->seq;
        $turn->last_message_at = $message->received_at;
        $turn->debounce_deadline = $this->scheduler->deadline($tenant, $turn->first_message_at, $message->received_at);
        $turn->shadow = $turn->shadow || $shadow;
        $turn->save();

        return $turn;
    }
}
