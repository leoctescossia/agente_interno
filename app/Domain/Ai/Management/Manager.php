<?php

namespace App\Domain\Ai\Management;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatTool;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Management\Models\ManagementReport;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Knowledge\Tools\KnowledgeSearchTool;
use App\Domain\Knowledge\Tools\ToolContext;
use App\Domain\Knowledge\Tools\ToolRunner;
use App\Domain\Llm\LlmException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Um gerente analisa a operação de um período (D-121): o trabalho dos supervisores dele e dos agentes
 * de atendimento que eles supervisionam. Escreve um relatório, dá retornos aos supervisores e propõe
 * mudanças no sistema, que ficam pendentes até uma pessoa aprovar.
 */
final class Manager
{
    private const MAX_TOOL_ROUNDS = 3;

    /** Com `editar_fluxos`, o gerente lê e salva fluxos em várias rodadas (D-124). */
    private const MAX_TOOL_ROUNDS_EDITING = 12;

    private const MAX_REVIEWS = 30;

    public function __construct(
        private readonly ChatGateway $gateway,
        private readonly ToolRunner $tools,
        private readonly WorkflowRepository $workflows,
        private readonly ManagerFlowTools $flowTools,
    ) {}

    /** Período analisado por gatilho. */
    public static function periodStart(string $trigger, Carbon $now): Carbon
    {
        return $trigger === ManagementReport::DAILY ? $now->copy()->subDay() : $now->copy()->subDays(7);
    }

    /**
     * Agentes de atendimento sob um gerente (os supervisionados pelos supervisores dele), por id.
     *
     * @param  list<string>  $supervisorIds
     * @return Collection<string, Agent>
     */
    public static function serviceAgentsUnder(array $supervisorIds): Collection
    {
        $ids = [];
        foreach (Agent::query()->active()->whereIn('id', $supervisorIds)->with('publishedVersion')->get() as $supervisor) {
            $ids = [...$ids, ...Agent::supervisionSettings($supervisor->publishedVersion->settings ?? $supervisor->settings)['supervisiona']];
        }

        return Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->whereIn('id', array_unique($ids))
            ->with(['publishedVersion', 'model'])->orderBy('name')->get()->keyBy('id');
    }

