<?php

namespace App\Domain\Ai\Workflows;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Bitrix\BitrixWebhook;
use App\Domain\Bitrix\Models\BitrixSettings;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;

/**
 * Fluxo em arquivo (`flows/*.json`), para ir com o código a outro servidor (D-172). O arquivo troca o ID dos
 * agentes pela chave e guarda a assinatura das versões anteriores: assim a instalação sabe se o fluxo de lá é
 * uma versão conhecida ou se alguém o alterou no painel.
 */
final class WorkflowFile
{
    private const BITRIX = ['category_id', 'stage_id', 'source_id', 'title_prefix', 'responsible_id', 'notify_user_ids'];

    public function __construct(private readonly WorkflowService $workflows, private readonly GraphValidator $validator, private readonly FlowImages $images) {}

    /** @return array<string, mixed> o rascunho do fluxo, pronto para virar JSON */
    public function export(Workflow $workflow): array
    {
        $problems = $this->validator->problems(Graph::fromArray($workflow->graph));
        if ($problems !== []) {
            throw new RuntimeException('O rascunho tem problemas: '.implode(' ', array_column($problems, 'message')));
        }
        $graph = $this->portable($workflow->graph);
        $known = WorkflowVersion::query()->where('workflow_id', $workflow->id)->orderBy('version')->get()
            ->map(fn (WorkflowVersion $v) => self::signature($this->portable($v->graph)))->unique()
            ->reject(fn (string $s) => $s === self::signature($graph))->values()->all();
        $settings = Graph::fromArray($workflow->graph)->nodesOfType('bitrix') !== [] ? BitrixSettings::query()->first() : null;

        return ['formato' => 1, 'nome' => $workflow->name, 'descricao' => $workflow->description, 'versoes_conhecidas' => $known,
            'bitrix' => $settings?->only(self::BITRIX), 'grafo' => $graph];
    }

    /** Imagens do fluxo que vão com o código, em `flows/imagens`. */
    public static function imagePath(string $key): string
    {
        return base_path('flows/imagens/'.$key);
    }

