<?php

namespace App\Domain\Media\Pdf;

use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Media\MediaProblem;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\AnalyzeAttachmentJob;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * PDF protegido por senha (D-160): quando o cliente manda a senha na conversa, o arquivo é aberto e a
 * versão sem senha entra como anexo da mensagem que trouxe a senha, seguindo a análise normal. A senha
 * não é guardada em outro lugar nem vai para o log.
 */
final class PasswordedFiles
{
    private const OPENED = 'aberto-';

    private const MAX_CANDIDATES = 30;

    public function __construct(private readonly PdfToolkit $pdfs, private readonly TenantContext $tenants) {}

    /** Tenta abrir os PDFs fechados da conversa com o que o cliente escreveu. @return bool algum foi aberto (a análise foi para a fila) */
    public function open(Turn $turn): bool
    {
        $locked = self::locked($turn->conversation_id)->limit(3)->get();
        $messages = $locked->isEmpty() ? collect() : Message::query()->where('turn_id', $turn->id)
            ->where('direction', Message::DIRECTION_IN)->where('role', 'cliente')->orderBy('seq')->get();
        $last = $messages->last();
        if ($last === null) {
            return false;
        }

        $opened = false;
        foreach ($locked as $file) {
            $texts = array_values($messages->map(fn (Message $m) => (string) $m->content)->all());
            if ($messages->contains('id', $file->message_id)) {
                // Senha enviada antes do arquivo, em outro turno ("a senha é 123" e depois o PDF).
                $texts = [...$texts, ...Message::query()->where('conversation_id', $turn->conversation_id)->where('direction', Message::DIRECTION_IN)
                    ->where('role', 'cliente')->where('seq', '<', $messages->first()->seq)->orderByDesc('seq')->limit(3)->get()->map(fn (Message $m) => (string) $m->content)->all()];
            }
            $opened = $this->tryOpen($file, self::candidates($texts), $last) || $opened;
        }

        return $opened;
    }

    /**
     * O que o atendente e a supervisão precisam saber sobre arquivos com senha neste turno.
     *
     * @return list<string>
     */
    public static function notes(Turn $turn): array
    {
        $own = Message::query()->where('turn_id', $turn->id)->where('direction', Message::DIRECTION_IN)->pluck('id')->all();
        $out = [];
        foreach (MessageAttachment::query()->whereIn('message_id', $own)->where('external_id', 'like', self::OPENED.'%')->get() as $file) {
            $out[] = 'O arquivo '.self::name($file).', que estava protegido por senha, foi aberto pelo sistema com a senha que o cliente enviou. Siga pelo resultado da leitura; não peça a senha nem o arquivo de novo e não repita a senha.';
        }
        foreach (self::locked($turn->conversation_id)->limit(3)->get() as $file) {
            $newer = MessageAttachment::query()->where('conversation_id', $turn->conversation_id)->where('status', 'analyzed')->where('created_at', '>', $file->created_at)->exists();
            if ($newer) {
                continue; // o cliente já mandou outro arquivo que abriu
            }
            $out[] = in_array($file->message_id, $own, true)
                ? 'O arquivo '.self::name($file).' está protegido por senha (confirmado pelo sistema). O certo é dizer isso ao cliente e pedir uma cópia sem senha ou, se ele preferir, a senha do arquivo aqui na conversa, que o sistema abre.'
                : 'O arquivo '.self::name($file).', enviado antes, continua fechado por senha. Se o cliente mandou uma senha agora, ela não abriu o arquivo: diga isso e peça para conferir a senha ou enviar uma cópia sem senha.';
        }

        return $out;
    }

    /**
     * Possíveis senhas no texto, das mais prováveis para as menos: o que vem depois de "senha", o que tem
     * número e o resto. CPF/CNPJ também vale só com os números e pelos primeiros dígitos, como usam as distribuidoras.
     *
     * @param  list<string>  $texts
     * @return list<string>
     */
    public static function candidates(array $texts): array
    {
        $after = $digits = $words = [];
        foreach ($texts as $text) {
            if (preg_match_all('/senha(?:\s+(?:do|da|de)\s+\S+)?\s*(?:é|eh|e|:|=|-)?\s*(\S+)/iu', $text, $m) > 0) {
                $after = [...$after, ...$m[1]];
            }
            foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
                preg_match('/\d/', $word) === 1 ? $digits[] = $word : $words[] = $word;
            }
            if (preg_match_all('/\d[\d.\-\/ ]{2,}\d/', $text, $m) > 0) {
                $digits = [...$digits, ...$m[0]];
            }
        }

        $out = [];
        foreach ([...$after, ...$digits, ...$words] as $raw) {
            $clean = trim($raw, " \t\n\r.,;:!?\"'()[]“”‘’*_");
            $out[] = $clean;
            $out[] = $raw;
            if (preg_match('/^[\d.\-\/ ]+$/', $clean) === 1) {
                $number = (string) preg_replace('/\D/', '', $clean);
                $out[] = $number;
                if (in_array(strlen($number), [11, 14], true)) {
                    foreach ([5, 4, 6, 3] as $size) {
                        $out[] = substr($number, 0, $size);
                    }
                }
            }
        }

        return array_slice(array_values(array_unique(array_filter($out, fn (string $s) => mb_strlen($s) >= 3 && strlen($s) <= 64))), 0, self::MAX_CANDIDATES);
    }

    /** @param  list<string>  $candidates */
    private function tryOpen(MessageAttachment $file, array $candidates, Message $message): bool
    {
        $disk = Storage::disk((string) $file->storage_disk);
        if ($candidates === [] || $file->storage_path === null || ! $disk->exists($file->storage_path)) {
            return false;
        }
        $bytes = $this->pdfs->decrypt((string) $disk->get($file->storage_path), $candidates);
        if ($bytes === null) {
            return false;
        }

        $sha = hash('sha256', $bytes);
        $path = $this->tenants->id().'/'.now()->format('Y/m').'/'.$sha;
        Storage::disk((string) config('ane.media.disk'))->put($path, $bytes);
        try {
            $copy = MessageAttachment::create([
                'conversation_id' => $file->conversation_id,
                'message_id' => $message->id,
                'external_id' => self::OPENED.$file->id,
                'kind' => $file->kind,
                'declared_mime' => $file->declared_mime,
                'filename' => $file->filename,
                'size' => strlen($bytes),
                'sha256' => $sha,
                'storage_disk' => config('ane.media.disk'),
                'storage_path' => $path,
                'status' => MessageAttachment::STATUS_STORED,
                'duplicate_of' => $file->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            return true; // outro executor do mesmo turno já abriu
        }
        Log::info('midia.pdf_aberto_com_senha', ['attachment_id' => $file->id, 'novo' => $copy->id]);
        AnalyzeAttachmentJob::dispatchSafely($copy);

        return true;
    }

    /** @return Builder<MessageAttachment> PDFs recusados por senha e ainda não abertos, do mais novo para o mais antigo */
    private static function locked(string $conversationId): Builder
    {
        return MessageAttachment::query()->where('conversation_id', $conversationId)
            ->where('status', 'rejected')->where('problem', MediaProblem::SENHA)
            ->whereNotIn('id', MessageAttachment::query()->select('duplicate_of')->where('conversation_id', $conversationId)->whereNotNull('duplicate_of'))
            ->orderByDesc('created_at');
    }

    private static function name(MessageAttachment $file): string
    {
        return $file->filename !== null ? "\"{$file->filename}\"" : 'PDF';
    }
}