    /** @param string|null $request pedido da pessoa responsável (relatório manual) */
    public function run(Agent $manager, string $trigger, ?string $focusAgentId = null, ?Carbon $now = null, ?string $request = null): ?ManagementReport
    {
        $version = $manager->publishedVersion;
        if ($version === null) {
            return null;
        }
        $now ??= now();
        $settings = Agent::supervisionSettings($version->settings);
        $start = self::periodStart($trigger, $now);
        $supervisors = Agent::query()->active()->whereIn('id', $settings['supervisiona'])->orderBy('name')->get()->keyBy('id');
        $agents = self::serviceAgentsUnder($settings['supervisiona']);
        $base = ['manager_id' => $manager->id, 'manager_version_id' => $version->id, 'trigger' => $trigger,
            'focus_agent_id' => $focusAgentId, 'period_start' => $start, 'period_end' => $now];

        $model = ProviderModel::query()->with('connection')->where('enabled', true)->find($version->provider_model_id);
        if ($model === null) {
            return ManagementReport::create([...$base, 'status' => 'falhou', 'error' => 'O modelo do gerente não está habilitado.']);
        }

        $models = ProviderModel::query()->with('connection')->where('enabled', true)->orderBy('label')->get()->values();
        $refs = [];
        foreach ($models as $i => $m) {
            $refs['m'.($i + 1)] = $m;
        }
        $params = $this->workflows->parameters($this->workflows->activeVersion());
        $stats = $this->stats($supervisors, $agents, $start, $now);
        if ($request !== null && trim($request) !== '') {
            $stats['pedido'] = mb_substr(trim($request), 0, 4000);
        }

        try {
            [$output, $cost, $latency] = $this->ask($manager, $version, $model, $settings, $supervisors, $agents, $refs, $params->values, $stats, $start, $now, $focusAgentId, $stats['pedido'] ?? null);
        } catch (LlmException $e) {
            return ManagementReport::create([...$base, 'status' => 'falhou', 'model_label' => $model->label, 'error' => mb_substr($e->getMessage(), 0, 2000)]);
        }

        return DB::transaction(function () use ($base, $output, $cost, $latency, $model, $manager, $supervisors, $agents, $refs, $params, $settings, $stats): ManagementReport {
            $discarded = [];
            $report = ManagementReport::create([...$base, 'status' => 'ok', 'content' => $output['relatorio'], 'stats' => $stats,
                'model_label' => $model->label, 'cost_micros' => $cost, 'latency_ms' => $latency]);

            $byKey = $supervisors->keyBy('key');
            foreach ($output['retornos_supervisores'] as $feedback) {
                $target = $byKey->get($feedback['supervisor']);
                if ($target !== null) {
                    AgentFeedback::create(['agent_id' => $target->id, 'from_agent_id' => $manager->id, 'kind' => $feedback['tipo'], 'text' => $feedback['texto'],
                        'active' => in_array($feedback['tipo'], AgentFeedback::GUIDING, true)]);
                }
            }

            foreach ($output['propostas'] as $item) {
                $proposal = ProposalFactory::make($item, $settings['permissoes'], $agents->keyBy('key'), $refs, $params->values, $manager->id);
                if (is_string($proposal)) {
                    $discarded[] = ['titulo' => $item['titulo'] ?? '', 'motivo' => $proposal];

                    continue;
                }
                $duplicate = ManagementProposal::query()->where('status', ManagementProposal::PENDING)->where('kind', $proposal['kind'])
                    ->where('target_agent_id', $proposal['target_agent_id'])
                    ->when($proposal['kind'] === ManagementProposal::PARAMETER, fn ($q) => $q->where('payload->parametro', $proposal['payload']['parametro']))
                    ->exists();
                if ($duplicate && $proposal['kind'] !== ManagementProposal::KNOWLEDGE && $proposal['kind'] !== ManagementProposal::FLOW) {
                    $discarded[] = ['titulo' => $proposal['title'], 'motivo' => 'já existe uma proposta pendente igual'];

                    continue;
                }
                ManagementProposal::create([...$proposal, 'manager_id' => $manager->id, 'report_id' => $report->id]);
            }
            if ($discarded !== []) {
                $report->forceFill(['stats' => [...$stats, 'propostas_descartadas' => $discarded]])->save();
            }

            return $report;
        });
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  Collection<string, Agent>  $supervisors
     * @param  Collection<string, Agent>  $agents
     * @param  array<string, ProviderModel>  $refs
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $stats
     * @return array{0: array{relatorio: string, retornos_supervisores: list<array{supervisor: string, tipo: string, texto: string}>, propostas: list<array<string, mixed>>}, 1: int, 2: int}
     *
     * @throws LlmException
     */
    private function ask(Agent $manager, AgentVersion $version, ProviderModel $model, array $settings, Collection $supervisors, Collection $agents,
        array $refs, array $params, array $stats, Carbon $start, Carbon $now, ?string $focusAgentId, ?string $ask = null): array
    {
        $editing = in_array('editar_fluxos', $settings['permissoes'], true);
        $tools = $model->caps()->tools ? $this->toolset($manager, $version, $editing) : [];
        $supervisorKeys = array_values(array_map(fn (Agent $s) => $s->key, $supervisors->all()));
        $request = new ChatRequest(
            system: trim($version->prompt)."\n\n".ManagementContract::instructions($settings['permissoes']),
            messages: [ChatMessage::user($this->brief($manager, $settings, $supervisors, $agents, $refs, $params, $stats, $start, $now, $focusAgentId, $ask))],
            tools: array_values(array_map(fn (array $t) => $t['tool'], $tools)),
            outputSchema: ManagementContract::schema($settings['permissoes'], $supervisorKeys),
            schemaName: 'relatorio_gerente',
            effort: ! $model->caps()->effort ? null : match ($version->effort) {
                'low' => 'low', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max', default => 'medium',
            },
            showReasoning: false,
            maxOutputTokens: max(8000, $version->max_output_tokens),
            cacheKey: 'gerente:'.$version->id,
        );
        $context = new ChatCallContext('gestao:'.$manager->key, 'gestao');
        $cost = $latency = 0;
        $rounds = $editing ? self::MAX_TOOL_ROUNDS_EDITING : self::MAX_TOOL_ROUNDS;
        $retries = 1;

        while (true) {
            $result = $this->gateway->chat($model, $request, $context);
            $cost += (int) $result->costMicros;
            $latency += $result->latencyMs;

            if ($result->toolCalls !== [] && $rounds-- > 0) {
                $messages = [...$request->messages, $result->asMessage()];
                foreach ($result->toolCalls as $call) {
                    $handler = $tools[$call->name]['run'] ?? null;
                    $out = $handler !== null ? $handler($call->arguments) : ['erro' => 'ferramenta indisponível'];
                    $messages[] = ChatMessage::toolResult($call->id, (string) json_encode($out, JSON_UNESCAPED_UNICODE), isset($out['erro']));
                }
                $request = $request->withMessages($messages);

                continue;
            }

            $parsed = ManagementContract::parse($result->json(), $supervisorKeys);
            if (is_array($parsed)) {
                return [$parsed, $cost, $latency];
            }
            if ($retries-- <= 0) {
                throw new LlmException("O gerente não seguiu o formato: $parsed", retryable: false, invalidOutput: true);
            }
            $request = $request->withMessages([...$request->messages, $result->asMessage(),
                ChatMessage::user("Sua resposta não seguiu o formato: $parsed Responda de novo, só com o objeto JSON.")]);
        }
    }

    /** @return array<string, array{tool: ChatTool, run: \Closure(array<string, mixed>): array<string, mixed>}> */
    private function toolset(Agent $manager, AgentVersion $version, bool $editing): array
    {
        $tools = [];
        if ($editing) {
            $tools['ver_fluxo'] = [
                'tool' => new ChatTool('ver_fluxo', 'Lista os fluxos e devolve o JSON completo de um deles (o ativo, se `fluxo_id` vier vazio), com os problemas que impedem publicar.', [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['fluxo_id'],
                    'properties' => ['fluxo_id' => ['type' => ['string', 'null'], 'description' => 'id do fluxo; null = o ativo']],
                ]),
                'run' => fn (array $input): array => $this->flowTools->view($manager, is_string($input['fluxo_id'] ?? null) ? $input['fluxo_id'] : null),
            ];
            $tools['salvar_fluxo'] = [
                'tool' => new ChatTool('salvar_fluxo', 'Cria um fluxo seu (fluxo_id null) ou substitui o rascunho de um fluxo seu que não está ativo. Devolve os problemas que impedem publicar.', [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['fluxo_id', 'nome', 'grafo'],
                    'properties' => [
                        'fluxo_id' => ['type' => ['string', 'null'], 'description' => 'id de um fluxo seu; null cria um novo'],
                        'nome' => ['type' => 'string'],
                        'grafo' => ['type' => 'string', 'description' => 'JSON do fluxo completo: {nodes, edges, stages, fields, params}, no mesmo formato de ver_fluxo'],
                    ],
                ]),
                'run' => fn (array $input): array => $this->flowTools->save($manager, is_string($input['fluxo_id'] ?? null) ? $input['fluxo_id'] : null,
                    (string) ($input['nome'] ?? ''), is_array($input['grafo'] ?? null) ? (string) json_encode($input['grafo']) : (string) ($input['grafo'] ?? '')),
            ];
        }
        if (! in_array('base_conhecimento', $version->tools, true)) {
            return $tools;
        }
        $snapshot = $this->workflows->parameters($this->workflows->activeVersion());
        $context = new ToolContext($snapshot);

        return [...$tools, 'base_conhecimento' => [
            'tool' => new ChatTool('base_conhecimento', 'Busca trechos aprovados da base de conhecimento, para ver o que já existe antes de propor um item novo.', [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['consulta'],
                'properties' => ['consulta' => ['type' => 'string', 'description' => 'O que procurar, em poucas palavras.']],
            ]),
            'run' => function (array $input) use ($context): array {
                $result = $this->tools->run(KnowledgeSearchTool::NAME, ['consulta' => mb_substr((string) ($input['consulta'] ?? ''), 0, 1000), 'categorias' => null], $context);

                return $result->ok ? $result->output : ['erro' => $result->error];
            },
        ]];
    }

    /**
     * @param  Collection<string, Agent>  $supervisors
     * @param  Collection<string, Agent>  $agents
     * @return array<string, mixed>
     */
    private function stats(Collection $supervisors, Collection $agents, Carbon $start, Carbon $now): array
    {
        $reviews = SupervisionReview::query()->whereIn('supervisor_id', $supervisors->keys())->whereBetween('created_at', [$start, $now])->get();
        $feedbacks = AgentFeedback::query()->whereIn('agent_id', $agents->keys())->whereBetween('created_at', [$start, $now])->get();
        $out = [
            'revisoes' => $reviews->where('status', SupervisionReview::OK)->count(),
            'falhas_de_revisao' => $reviews->where('status', SupervisionReview::FAILED)->count(),
            'nota_media' => ($avg = $reviews->whereNotNull('score')->avg('score')) !== null ? round((float) $avg, 1) : null,
            'avaliacoes' => ['ok' => $reviews->where('verdict', 'ok')->count(), 'ajustar' => $reviews->where('verdict', 'ajustar')->count(), 'grave' => $reviews->where('verdict', 'grave')->count()],
            'correcoes_enviadas' => $reviews->where('correction_status', SupervisionReview::CORRECTION_SENT)->count(),
            'agentes' => [],
        ];
        foreach ($agents as $agent) {
            $mine = $feedbacks->where('agent_id', $agent->id);
            $out['agentes'][$agent->key] = ['broncas' => $mine->where('kind', 'bronca')->count(), 'sugestoes' => $mine->where('kind', 'sugestao')->count(),
                'elogios' => $mine->where('kind', 'elogio')->count()];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  Collection<string, Agent>  $supervisors
     * @param  Collection<string, Agent>  $agents
     * @param  array<string, ProviderModel>  $refs
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $stats
     */
    private function brief(Agent $manager, array $settings, Collection $supervisors, Collection $agents, array $refs, array $params, array $stats,
        Carbon $start, Carbon $now, ?string $focusAgentId, ?string $ask = null): string
    {
        $out = ['# Período', "De {$start->format('d/m/Y H:i')} a {$now->format('d/m/Y H:i')}."];
        if ($ask !== null) {
            $out[] = '';
            $out[] = '# Pedido da pessoa responsável (atenda nesta análise)';
            $out[] = $ask;
        }
        if (in_array('editar_fluxos', $settings['permissoes'], true)) {
            $out[] = '';
            $out[] = '# Você pode criar e editar fluxos';
            $out[] = 'Use `ver_fluxo` para ler o fluxo ativo (ele é o modelo do formato) e `salvar_fluxo` para criar ou editar os SEUS fluxos. O ativo e os das pessoas são só leitura:'
                .' para mudar o ativo, salve uma cópia editada e proponha `ativar_fluxo`. Salve, leia os problemas devolvidos e corrija até não sobrar nenhum.';
            $out[] = 'Nós: gatilho (um só, início), agente (data.agent_id), condicao (regras), midia, conhecimento, transformar, validador, resposta (obrigatório, envia ao cliente).'
                .' Conexões (`edges`): type fluxo (segue), transferencia (agente passa a vez), consulta (agente consulta outro).';
            $out[] = 'Agentes de atendimento disponíveis para os nós:';
            foreach (Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->orderBy('name')->get() as $a) {
                $out[] = "- {$a->name} (`{$a->key}`): agent_id {$a->id}".($a->published_version_id === null ? ' (não publicado)' : '');
            }
        }
        $focus = $focusAgentId !== null ? $agents->get($focusAgentId) : null;
        if ($focus !== null) {
            $out[] = '';
            $out[] = "# Motivo desta análise: {$focus->name} (`{$focus->key}`) está repetindo erros";
            foreach (AgentFeedback::query()->where('agent_id', $focus->id)->where('kind', 'bronca')->where('created_at', '>=', $start)->with('fromAgent')->orderBy('created_at')->get() as $f) {
                $out[] = "- {$f->created_at->format('d/m H:i')} {$f->fromAgent->name}: {$f->text}";
            }
            $out[] = 'Descubra a causa (prompt, modelo, falta de informação na base, parâmetro) e proponha o que resolve.';
        }

        $out[] = '';
        $out[] = '# Números do período';
        $out[] = (string) json_encode($stats, JSON_UNESCAPED_UNICODE);

        $out[] = '';
        $out[] = '# Supervisores sob sua gestão';
        foreach ($supervisors as $supervisor) {
            $out[] = "- {$supervisor->name} (`{$supervisor->key}`): {$supervisor->role}";
        }

        $reviews = SupervisionReview::query()->whereIn('supervisor_id', $supervisors->keys())->whereBetween('created_at', [$start, $now])
            ->with(['supervisor', 'feedbacks.agent'])
            ->orderByRaw("CASE verdict WHEN 'grave' THEN 0 WHEN 'ajustar' THEN 1 ELSE 2 END")->orderByDesc('created_at')
            ->limit(self::MAX_REVIEWS)->get();
        $out[] = '';
        $out[] = '# Revisões dos supervisores (as mais graves primeiro; avalie também se foram justas)';
        if ($reviews->isEmpty()) {
            $out[] = '(nenhuma no período)';
        }
        foreach ($reviews as $review) {
            $line = "- [{$review->created_at->format('d/m H:i')}]".($review->test_chat_id !== null ? ' (conversa de teste)' : '')." {$review->supervisor->name}: ".($review->status === SupervisionReview::FAILED ? 'FALHOU' : "{$review->verdict}, nota {$review->score}").' — '.$review->summary;
            foreach ($review->feedbacks as $f) {
                $line .= "\n  · para {$f->agent->name} ({$f->kind}): {$f->text}";
            }
            if ($review->correction !== null) {
                $line .= "\n  · correção ao cliente ({$review->correction_status}): ".implode(' / ', $review->correction);
            }
            $out[] = $line;
        }

        $out[] = '';
        $out[] = '# Agentes de atendimento (supervisionados pela sua equipe)';
        foreach ($agents as $agent) {
            $published = $agent->publishedVersion;
            $model = $published !== null ? collect($refs)->search(fn (ProviderModel $m) => $m->id === $published->provider_model_id) : false;
            $out[] = "## {$agent->name} (`{$agent->key}`)";
            $out[] = "Papel: {$agent->role}";
            $out[] = 'Modelo atual: '.($model !== false ? "$model ({$refs[$model]->label})" : ($agent->model->label ?? '—'));
            $out[] = 'Prompt publicado:';
            $out[] = '"""';
            $out[] = mb_substr($published->prompt ?? $agent->prompt, 0, 8000);
            $out[] = '"""';
            $guidance = AgentFeedback::query()->where('agent_id', $agent->id)->where('active', true)->whereIn('kind', AgentFeedback::GUIDING)->latest()->limit(8)->pluck('text');
            if ($guidance->isNotEmpty()) {
                $out[] = 'Orientações ativas que ele recebeu: '.$guidance->map(fn ($t) => "\n- $t")->implode('');
            }
        }

        if (in_array('modelo', $settings['permissoes'], true)) {
            $out[] = '';
            $out[] = '# Modelos habilitados (use a referência, ex.: `m1`)';
            foreach ($refs as $ref => $m) {
                $price = $m->hasPrice() ? sprintf('US$ %.2f / %.2f por milhão (entrada/saída)', $m->input_per_mtok_micros / 1e6, $m->output_per_mtok_micros / 1e6) : 'sem preço';
                $caps = implode(', ', array_keys(array_filter($m->capabilities)));
                $out[] = "- `$ref`: {$m->label} ({$m->connection->name}) — $price — $caps";
            }
        }
        if (in_array('parametro', $settings['permissoes'], true)) {
            $out[] = '';
            $out[] = '# Parâmetros do fluxo ativo que você pode propor mudar';
            foreach (ManagementProposal::PARAMETERS as $key) {
                $out[] = "- `$key` = ".json_encode($params[$key] ?? null);
            }
        }
        if (in_array('fluxo', $settings['permissoes'], true) && ($active = $this->workflows->activeVersion()) !== null) {
            $graph = $active->toGraph();
            $names = Agent::query()->whereIn('id', $graph->agentIds())->pluck('name', 'id');
            $out[] = '';
            $out[] = "# Fluxo ativo ({$active->label()})";
            $out[] = 'Etapas: '.implode(', ', array_map(fn ($s) => $s['label'], $graph->stages()));
            foreach ($graph->toArray()['edges'] ?? [] as $edge) {
                $from = $graph->node((string) $edge['source']);
                $to = $graph->node((string) $edge['target']);
                $label = fn (?array $n) => $n === null ? '?' : ($n['type'] === 'agente' ? ($names[$n['data']['agent_id'] ?? ''] ?? 'agente') : $n['type']);
                $out[] = "- {$label($from)} → {$label($to)} (".($edge['type'] ?? 'fluxo').')';
            }
        }

        $pending = ManagementProposal::query()->whereIn('status', [ManagementProposal::PENDING, ManagementProposal::REJECTED])
            ->where('created_at', '>=', $now->copy()->subDays(30))->with('targetAgent')->latest()->limit(20)->get();
        if ($pending->isNotEmpty()) {
            $out[] = '';
            $out[] = '# Propostas recentes (não repita as pendentes; aprenda com as recusadas)';
            foreach ($pending as $p) {
                $out[] = "- [{$p->status}] {$p->kind}".($p->targetAgent !== null ? " para {$p->targetAgent->name}" : '').": {$p->title}"
                    .($p->decision_note !== null ? " — motivo da recusa: {$p->decision_note}" : '');
            }
        }

        $guidance = AgentFeedback::query()->where('from_agent_id', $manager->id)->where('active', true)->whereIn('agent_id', $supervisors->keys())->with('agent')->latest()->limit(10)->get();
        if ($guidance->isNotEmpty()) {
            $out[] = '';
            $out[] = '# Retornos seus aos supervisores que ainda valem';
            foreach ($guidance as $f) {
                $out[] = "- Para {$f->agent->name} ({$f->kind}): {$f->text}";
            }
        }

        return implode("\n", $out);
    }
}
