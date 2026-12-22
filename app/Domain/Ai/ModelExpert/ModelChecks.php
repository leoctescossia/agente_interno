<?php

namespace App\Domain\Ai\ModelExpert;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\Models\LlmCall;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Conferência determinística do modelo de cada agente (D-161): o que o sistema sabe com certeza, sem
 * perguntar a um modelo. O especialista em modelos recebe este resultado e acrescenta o julgamento
 * (se o modelo é bom para o papel e o custo); as propostas dele passam pelas mesmas regras.
 */
final class ModelChecks
{
    public const SEVERE = 'grave';

    public const ATTENTION = 'atencao';

    public const INFO = 'info';

    public const OK = 'ok';

    private const RANK = [self::OK => 0, self::INFO => 1, self::ATTENTION => 2, self::SEVERE => 3];

    /** Mínimo de chamadas no período para a taxa de erro valer. */
    private const MIN_CALLS = 5;

    /** Parte do contexto do modelo que o prompt pode ocupar antes do aviso (sobra para histórico e resposta). */
    private const PROMPT_SHARE = 0.5;

    /**
     * @param  Collection<int, Agent>  $agents  agentes ativos, com `publishedVersion`
     * @param  Collection<string, ProviderModel>  $models  todos os modelos do tenant (habilitados ou não), por id, com `connection`
     * @return list<array{agent: Agent, version: AgentVersion, publicado: bool, situacao: string, modelo: string|null, contingencia: string|null, problemas: list<array{nivel: string, codigo: string, texto: string}>, uso: array<string, mixed>}>
     */
    public function inspect(Collection $agents, Collection $models, Carbon $since, Carbon $now): array
    {
        $usage = $this->usage($agents, $since, $now);
        $out = [];
        foreach ($agents as $agent) {
            $version = $agent->publishedVersion ?? $agent->draftVersion();
            $main = $models->get((string) $version->provider_model_id);
            $fallback = $version->fallback_model_id !== null ? $models->get($version->fallback_model_id) : null;
            $use = $usage[$agent->key] ?? self::emptyUsage();

            $problems = [];
            if ($agent->publishedVersion === null) {
                $problems[] = self::problem(self::INFO, 'nao_publicado', 'Agente ainda não publicado: conferi o rascunho.');
            }
            $problems = [...$problems, ...$this->modelProblems($agent, $version, $main), ...$this->fallbackProblems($agent, $version, $main, $fallback), ...$this->usageProblems($version, $use)];

            $out[] = [
                'agent' => $agent,
                'version' => $version,
                'publicado' => $agent->publishedVersion !== null,
                'situacao' => self::worst($problems),
                'modelo' => $main?->label,
                'contingencia' => $fallback?->label,
                'problemas' => $problems,
                'uso' => $use,
            ];
        }

        return $out;
    }

