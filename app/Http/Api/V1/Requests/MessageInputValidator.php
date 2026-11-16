<?php

namespace App\Http\Api\V1\Requests;

use App\Domain\Conversation\ConversationKey;
use App\Http\Api\Problem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * Valida o MessageInput (openapi.yaml) vindo como JSON ou multipart (campo `payload` + `files[<id>]`).
 * Todas as falhas são devolvidas juntas.
 */
final class MessageInputValidator
{
    private const ALLOWED_KEYS = ['message_id', 'conversation_key', 'timestamp', 'author', 'text', 'attachments', 'context', 'shadow'];

    private const ALLOWED_ATTACHMENT_KEYS = ['id', 'kind', 'mime', 'filename', 'size', 'url', 'expires_at'];

    /**
     * @return array{payload: array<string, mixed>, files: array<string, UploadedFile>}
     */
    public function validate(Request $request): array
    {
        [$payload, $files] = $this->extract($request);

        $validator = Validator::make($payload, [
            'message_id' => ['required', 'string', 'min:1', 'max:128'],
            'conversation_key' => ['required', 'string', 'regex:'.ConversationKey::PATTERN],
            'timestamp' => ['required', 'date'],
            'author' => ['sometimes', 'string', 'in:cliente,atendente'],
            'text' => ['nullable', 'string', 'max:'.config('ane.messages.max_text_chars'), 'required_without:attachments'],
            'attachments' => ['sometimes', 'array', 'list', 'max:'.config('ane.messages.max_attachments')],
            'attachments.*' => ['array'],
            'attachments.*.id' => ['required', 'string', 'max:64', 'distinct'],
            'attachments.*.kind' => ['required', 'string', 'in:image,document,audio,video,other'],
            'attachments.*.mime' => ['nullable', 'string', 'max:100'],
            'attachments.*.filename' => ['nullable', 'string', 'max:255'],
            'attachments.*.size' => ['nullable', 'integer', 'min:0'],
            'attachments.*.url' => ['nullable', 'string', 'url', 'starts_with:https://', 'max:4096'],
            'attachments.*.expires_at' => ['nullable', 'date'],
            'context' => ['nullable', 'array'],
            'shadow' => ['sometimes', 'boolean'],
        ]);

        $validator->after(fn (ValidatorInstance $v) => $this->extraChecks($v, $payload, $files));
        $validator->validate();

        /** @var array<string, mixed> $payload */
        return ['payload' => $payload, 'files' => $files];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, UploadedFile>}
     */
    private function extract(Request $request): array
    {
        if ($request->isJson()) {
            return [$request->json()->all(), []];
        }

        $contentType = (string) $request->header('Content-Type');
        if (str_starts_with($contentType, 'multipart/form-data') || $request->has('payload') || $request->files->count() > 0) {
            $decoded = json_decode((string) $request->input('payload', ''), true);
            if (! is_array($decoded)) {
                throw Problem::badRequest('Campo `payload` ausente ou com JSON inválido.', 'invalid_payload');
            }

            $files = [];
            foreach ((array) $request->file('files', []) as $id => $file) {
                if ($file instanceof UploadedFile) {
                    $files[(string) $id] = $file;
                }
            }

            return [$decoded, $files];
        }

        throw new Problem(415, 'unsupported_media_type', 'Use application/json ou multipart/form-data.');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, UploadedFile>  $files
     */
    private function extraChecks(ValidatorInstance $v, array $payload, array $files): void
    {
        foreach (array_diff(array_keys($payload), self::ALLOWED_KEYS) as $unknown) {
            $v->errors()->add((string) $unknown, 'Campo desconhecido.');
        }

        if (isset($payload['context']) && strlen((string) json_encode($payload['context'])) > (int) config('ane.messages.max_context_bytes')) {
            $v->errors()->add('context', 'context excede '.config('ane.messages.max_context_bytes').' bytes.');
        }

        $declared = [];
        foreach ((array) ($payload['attachments'] ?? []) as $i => $attachment) {
            if (! is_array($attachment)) {
                continue;
            }
            foreach (array_diff(array_keys($attachment), self::ALLOWED_ATTACHMENT_KEYS) as $unknown) {
                $v->errors()->add("attachments.$i.$unknown", 'Campo desconhecido.');
            }

            $id = (string) ($attachment['id'] ?? '');
            $declared[] = $id;
            $hasUrl = ! empty($attachment['url']);
            $hasFile = isset($files[$id]);

            if (! $hasUrl && ! $hasFile) {
                $v->errors()->add("attachments.$i.url", 'Informe url ou envie o arquivo em files['.$id.'].');
            } elseif ($hasUrl && $hasFile) {
                $v->errors()->add("attachments.$i.url", 'Informe url OU arquivo, não os dois.');
            }

            if ($hasFile && $files[$id]->getSize() > (int) config('ane.media.max_upload_bytes')) {
                throw new Problem(413, 'payload_too_large', 'Arquivo acima do limite.', "files[$id] excede ".config('ane.media.max_upload_bytes').' bytes.');
            }
        }

        foreach (array_diff(array_keys($files), $declared) as $orphan) {
            $v->errors()->add("files.$orphan", 'Arquivo sem anexo correspondente em attachments[].');
        }
    }
}
