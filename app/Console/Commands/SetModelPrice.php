<?php

namespace App\Console\Commands;

use App\Domain\Llm\Models\ModelPrice;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

#[Signature('ane:llm:price {model} {input : USD por milhão de tokens de entrada} {cached : USD por Mtok de entrada em cache} {output : USD por Mtok de saída} {--from= : início da vigência (padrão: agora)}')]
#[Description('Cadastra o preço de um modelo, encerrando a vigência do preço anterior')]
final class SetModelPrice extends Command
{
    public function handle(): int
    {
        $from = $this->option('from') !== null ? Carbon::parse((string) $this->option('from')) : now();
        $micros = fn (string $arg) => (int) round((float) $this->argument($arg) * 1_000_000);

        DB::transaction(function () use ($from, $micros) {
            ModelPrice::query()->where('model', $this->argument('model'))->whereNull('valid_to')->where('valid_from', '<', $from)
                ->update(['valid_to' => $from]);
            ModelPrice::create([
                'model' => $this->argument('model'),
                'input_per_mtok_micros' => $micros('input'),
                'cached_input_per_mtok_micros' => $micros('cached'),
                'output_per_mtok_micros' => $micros('output'),
                'valid_from' => $from,
            ]);
        });

        $this->info('Preço cadastrado para '.$this->argument('model').' a partir de '.$from->toIso8601String());

        return self::SUCCESS;
    }
}