    /**
     * Problemas de um modelo para um agente. Serve para o modelo atual e para conferir um modelo proposto.
     *
     * @return list<array{nivel: string, codigo: string, texto: string}>
     */
    public function modelProblems(Agent $agent, AgentVersion $version, ?ProviderModel $model): array
    {
        if ((string) $version->provider_model_id === '' && $model === null) {
            return [self::problem(self::SEVERE, 'sem_modelo', 'Nenhum modelo escolhido: o agente não consegue trabalhar.')];
        }
        if ($model === null) {
            return [self::problem(self::SEVERE, 'modelo_inexistente', 'O modelo escolhido não existe mais em Provedores e modelos.')];
        }
        $out = [];
        $connection = $model->connection;
        if (! $model->enabled) {
            $out[] = self::problem(self::SEVERE, 'modelo_desabilitado', "{$model->label} foi desabilitado em Provedores e modelos.");
        }
        if (! $model->available) {
            $out[] = self::problem(self::SEVERE, 'modelo_indisponivel', "{$model->label} sumiu da listagem do provedor: pode ter sido descontinuado.");
        }
        if ($connection->status === ProviderConnection::STATUS_ERROR) {
            $out[] = self::problem(self::SEVERE, 'conexao_com_erro', "A conexão {$connection->name} está com erro: ".mb_substr((string) $connection->last_error, 0, 300));
        }
        if ($connection->type === ProviderType::ClaudeCode && app()->isProduction()) {
            $out[] = config('ane.claude_code.allow_production')
                ? self::problem(self::ATTENTION, 'plano_pessoal_em_producao', 'Claude Code com o plano pessoal liberado só para teste (D-118).')
                : self::problem(self::SEVERE, 'plano_pessoal_em_producao', 'Claude Code com o plano pessoal não pode atender em produção (D-118).');
        }
        $caps = $model->caps();
        if ($version->tools !== [] && ! $caps->tools) {
            $out[] = self::problem(self::SEVERE, 'sem_ferramentas', "{$model->label} não aceita ferramentas: ".implode(', ', $version->tools).' são retiradas de toda chamada.');
        }
        if (! $caps->structuredOutput) {
            $out[] = self::problem(self::ATTENTION, 'sem_saida_estruturada', "{$model->label} não tem saída estruturada: o formato da resposta é pedido só por instrução e falha mais.");
        }
        if ($version->effort !== null && ! $caps->effort) {
            $out[] = self::problem(self::ATTENTION, 'esforco_ignorado', "O esforço de raciocínio configurado ({$version->effort}) é ignorado: {$model->label} não aceita esse ajuste.");
        }
        if ($model->max_output_tokens !== null && $version->max_output_tokens > $model->max_output_tokens) {
            $out[] = self::problem(self::ATTENTION, 'teto_de_saida', "O agente pede até {$version->max_output_tokens} tokens de resposta, mas {$model->label} só gera {$model->max_output_tokens}.");
        }
        $promptTokens = (int) ceil(mb_strlen($version->prompt) / 4);
        if ($model->context_window !== null && $promptTokens > $model->context_window * self::PROMPT_SHARE) {
            $out[] = self::problem(self::ATTENTION, 'prompt_grande', "O prompt (~{$promptTokens} tokens) ocupa mais da metade do contexto de {$model->label} ({$model->context_window}).");
        }
        if (! $model->hasPrice() && ! $connection->type->isLocalCli()) {
            $out[] = self::problem(self::INFO, 'sem_preco', "{$model->label} não tem preço cadastrado: o custo deste agente não aparece.");
        }

        return $out;
    }

