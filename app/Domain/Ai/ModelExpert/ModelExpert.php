<?php

namespace App\Domain\Ai\ModelExpert;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Management\Manager;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Management\Models\ManagementReport;
use App\Domain\Ai\Management\ProposalFactory;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Llm\LlmException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Especialista em modelos de IA (D-161). Periodicamente confere o modelo de todos os agentes: primeiro
 * as regras do sistema (ModelChecks), depois o julgamento dele sobre qualidade e custo para o papel de cada um.
 * Escreve um relatório em Gestão e propõe trocas de modelo, que só valem depois que uma pessoa aprova.
 */
final class ModelExpert
{
    public function __construct(private readonly ChatGateway $gateway, private readonly ModelChecks $checks) {}

    /** @param string|null $request pedido da pessoa responsável (verificação manual) */
    public function run(Agent $expert, string $trigger, ?Carbon $now = null, ?string $request = null): ?ManagementReport
    {
        $version = $expert->publishedVersion;
        if ($version === null) {
            return null;
        }
        $now ??= now();
        $settings = Agent::supervisionSettings($version->settings);
        $start = Manager::periodStart($trigger, $now);
        $base = ['manager_id' => $expert->id, 'manager_version_id' => $version->id, 'trigger' => $trigger, 'period_start' => $start, 'period_end' => $now];

        $agents = Agent::query()->active()->with('publishedVersion')->orderBy('kind')->orderBy('name')->get();
        $all = ProviderModel::query()->with('connection')->get()->keyBy('id');
        $found = $this->checks->inspect($agents->toBase(), $all, $start, $now);
        $refs = [];
        foreach ($all->where('enabled', true)->sortBy('label')->values() as $i => $m) {
            $refs['m'.($i + 1)] = $m;
        }
        $stats = ['verificacao' => $this->summary($found, []), 'resumo' => self::count($this->summary($found, []))];
        $ask = $request !== null && trim($request) !== '' ? mb_substr(trim($request), 0, 4000) : null;
        if ($ask !== null) {
            $stats['pedido'] = $ask;
        }

        $model = $all->get((string) $version->provider_model_id);
        if ($model === null || ! $model->enabled) {
            return ManagementReport::create([...$base, 'status' => 'falhou', 'stats' => $stats, 'error' => 'O modelo do especialista não está habilitado. A conferência do sistema está abaixo.']);
        }

        $keys = array_values(array_map(fn (Agent $a) => $a->key, $agents->all()));
        try {
            [$output, $cost, $latency] = $this->ask($expert, $version, $model, $settings['sugerir_modelo'], $found, $refs, $keys, $start, $now, $ask);
        } catch (LlmException $e) {
            return ManagementReport::create([...$base, 'status' => 'falhou', 'stats' => $stats, 'model_label' => $model->label, 'error' => mb_substr($e->getMessage(), 0, 2000)]);
        }

        $rows = $this->summary($found, $output['avaliacoes']);
        $stats = [...$stats, 'verificacao' => $rows, 'resumo' => self::count($rows)];

        return DB::transaction(function () use ($base, $output, $cost, $latency, $model, $expert, $settings, $stats, $refs, $agents, $trigger): ManagementReport {
            $report = ManagementReport::create([...$base, 'status' => 'ok', 'content' => $output['relatorio'], 'stats' => $stats,
                'model_label' => $model->label, 'cost_micros' => $cost, 'latency_ms' => $latency]);
            if (! $settings['sugerir_modelo']) {
                return $report;
            }

            $discarded = [];
            $byKey = $agents->keyBy('key');
            foreach ($output['propostas'] as $item) {
                $reason = $this->validate($item, $byKey, $refs, $expert, $trigger);
                if (is_string($reason)) {
                    $discarded[] = ['titulo' => (string) ($item['titulo'] ?? ''), 'motivo' => $reason];

                    continue;
                }
                ManagementProposal::create([...$reason, 'manager_id' => $expert->id, 'report_id' => $report->id]);
            }
            if ($discarded !== []) {
                $report->forceFill(['stats' => [...$stats, 'propostas_descartadas' => $discarded]])->save();
            }

            return $report;
        });
    }

