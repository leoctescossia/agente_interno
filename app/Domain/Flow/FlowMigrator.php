<?php

namespace App\Domain\Flow;

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Memory\StateChange;
use App\Domain\Memory\StateRepository;
use App\Domain\Memory\StateWorkspace;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Migração EXPLÍCITA de conversas em andamento de uma versão de fluxo para outra,
 * com mapeamento de etapas validado antes de alterar qualquer conversa.
 */
final class FlowMigrator
{
    public function __construct(private readonly StateRepository $states) {}

    /**
     * Etapas da versão de origem sem mapeamento explícito usam o mesmo id, se ele existir no destino.
     *
     * @param  array<string, string>  $map  etapa_antiga => etapa_nova
     * @return array<string, string> mapeamento completo
     */
    public function plan(FlowVersion $from, FlowVersion $to, array $map): array
    {
        if ($from->flow_definition_id !== $to->flow_definition_id) {
            throw new InvalidArgumentException('As versões são de fluxos diferentes.');
        }

        $target = $to->flow();
        $full = [];
        $errors = [];
        foreach ($from->compiled['ordem_etapas'] as $old) {
            $new = $map[$old] ?? $old;
            if (! $target->hasStep($new)) {
                $errors[] = "etapa `$old` → `$new` não existe na versão {$to->number}";
            }
            $full[$old] = $new;
        }
        foreach (array_diff(array_keys($map), $from->compiled['ordem_etapas']) as $unknown) {
            $errors[] = "etapa `$unknown` não existe na versão {$from->number}";
        }
        if ($errors !== []) {
            throw new InvalidArgumentException("Mapeamento inválido:\n- ".implode("\n- ", $errors));
        }

        return $full;
    }

    /**
     * @param  array<string, string>  $map
     * @return int conversas migradas
     */
    public function migrate(FlowVersion $from, FlowVersion $to, array $map, ?string $actor = null): int
    {
        $full = $this->plan($from, $to, $map);
        $count = 0;

        Conversation::query()->where('flow_version_id', $from->id)->orderBy('id')
            ->each(function (Conversation $conversation) use ($from, $to, $full, $actor, &$count): void {
                DB::transaction(function () use ($conversation, $from, $to, $full, $actor, &$count): void {
                    $conversation = $conversation->lockForUpdateFresh();
                    if ($conversation->flow_version_id !== $from->id) {
                        return;
                    }

                    $state = $this->states->load($conversation);
                    $ws = new StateWorkspace($state);
                    $etapa = $state->etapa();
                    if ($etapa !== null) {
                        $ws->setCore('etapa', $full[$etapa] ?? $etapa, 'migracao', "versao {$from->number} → {$to->number}");
                    }
                    $ws->setCore('fluxo_versao', $to->number, 'migracao', "versao {$from->number} → {$to->number}");

                    $this->states->apply($conversation, new StateChange($ws->state(), $ws->mutations(), $state->version, $to->id), null, $actor);
                    $conversation->update(['flow_version_id' => $to->id]);
                    $count++;
                });
            });

        return $count;
    }
}