    /** @return list<array{nivel: string, codigo: string, texto: string}> */
    private function fallbackProblems(Agent $agent, AgentVersion $version, ?ProviderModel $main, ?ProviderModel $fallback): array
    {
        if ($version->fallback_model_id === null) {
            return $agent->kind === Agent::KIND_SERVICE
                ? [self::problem(self::INFO, 'sem_contingencia', 'Sem modelo de contingência: se o provedor falhar, o atendimento para.')]
                : [];
        }
        if ($fallback === null) {
            return [self::problem(self::ATTENTION, 'contingencia_inexistente', 'O modelo de contingência não existe mais.')];
        }
        $out = [];
        if (! $fallback->enabled || ! $fallback->available) {
            $out[] = self::problem(self::ATTENTION, 'contingencia_inutilizavel', "A contingência {$fallback->label} está desabilitada ou sumiu do provedor.");
        }
        if ($version->tools !== [] && ! $fallback->caps()->tools) {
            $out[] = self::problem(self::ATTENTION, 'contingencia_sem_ferramentas', "A contingência {$fallback->label} não aceita as ferramentas do agente.");
        }
        if ($main !== null && $fallback->id === $main->id) {
            $out[] = self::problem(self::INFO, 'contingencia_igual', 'A contingência é o próprio modelo principal.');
        } elseif ($main !== null && $fallback->connection_id === $main->connection_id) {
            $out[] = self::problem(self::INFO, 'contingencia_mesma_conexao', "A contingência usa a mesma conexão ({$main->connection->name}): não protege de uma queda do provedor.");
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $use
     * @return list<array{nivel: string, codigo: string, texto: string}>
     */
    private function usageProblems(AgentVersion $version, array $use): array
    {
        $out = [];
        if ($use['chamadas'] >= self::MIN_CALLS && $use['erros'] > 0) {
            $rate = $use['erros'] / $use['chamadas'];
            if ($rate >= 0.05) {
                $out[] = self::problem($rate >= 0.2 ? self::SEVERE : self::ATTENTION, 'erros_do_provedor',
                    sprintf('%d de %d chamadas falharam (%d%%). Último erro: %s', $use['erros'], $use['chamadas'], round($rate * 100), $use['ultimos_erros'][0] ?? '—'));
            }
        }
        if ($use['no_teto'] > 0) {
            $out[] = self::problem(self::ATTENTION, 'resposta_no_teto', "{$use['no_teto']} resposta(s) chegaram ao teto de {$version->max_output_tokens} tokens e podem ter sido cortadas.");
        }
        if ($use['na_contingencia'] > 0) {
            $out[] = self::problem(self::ATTENTION, 'usou_contingencia', "{$use['na_contingencia']} chamada(s) foram para a contingência: o modelo principal falhou.");
        }

        return $out;
    }

    /**
     * Uso de cada agente no período, pelas chamadas gravadas (`llm_calls.purpose` = `papel:chave`).
     *
     * @param  Collection<int, Agent>  $agents
     * @return array<string, array<string, mixed>>
     */
    private function usage(Collection $agents, Carbon $since, Carbon $now): array
    {
        $byKey = $agents->keyBy('key');
        $purposes = $byKey->keys()->flatMap(fn (string $k) => ["agente:$k", "supervisao:$k", "gestao:$k", "reuniao:$k"])->all();
        if ($purposes === []) {
            return [];
        }
        $calls = LlmCall::query()->whereIn('purpose', $purposes)->whereBetween('created_at', [$since, $now])->orderByDesc('created_at')
            ->get(['purpose', 'provider_model_id', 'status', 'error', 'latency_ms', 'input_tokens', 'output_tokens', 'cost_micros']);

        $out = [];
        foreach ($calls->groupBy(fn (LlmCall $c) => explode(':', $c->purpose, 2)[1] ?? '') as $key => $list) {
            $agent = $byKey->get($key);
            if ($agent === null) {
                continue;
            }
            $version = $agent->publishedVersion ?? $agent->draftVersion();
            $ok = $list->where('status', 'ok');
            $max = $version->max_output_tokens;
            $out[$key] = [
                'chamadas' => $list->count(),
                'erros' => $list->where('status', '!=', 'ok')->count(),
                'ultimos_erros' => $list->where('status', '!=', 'ok')->pluck('error')->filter()->map(fn ($e) => mb_substr((string) $e, 0, 200))->unique()->take(2)->values()->all(),
                'latencia_media_ms' => $ok->isNotEmpty() ? (int) round((float) $ok->avg('latency_ms')) : null,
                'latencia_max_ms' => $ok->isNotEmpty() ? (int) $ok->max('latency_ms') : null,
                'entrada_media' => $ok->isNotEmpty() ? (int) round((float) $ok->avg('input_tokens')) : null,
                'saida_media' => $ok->isNotEmpty() ? (int) round((float) $ok->avg('output_tokens')) : null,
                'custo_micros' => (int) $list->sum('cost_micros'),
                'no_teto' => $max > 0 ? $ok->filter(fn (LlmCall $c) => $c->output_tokens >= $max * 0.98)->count() : 0,
                'na_contingencia' => $version->fallback_model_id !== null ? $list->where('provider_model_id', $version->fallback_model_id)->count() : 0,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function emptyUsage(): array
    {
        return ['chamadas' => 0, 'erros' => 0, 'ultimos_erros' => [], 'latencia_media_ms' => null, 'latencia_max_ms' => null, 'entrada_media' => null,
            'saida_media' => null, 'custo_micros' => 0, 'no_teto' => 0, 'na_contingencia' => 0];
    }

    /** @return array{nivel: string, codigo: string, texto: string} */
    private static function problem(string $level, string $code, string $text): array
    {
        return ['nivel' => $level, 'codigo' => $code, 'texto' => $text];
    }

    /** @param list<array{nivel: string, codigo: string, texto: string}> $problems */
    public static function worst(array $problems): string
    {
        $worst = self::OK;
        foreach ($problems as $p) {
            if (self::RANK[$p['nivel']] > self::RANK[$worst]) {
                $worst = $p['nivel'];
            }
        }

        // Informação não muda a situação do agente: ele está ok.
        return $worst === self::INFO ? self::OK : $worst;
    }

    public static function rank(string $level): int
    {
        return self::RANK[$level] ?? 0;
    }
}
