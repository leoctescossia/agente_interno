<?php

namespace App\Domain\Media\Audio;

use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use Illuminate\Support\Facades\DB;

/**
 * Mensagem de voz como texto (D-158). A transcrição entra no conteúdo da própria mensagem, com uma marca:
 * histórico, agentes, supervisão e painel passam a lê-la sem tratamento especial.
 */
final class VoiceMessage
{
    public const HEARD = '[Áudio transcrito]';

    public const NOT_HEARD = '[Áudio não entendido]';

    public static function write(MessageAttachment $attachment, ?string $transcript): void
    {
        DB::transaction(function () use ($attachment, $transcript): void {
            $message = Message::query()->lockForUpdate()->findOrFail($attachment->message_id);
            $line = $transcript !== null ? self::HEARD.' '.$transcript : self::NOT_HEARD;
            $message->content = mb_substr(trim($message->content."\n".$line), 0, (int) config('ane.messages.max_text_chars'));
            $message->save();
        });
    }

    /**
     * Instruções para quem lê a conversa (agente e supervisão), só quando há áudio no texto.
     *
     * @return list<string>
     */
    public static function guidance(string $text): array
    {
        $out = [];
        if (str_contains($text, self::HEARD)) {
            $out[] = self::HEARD.' marca o que o cliente falou em áudio, transcrito automaticamente. Trate como mensagem normal, sem comentar a transcrição. '
                .'Nomes próprios podem vir com a grafia errada. E-mail ou número de documento (CPF, CNPJ) ditado em áudio pode ter erro: escreva como entendeu e peça para o cliente confirmar antes de seguir. O resto, como nome, cidade e valor aproximado da conta, use direto, sem pedir confirmação.';
        }
        if (str_contains($text, self::NOT_HEARD)) {
            $out[] = self::NOT_HEARD.' marca um áudio que não foi possível ouvir. Diga com naturalidade que não conseguiu ouvir e peça para o cliente mandar de novo ou escrever.';
        }

        return $out;
    }

    /** O que foi ouvido nesta mensagem; null se não há áudio transcrito. */
    public static function transcript(?string $content): ?string
    {
        $at = mb_strpos((string) $content, self::HEARD);

        return $at === false ? null : trim(str_replace(self::HEARD, '', mb_substr((string) $content, $at)));
    }
}