    /**
     * Mesmas regras das trocas de modelo do gerente e do supervisor, mais a conferência do modelo proposto.
     *
     * @param  array<string, mixed>  $item
     * @param  Collection<string, Agent>  $byKey
     * @param  array<string, ProviderModel>  $refs
     * @return array<string, mixed>|string
     */
    private function validate(array $item, Collection $byKey, array $refs, Agent $expert, string $trigger): array|string
    {
        $proposal = ProposalFactory::make([...$item, 'tipo' => ManagementProposal::MODEL], [ManagementProposal::MODEL], $byKey, $refs, [], $expert->id);
        if (is_string($proposal)) {
            return $proposal;
        }
        $agent = $byKey->get((string) $item['agente']);
        $candidate = $refs[(string) $item['modelo']];
        if ($agent?->publishedVersion === null) {
            return 'agente inválido ou não publicado';
        }
        foreach ($this->checks->modelProblems($agent, $agent->publishedVersion, $candidate) as $problem) {
            if ($problem['nivel'] === ModelChecks::SEVERE) {
                return 'o modelo proposto também tem problema grave: '.$problem['texto'];
            }
        }
        $same = fn () => ManagementProposal::query()->where('kind', ManagementProposal::MODEL)->where('target_agent_id', $agent->id);
        if ($same()->where('status', ManagementProposal::PENDING)->exists()) {
            return 'já existe uma troca de modelo pendente para este agente';
        }
        // Não insiste: modelo recusado espera 30 dias e uma troca feita ganha 3 dias (fora de um pedido manual).
        if ($trigger !== ManagementReport::MANUAL) {
            if ($same()->where('status', ManagementProposal::REJECTED)->where('decided_at', '>=', now()->subDays(30))->where('payload->provider_model_id', $candidate->id)->exists()) {
                return 'este modelo foi recusado para este agente nos últimos 30 dias';
            }
            if ($same()->where('status', ManagementProposal::APPLIED)->where('decided_at', '>=', now()->subDays(3))->exists()) {
                return 'o modelo deste agente foi trocado há menos de 3 dias';
            }
        }

        return $proposal;
    }

