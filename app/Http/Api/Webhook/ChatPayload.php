<?php

namespace App\Http\Api\Webhook;

use App\Domain\Webhooks\Models\TeamWebhook;
use Illuminate\Support\Facades\Validator;

/**
 * Lê o JSON do sistema de chats (D-157) e o traduz para o formato do MessageIngestor.
 *
 * O chat junta mensagens seguidas em `messages[]`; os campos do topo repetem a última. Cada item vira uma
 * mensagem, com o próprio id, para o reenvio do lote não duplicar nada.
 */
final readonly class ChatPayload
{
    private const KINDS = ['image' => 'image', 'document' => 'document', 'audio' => 'audio', 'voice' => 'audio', 'video' => 'video'];

    /**
     * @param  list<array<string, mixed>>  $messages  na ordem de envio, prontas para o MessageIngestor
     * @param  bool  $aiEnabled  false: atendimento humano; a mensagem entra só no histórico
     * @param  string|null  $phoneNumberId  número do WhatsApp da empresa (Meta), de onde as imagens saem
     * @param  string|null  $contactPhone  telefone do cliente
     */
    private function __construct(public array $messages, public bool $aiEnabled, public ?string $phoneNumberId = null, public ?string $contactPhone = null) {}

    /** @param array<string, mixed> $body */
    public static function read(array $body, TeamWebhook $webhook): self
    {
        Validator::make($body, [
            'contact.wa_id' => ['required', 'regex:/^\+?[0-9A-Za-z._-]{1,60}$/'],
            'contact.ai_enabled' => ['nullable', 'boolean'],
            'contact.name' => ['nullable', 'string', 'max:200'],
            'number.label' => ['nullable', 'string', 'max:200'],
            'number.phone_number_id' => ['nullable', 'regex:/^[0-9]{1,30}$/'],
            'number.id' => ['required', 'regex:/^[0-9A-Za-z_-]{1,60}$/'],
            'messages' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'messages.*.id' => ['required', 'regex:/^[0-9A-Za-z._:=-]{1,100}$/', 'distinct'],
            'messages.*.type' => ['nullable', 'string', 'max:40'],
            'messages.*.body' => ['nullable', 'string'],
            'messages.*.media_url' => ['nullable', 'url:https', 'max:4096'],
            'messages.*.media_url_original' => ['nullable', 'url:https', 'max:4096'],
            'messages.*.sent_at' => ['nullable', 'date'],
            'media_url' => ['nullable', 'url:https', 'max:4096'],
            'media_url_original' => ['nullable', 'url:https', 'max:4096'],
        ])->validate();

        $items = $body['messages'];
        $hasMedia = array_filter($items, fn (array $m) => self::url($m) !== null) !== [];
        if (! $hasMedia && self::url($body) !== null) {
            // Arquivo só no topo (o chat pode ter unido várias imagens numa só): vai com a última mensagem.
            $last = array_key_last($items);
            $items[$last] = [...$items[$last], 'media_url' => self::url($body), 'media_url_original' => $body['media_url_original'] ?? null, 'type' => $body['type'] ?? $items[$last]['type'] ?? null];
        }

        $scope = 'wh-'.substr($webhook->id, -12); // uma equipe não alcança a conversa de outra
        $messages = [];
        foreach ($items as $item) {
            $text = trim((string) ($item['body'] ?? ''));
            $url = self::url($item);
            if ($text === '' && $url === null) {
                continue; // reação, localização etc.: não há o que responder
            }
            $message = [
                'message_id' => $scope.':'.$item['id'],
                'conversation_key' => $scope.':'.$body['number']['id'].'-'.ltrim((string) $body['contact']['wa_id'], '+'),
                'timestamp' => $item['sent_at'] ?? $body['received_at'] ?? now()->toIso8601String(),
                'text' => $text !== '' ? mb_substr($text, 0, (int) config('ane.messages.max_text_chars')) : null,
            ];
            // O que o chat sabe do cliente além do telefone: aparece na ficha do cliente no painel.
            $context = array_filter([
                'nome_contato' => self::clean($body['contact']['name'] ?? null),
                'numero_atendimento' => self::clean($body['number']['label'] ?? null),
            ], fn ($v) => $v !== null);
            if ($context !== []) {
                $message['context'] = $context;
            }
            if ($url !== null) {
                $name = basename((string) parse_url($url, PHP_URL_PATH));
                $original = $item['media_url_original'] ?? null;
                $message['attachments'] = [[
                    'id' => 'media',
                    'kind' => self::KINDS[$item['type'] ?? ''] ?? 'other',
                    'filename' => str_contains($name, '.') ? mb_substr(rawurldecode($name), 0, 255) : null,
                    'url' => $url,
                    'fallback_url' => is_string($original) && $original !== '' && $original !== $url ? $original : null,
                ]];
            }
            $messages[] = $message;
        }

        $phone = ltrim((string) $body['contact']['wa_id'], '+');

        return new self($messages, ($body['contact']['ai_enabled'] ?? true) !== false, isset($body['number']['phone_number_id']) ? (string) $body['number']['phone_number_id'] : null, preg_match('/^[0-9]{6,20}$/', $phone) === 1 ? $phone : null);
    }

    private static function clean(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : mb_substr($text, 0, 200);
    }

    /** @param array<string, mixed> $source */
    private static function url(array $source): ?string
    {
        $url = $source['media_url'] ?? $source['media_url_original'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }
}
