<?php

namespace App\Domain\Flow;

use App\Domain\Flow\Models\FlowParameter;
use App\Domain\Flow\Models\FlowVersion;

/**
 * Resolve os parâmetros de um turno. Precedência (a última vence):
 *   padrões do núcleo (config) → padrões declarados no fluxo → valor do tenant (sem fluxo) → valor do tenant para o fluxo.
 */
final class ParameterResolver
{
    public function snapshot(FlowVersion $version): ParameterSnapshot
    {
        /** @var array<string, mixed> $values */
        $values = config('ane.flow.core_parameters');

        foreach ($version->flow()->parameters() as $key => $definition) {
            $values[$key] = $definition['padrao'];
        }

        $overrides = FlowParameter::query()
            ->where(fn ($q) => $q->whereNull('flow_definition_id')->orWhere('flow_definition_id', $version->flow_definition_id))
            ->orderByRaw('flow_definition_id IS NOT NULL') // do tenant inteiro primeiro, do fluxo por último
            ->get();

        foreach ($overrides as $override) {
            $values[$override->key] = $override->value;
        }

        return new ParameterSnapshot($values);
    }
}
