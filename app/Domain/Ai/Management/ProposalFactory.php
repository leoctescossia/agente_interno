<?php

namespace App\Domain\Ai\Management;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Workflows\Graph;
use App\Domain\Ai\Workflows\GraphValidator;
use App\Domain\Ai\Workflows\Models\Workflow;
use Illuminate\Support\Collection;

/** Valida uma proposta vinda do gerente e a transforma em atributos de ManagementProposal (ou no motivo da recusa). */
final class ProposalFactory
{
    /**
     * @param  array<string, mixed>  $item
     * @param  list<string>  $permissions
     * @param  Collection<string, Agent>  $agentsByKey  agentes de atendimento sob o gerente
     * @param  array<string, ProviderModel>  $refs
     * @param  array<string, mixed>  $params
     * @return array{kind: string, target_agent_id: string|null, title: string, rationale: string, payload: array<string, mixed>, before: array<string, mixed>|null}|string
     */
    public static function make(array $item, array $permissions, Collection $agentsByKey, array $refs, array $params, ?string $managerId = null): array|string
    {
        $kind = (string) ($item['tipo'] ?? '');
        if (! in_array($kind, ManagementProposal::kindsFor($permissions), true)) {
            return "tipo `$kind` não permitido para este agente";
        }
        $title = mb_substr(trim((string) ($item['titulo'] ?? '')), 0, 200);
        $rationale = mb_substr(trim((string) ($item['motivo'] ?? '')), 0, 4000);
        if ($title === '' || $rationale === '') {
            return 'proposta sem título ou motivo';
        }
        $text = fn (string $key, int $max) => mb_substr(trim((string) ($item[$key] ?? '')), 0, $max);
        $agent = is_string($item['agente'] ?? null) ? $agentsByKey->get($item['agente']) : null;
        $published = $agent?->publishedVersion;
        $base = ['kind' => $kind, 'title' => $title, 'rationale' => $rationale, 'target_agent_id' => null, 'before' => null];

        switch ($kind) {
            case ManagementProposal::PROMPT:
                $prompt = $text('novo_prompt', 60000);
                if ($agent === null || $published === null) {
                    return 'agente de atendimento inválido ou não publicado';
                }
                if ($prompt === '' || $prompt === trim($published->prompt)) {
                    return 'novo prompt vazio ou igual ao atual';
                }

                return [...$base, 'target_agent_id' => $agent->id, 'payload' => ['prompt' => $prompt],
                    'before' => ['version_id' => $published->id, 'version' => $published->version, 'prompt' => $published->prompt]];

            case ManagementProposal::MODEL:
                if ($agent === null || $published === null) {
                    return 'agente de atendimento inválido ou não publicado';
                }
                $model = $refs[(string) ($item['modelo'] ?? '')] ?? null;
                $fallbackRef = $item['contingencia'] ?? null;
                $fallback = is_string($fallbackRef) && $fallbackRef !== '' ? ($refs[$fallbackRef] ?? false) : null;
                if ($model === null || $fallback === false) {
                    return 'referência de modelo inválida';
                }
                if ($model->id === $published->provider_model_id && ($fallback === null || $fallback->id === $published->fallback_model_id)) {
                    return 'o agente já usa este modelo';
                }
                if ($published->tools !== [] && ! $model->caps()->tools) {
                    return 'o modelo não aceita as ferramentas que o agente usa';
                }
                if ($fallback !== null && $fallback->id === $model->id) {
                    return 'contingência igual ao principal';
                }
                $current = ProviderModel::query()->whereIn('id', array_filter([$published->provider_model_id, $published->fallback_model_id]))->get()->keyBy('id');

                return [...$base, 'target_agent_id' => $agent->id,
                    'payload' => ['provider_model_id' => $model->id, 'model_label' => $model->label, 'preco' => self::price($model), 'fallback_model_id' => $fallback?->id, 'fallback_label' => $fallback?->label],
                    'before' => ['version_id' => $published->id, 'version' => $published->version, 'provider_model_id' => $published->provider_model_id,
                        'model_label' => $current->get($published->provider_model_id)?->label, 'preco' => self::price($current->get($published->provider_model_id)), 'fallback_model_id' => $published->fallback_model_id,
                        'fallback_label' => $published->fallback_model_id !== null ? $current->get($published->fallback_model_id)?->label : null]];

            case ManagementProposal::KNOWLEDGE:
                $docTitle = $text('documento_titulo', 200);
                $content = $text('documento_conteudo', 20000);
                $category = strtolower($text('documento_categoria', 60));
                if ($docTitle === '' || $content === '') {
                    return 'item da base sem título ou conteúdo';
                }
                if (preg_match('/^[a-z0-9_]+(:[a-z0-9_]+)?$/', $category) !== 1) {
                    $category = 'geral';
                }

                return [...$base, 'target_agent_id' => $agent?->id, 'payload' => ['title' => $docTitle, 'category' => $category, 'content' => $content]];

            case ManagementProposal::PARAMETER:
                $key = (string) ($item['parametro'] ?? '');
                $raw = trim((string) ($item['valor'] ?? ''));
                if (! in_array($key, ManagementProposal::PARAMETERS, true)) {
                    return "parâmetro `$key` não pode ser proposto";
                }
                if (! is_numeric($raw)) {
                    return 'valor do parâmetro precisa ser um número';
                }
                $value = str_contains($raw, '.') ? (float) $raw : (int) $raw;
                if ($value < 0 || $value == ($params[$key] ?? null)) {
                    return 'valor inválido ou igual ao atual';
                }

                return [...$base, 'payload' => ['parametro' => $key, 'valor' => $value], 'before' => ['valor' => $params[$key] ?? null]];

            case ManagementProposal::ACTIVATE_FLOW:
                $flow = is_string($item['fluxo_id'] ?? null) ? Workflow::query()->whereNull('archived_at')->find($item['fluxo_id']) : null;
                if ($flow === null || $managerId === null || $flow->managed_by_agent_id !== $managerId) {
                    return 'fluxo inexistente ou que não é deste gerente';
                }
                if ($flow->active) {
                    return 'o fluxo já está ativo';
                }
                if (app(GraphValidator::class)->problems(Graph::fromArray($flow->graph)) !== []) {
                    return 'o fluxo ainda tem problemas que impedem publicar';
                }
                $active = Workflow::query()->where('active', true)->first();

                return [...$base, 'payload' => ['workflow_id' => $flow->id, 'nome' => $flow->name, 'graph_sha' => self::graphSha($flow->graph)],
                    'before' => ['workflow_id' => $active?->id, 'nome' => $active?->name, 'version_id' => $active?->published_version_id]];

            case ManagementProposal::FLOW:
                $description = $text('descricao', 8000);
                if ($description === '') {
                    return 'proposta de fluxo sem descrição';
                }

                return [...$base, 'target_agent_id' => $agent?->id, 'payload' => ['descricao' => $description]];
        }

        return "tipo `$kind` desconhecido";
    }

    /** @return array{entrada: int, saida: int}|null micro-dólares por milhão de tokens */
    private static function price(?ProviderModel $model): ?array
    {
        return $model !== null && $model->hasPrice() ? ['entrada' => (int) $model->input_per_mtok_micros, 'saida' => (int) $model->output_per_mtok_micros] : null;
    }

    /** @param array<string, mixed> $graph */
    public static function graphSha(array $graph): string
    {
        return hash('sha256', (string) json_encode(Graph::fromArray($graph)->toArray()));
    }
}