    /**
     * @param  list<array<string, mixed>>  $found
     * @param  array<string, ProviderModel>  $refs
     * @param  list<string>  $keys
     * @return array{0: array{relatorio: string, avaliacoes: array<string, array{situacao: string, comentario: string}>, propostas: list<array<string, mixed>>}, 1: int, 2: int}
     *
     * @throws LlmException
     */
    private function ask(Agent $expert, AgentVersion $version, ProviderModel $model, bool $canPropose, array $found, array $refs, array $keys,
        Carbon $start, Carbon $now, ?string $ask): array
    {
        $request = new ChatRequest(
            system: trim($version->prompt)."\n\n".ModelExpertContract::instructions($canPropose),
            messages: [ChatMessage::user($this->brief($found, $refs, $start, $now, $ask))],
            outputSchema: ModelExpertContract::schema($keys, array_keys($refs)),
            schemaName: 'verificacao_modelos',
            effort: ! $model->caps()->effort ? null : match ($version->effort) {
                'low' => 'low', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max', default => 'medium',
            },
            showReasoning: false,
            maxOutputTokens: max(8000, $version->max_output_tokens),
            cacheKey: 'modelos:'.$version->id,
        );
        $context = new ChatCallContext('gestao:'.$expert->key, 'gestao');
        $cost = $latency = 0;
        $retries = 1;
        while (true) {
            $result = $this->gateway->chat($model, $request, $context);
            $cost += (int) $result->costMicros;
            $latency += $result->latencyMs;
            $parsed = ModelExpertContract::parse($result->json(), $keys);
            if (is_array($parsed)) {
                return [$parsed, $cost, $latency];
            }
            if ($retries-- <= 0) {
                throw new LlmException("O especialista não seguiu o formato: $parsed", retryable: false, invalidOutput: true);
            }
            $request = $request->withMessages([...$request->messages, $result->asMessage(),
                ChatMessage::user("Sua resposta não seguiu o formato: $parsed Responda de novo, só com o objeto JSON.")]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $found
     * @param  array<string, ProviderModel>  $refs
     */
    private function brief(array $found, array $refs, Carbon $start, Carbon $now, ?string $ask): string
    {
        $refOf = fn (?string $id) => $id === null ? null : (array_search($id, array_map(fn (ProviderModel $m) => $m->id, $refs), true) ?: null);
        $usd = fn (int $micros) => sprintf('US$ %.4f', $micros / 1e6);
        $out = ['# Período do uso', "De {$start->format('d/m/Y H:i')} a {$now->format('d/m/Y H:i')}."];
        if ($ask !== null) {
            $out = [...$out, '', '# Pedido da pessoa responsável (atenda nesta verificação)', $ask];
        }

        $out = [...$out, '', '# Modelos habilitados (use a referência, ex.: `m1`)'];
        $users = collect($found)->countBy(fn (array $f) => (string) $f['version']->provider_model_id);
        foreach ($refs as $ref => $m) {
            $price = $m->hasPrice() ? sprintf('US$ %.2f / %.2f por milhão (entrada/saída)', $m->input_per_mtok_micros / 1e6, $m->output_per_mtok_micros / 1e6) : 'sem preço';
            $caps = implode(', ', array_keys(array_filter($m->capabilities))) ?: 'nenhuma';
            $limits = ($m->context_window !== null ? " · contexto {$m->context_window}" : '').($m->max_output_tokens !== null ? " · saída até {$m->max_output_tokens}" : '');
            $state = ! $m->available ? ' · SUMIU DO PROVEDOR' : ($m->connection->status === 'error' ? ' · CONEXÃO COM ERRO' : '');
            $out[] = "- `$ref`: {$m->label} (`{$m->model}`, {$m->connection->name}/{$m->connection->type->value}) — $price — capacidades: $caps$limits$state — usado por ".($users[$m->id] ?? 0).' agente(s)';
        }

        $out = [...$out, '', '# Agentes (o que o sistema conferiu e o uso no período)'];
        foreach ($found as $f) {
            /** @var Agent $agent */
            $agent = $f['agent'];
            /** @var AgentVersion $version */
            $version = $f['version'];
            $level = $agent->isSupervisor() ? Agent::supervisionSettings($version->settings)['nivel'] : 'atendimento';
            $main = $refOf($version->provider_model_id);
            $fallback = $refOf($version->fallback_model_id);
            $use = $f['uso'];
            $out[] = "## {$agent->name} (`{$agent->key}`) — $level".($f['publicado'] ? '' : ' (não publicado)');
            if ($agent->role !== '') {
                $out[] = "Papel: {$agent->role}";
            }
            $out[] = 'Modelo: '.($main !== null ? "`$main` ({$f['modelo']})" : ($f['modelo'] ?? 'nenhum'))
                .' · contingência: '.($fallback !== null ? "`$fallback` ({$f['contingencia']})" : ($f['contingencia'] ?? 'nenhuma'))
                .' · esforço: '.($version->effort ?? 'padrão').' · teto de saída: '.$version->max_output_tokens
                .' · ferramentas: '.($version->tools !== [] ? implode(', ', $version->tools) : 'nenhuma')
                .' · prompt ~'.(int) ceil(mb_strlen($version->prompt) / 4).' tokens';
            $out[] = $use['chamadas'] === 0 ? 'Uso no período: nenhuma chamada.'
                : "Uso no período: {$use['chamadas']} chamadas, {$use['erros']} com erro, latência média {$use['latencia_media_ms']} ms (máx. {$use['latencia_max_ms']}),"
                    ." entrada média {$use['entrada_media']} tokens, saída média {$use['saida_media']}, custo {$usd($use['custo_micros'])}.";
            foreach ($f['problemas'] as $p) {
                $out[] = "- [{$p['nivel']}] {$p['texto']}";
            }
        }

        $recent = ManagementProposal::query()->where('kind', ManagementProposal::MODEL)->whereIn('status', [ManagementProposal::PENDING, ManagementProposal::REJECTED, ManagementProposal::APPLIED])
            ->where('created_at', '>=', $now->copy()->subDays(30))->with('targetAgent')->latest()->limit(20)->get();
        if ($recent->isNotEmpty()) {
            $out = [...$out, '', '# Trocas de modelo recentes (não repita as pendentes; aprenda com as recusadas)'];
            foreach ($recent as $p) {
                $out[] = "- [{$p->status}] {$p->targetAgent?->name}: ".($p->before['model_label'] ?? '?').' → '.($p->payload['model_label'] ?? '?')
                    .($p->decision_note !== null ? " — motivo da recusa: {$p->decision_note}" : '');
            }
        }

        return implode("\n", $out);
    }

    /**
     * Linhas da verificação para a tela: o que o sistema achou, com a avaliação do especialista por cima.
     *
     * @param  list<array<string, mixed>>  $found
     * @param  array<string, array{situacao: string, comentario: string}>  $verdicts
     * @return list<array<string, mixed>>
     */
    private function summary(array $found, array $verdicts): array
    {
        return array_map(function (array $f) use ($verdicts): array {
            /** @var Agent $agent */
            $agent = $f['agent'];
            $verdict = $verdicts[$agent->key] ?? null;
            $situation = $verdict !== null && ModelChecks::rank($verdict['situacao']) > ModelChecks::rank($f['situacao']) ? $verdict['situacao'] : $f['situacao'];

            return [
                'agente' => $agent->key,
                'agent_id' => $agent->id,
                'nome' => $agent->name,
                'nivel' => $agent->isSupervisor() ? Agent::supervisionSettings($f['version']->settings)['nivel'] : 'atendimento',
                'modelo' => $f['modelo'],
                'contingencia' => $f['contingencia'],
                'situacao' => $situation,
                'problemas' => $f['problemas'],
                'comentario' => $verdict['comentario'] ?? null,
                'chamadas' => $f['uso']['chamadas'],
                'erros' => $f['uso']['erros'],
                'custo_micros' => $f['uso']['custo_micros'],
            ];
        }, $found);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private static function count(array $rows): array
    {
        $out = [ModelChecks::OK => 0, ModelChecks::ATTENTION => 0, ModelChecks::SEVERE => 0];
        foreach ($rows as $row) {
            $out[$row['situacao']]++;
        }

        return $out;
    }
}