    /** Copia as imagens do fluxo para o projeto. */
    public function exportImages(Workflow $workflow): void
    {
        foreach (self::imageKeys($workflow->graph) as $key) {
            $bytes = $this->images->get($key) ?? throw new RuntimeException("Falta a imagem $key neste servidor.");
            if (! is_file(self::imagePath($key)) && file_put_contents(self::imagePath($key), $bytes) === false) {
                throw new RuntimeException("Não consegui gravar a imagem $key.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return list<string>
     */
    private static function imageKeys(array $graph): array
    {
        $keys = [];
        foreach ($graph['nodes'] as $node) {
            foreach ((array) ($node['data']['atribuicoes'] ?? []) as $set) {
                if (($set['campo'] ?? null) === 'imagem' && FlowImages::validKey((string) ($set['valor'] ?? ''))) {
                    $keys[] = (string) $set['valor'];
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /** @return array<string, mixed> */
    public static function read(string $path): array
    {
        try {
            $file = json_decode((string) @file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $file = null;
        }
        if (! is_array($file) || ($file['formato'] ?? null) !== 1 || ! is_string($file['nome'] ?? null) || ! is_array($file['grafo'] ?? null)) {
            throw new RuntimeException("Arquivo de fluxo inválido ou não encontrado: $path");
        }

        return $file;
    }

    /**
     * Publica o fluxo do arquivo na empresa atual. Rodar de novo não faz nada. Tudo ou nada.
     *
     * @param  array<string, mixed>  $file
     * @return list<string> o que foi feito
     */
    public function install(array $file, bool $enableBitrix = false, bool $force = false, bool $dryRun = false): array
    {
        $graph = $this->local($file['grafo']);
        $problems = $this->validator->problems(Graph::fromArray($graph));
        $missing = array_values(array_filter(self::imageKeys($graph), fn (string $key) => ! $this->images->exists($key)));
        foreach ($missing as $key) {
            if (! is_file(self::imagePath($key))) {
                $problems[] = ['message' => "Falta a imagem $key: envie-a pelo painel."];
            }
        }
        if ($problems !== []) {
            throw new RuntimeException('O fluxo não pode ser instalado: '.implode(' ', array_column($problems, 'message')));
        }
        if ($enableBitrix && BitrixWebhook::url() === null) {
            throw new RuntimeException('Preencha ANE_BITRIX_WEBHOOK_URL no .env antes de ligar o Bitrix24.');
        }

        return DB::transaction(function () use ($file, $graph, $missing, $enableBitrix, $force, $dryRun): array {
            $done = [];
            $found = Workflow::query()->whereNull('archived_at')->where('name', $file['nome'])->lockForUpdate()->get();
            if ($found->count() > 1) {
                throw new RuntimeException("Há mais de um fluxo chamado \"{$file['nome']}\": renomeie ou arquive os que não valem.");
            }
            $workflow = $found->first();
            $target = self::signature($this->portable($graph));
            $published = $workflow?->publishedVersion;

            if ($published !== null && self::signature($this->portable($published->graph)) === $target) {
                $done[] = "Fluxo \"{$file['nome']}\" já está publicado nesta versão (v{$published->version}).";
            } else {
                if ($workflow !== null && ! $force) {
                    $this->refuseUnknown($workflow, $file, $target);
                }
                if (! $dryRun) {
                    $workflow ??= $this->workflows->create($file['nome'], (string) ($file['descricao'] ?? ''));
                    $this->workflows->saveDraft($workflow, $graph);
                    $version = $this->workflows->publish($workflow, 'deploy', 'Instalado do arquivo do projeto (ane:workflow:import)');
                }
                $done[] = "Fluxo \"{$file['nome']}\": ".($dryRun ? 'seria publicado.' : "publicado como v{$version->version}.");
            }

            foreach ($missing as $key) {
                if (! $dryRun && ! $this->images->put($key, (string) file_get_contents(self::imagePath($key)))) {
                    throw new RuntimeException("Não consegui gravar a imagem $key (arquivo corrompido ou disco de mídia indisponível). Nada foi mudado.");
                }
                $done[] = "Imagem $key ".($dryRun ? 'seria instalada.' : 'instalada.');
            }

            if ($workflow === null || ! $workflow->active) {
                if (Workflow::query()->where('active', true)->exists()) {
                    $done[] = 'ATENÇÃO: outro fluxo está ativo. Ative este no painel para ele atender as conversas.';
                } else {
                    if (! $dryRun) {
                        $this->workflows->activate($workflow);
                    }
                    $done[] = 'Fluxo '.($dryRun ? 'seria ativado.' : 'ativado.');
                }
            }

            return [...$done, ...$this->bitrix($file, $enableBitrix, $dryRun)];
        });
    }

    /**
     * @param  array<string, mixed>  $file
     * @return list<string>
     */
    private function bitrix(array $file, bool $enable, bool $dryRun): array
    {
        if (! is_array($file['bitrix'] ?? null)) {
            return [];
        }
        // O que já foi ajustado no painel deste servidor vale mais que o arquivo.
        $settings = BitrixSettings::query()->first();
        $done = [$settings !== null ? 'Bitrix24: configuração deste servidor mantida.' : 'Bitrix24: configuração '.($dryRun ? 'seria criada.' : 'criada.')];
        $settings ??= new BitrixSettings(array_intersect_key($file['bitrix'], array_flip(self::BITRIX)));
        if ($enable) {
            $settings->enabled = true;
        }
        if (! $dryRun) {
            $settings->save();
        }
        $done[] = $settings->enabled ? 'Bitrix24: envio '.($dryRun ? 'ficaria LIGADO.' : 'LIGADO.') : 'Bitrix24: envio DESLIGADO. Ligue em Configurações → Bitrix24 ou com --ligar-bitrix.';

        return $done;
    }

    /**
     * Rascunho ou publicado diferentes de tudo que o arquivo conhece = alguém mexeu no painel de lá.
     *
     * @param  array<string, mixed>  $file
     */
    private function refuseUnknown(Workflow $workflow, array $file, string $target): void
    {
        $known = [...(array) ($file['versoes_conhecidas'] ?? []), $target];
        $changed = array_keys(array_filter([
            'publicado' => $workflow->publishedVersion !== null && ! in_array(self::signature($this->portable($workflow->publishedVersion->graph)), $known, true),
            'rascunho' => ! in_array(self::signature($this->portable($workflow->graph)), $known, true),
        ]));
        if ($changed !== []) {
            throw new RuntimeException("O fluxo \"{$workflow->name}\" deste servidor foi alterado no painel (".implode(' e ', $changed).') e nada foi mudado. '
                .'Refaça a alteração no fluxo pelo painel ou use --forcar para trocar pelo do arquivo (as versões publicadas continuam no histórico).');
        }
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed> agentes pela chave
     */
    private function portable(array $graph): array
    {
        return $this->mapAgents($graph, 'agent_id', 'agente', fn (array $ids) => Agent::query()->whereIn('id', $ids)->pluck('key', 'id')->all());
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed> agentes pelo ID desta empresa
     */
    private function local(array $graph): array
    {
        return $this->mapAgents($graph, 'agente', 'agent_id', fn (array $keys) => Agent::query()->active()->whereIn('key', $keys)->pluck('id', 'key')->all());
    }

    /**
     * @param  array<string, mixed>  $graph
     * @param  callable(list<string>): array<string, string>  $lookup
     * @return array<string, mixed>
     */
    private function mapAgents(array $graph, string $from, string $to, callable $lookup): array
    {
        $graph = Graph::fromArray($graph)->toArray();
        $refs = array_values(array_filter(array_map(fn (array $n) => $n['data'][$from] ?? null, $graph['nodes']), is_string(...)));
        $map = $lookup($refs);
        foreach ($graph['nodes'] as $i => $node) {
            $ref = $node['data'][$from] ?? null;
            if ($node['type'] === 'agente' && is_string($ref)) {
                if (! isset($map[$ref]) && $from === 'agente') {
                    throw new RuntimeException("Falta o agente `$ref` neste servidor: crie-o e publique-o antes.");
                }
                unset($graph['nodes'][$i]['data'][$from]);
                $graph['nodes'][$i]['data'][$to] = $map[$ref] ?? $ref;
            }
        }

        return $graph;
    }

    /**
     * Assinatura do conteúdo: a posição dos nós na tela e a ordem das chaves não contam.
     *
     * @param  array<string, mixed>  $graph
     */
    private static function signature(array $graph): string
    {
        $graph['nodes'] = array_map(function (array $n) {
            unset($n['position']);

            return $n;
        }, $graph['nodes']);
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return hash('sha256', (string) json_encode($sort($graph), JSON_UNESCAPED_UNICODE));
    }
}
