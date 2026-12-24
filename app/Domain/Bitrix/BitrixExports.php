<?php

namespace App\Domain\Bitrix;

use App\Domain\Bitrix\Models\BitrixExport;
use App\Domain\Bitrix\Models\BitrixSettings;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Panel\Simulator;
use App\Jobs\ExportToBitrixJob;
use Illuminate\Support\Facades\DB;

/** Quais conversas vão para o Bitrix24 e quando (D-170). */
final class BitrixExports
{
    /** Espera antes de cada nova tentativa, em segundos. Acabou a lista: fica como falha, com botão no painel. */
    public const BACKOFF = [30, 120, 600, 1800];

    /** Motivo para não enviar este turno (null = envia). Testes e simulações nunca chegam ao Bitrix. */
    public function skipReason(Conversation $conversation, Turn $turn): ?string
    {
        return match (true) {
            $turn->dry_run => 'reexecução de teste',
            $turn->shadow || $conversation->shadow => 'modo sombra',
            str_starts_with($conversation->conversation_key, Simulator::ACCOUNT.':') => 'conversa do simulador',
            BitrixSettings::query()->first()?->ready() !== true => 'integração desligada em Configurações',
            BitrixExport::query()->where('conversation_id', $conversation->id)->exists() => 'esta conversa já foi enviada',
            default => null,
        };
    }

    /** Registra o envio na mesma transação do turno; o job sai só depois do commit. */
    public function schedule(Conversation $conversation, Turn $turn): void
    {
        if ($this->skipReason($conversation, $turn) !== null) {
            return;
        }
        $export = BitrixExport::create(['conversation_id' => $conversation->id, 'next_attempt_at' => now()]);
        $this->dispatch($export);
    }

    public function dispatch(BitrixExport $export, int $delay = 0): void
    {
        $job = new ExportToBitrixJob($export->tenant_id, $export->id);
        DB::afterCommit(fn () => dispatch($job->delay($delay > 0 ? $delay : null)));
    }

    /** Pedido no painel: recomeça a contagem de tentativas e continua do passo que faltou. */
    public function retry(BitrixExport $export): void
    {
        $export->update(['status' => BitrixExport::PENDING, 'attempts' => 0, 'error' => null, 'next_attempt_at' => now()]);
        $this->dispatch($export);
    }

    /** Envios cujo job se perdeu (fila fora do ar, processo morto no meio). */
    public function sweep(): int
    {
        $lost = BitrixExport::query()->where('status', BitrixExport::PENDING)->where('next_attempt_at', '<', now()->subMinutes(10))->limit(50)->get();
        foreach ($lost as $export) {
            $export->update(['next_attempt_at' => now()]);
            $this->dispatch($export);
        }

        return $lost->count();
    }
}
