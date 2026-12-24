<?php

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Workflows\FlowImages;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\WorkflowFile;
use App\Domain\Ai\Workflows\WorkflowService;
use App\Domain\Bitrix\DealMapper;
use App\Domain\Bitrix\Models\BitrixSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AgentFlow;

/** O "servidor local" (origem) e a "produção" (destino) são duas empresas, com IDs de agentes diferentes. */
beforeEach(function () {
    ['tenant' => $this->local] = $this->makeClient(slug: 'local');
    ['tenant' => $this->prod] = $this->makeClient(slug: 'prod');
    $this->flow = $this->asTenant($this->local, fn () => AgentFlow::make());
    $this->asTenant($this->prod, fn () => AgentFlow::make());
    $this->rel = 'storage/framework/testing/fluxo-'.uniqid().'.json';
    @mkdir(dirname(base_path($this->rel)), 0777, true);

    // Muda o rascunho local: o nó do Bitrix entra antes da resposta.
    $this->asTenant($this->local, function () {
        $w = Workflow::query()->sole();
        $g = $w->graph;
        $g['nodes'][] = ['id' => 'bitrix', 'type' => 'bitrix', 'position' => ['x' => 600, 'y' => 0], 'data' => []];
        foreach (DealMapper::REQUIRED_FIELDS as $key) {
            if (! in_array($key, array_column($g['fields'], 'key'), true)) {
                $g['fields'][] = ['key' => $key, 'label' => $key, 'type' => 'texto'];
            }
        }
        $g['edges'] = array_map(fn ($e) => $e['target'] === 'resposta' ? [...$e, 'target' => 'bitrix'] : $e, $g['edges']);
        $g['edges'][] = ['id' => 'e_bitrix', 'source' => 'bitrix', 'target' => 'resposta', 'type' => 'fluxo'];
        app(WorkflowService::class)->saveDraft($w, $g);
        BitrixSettings::create(['enabled' => true, 'category_id' => 42, 'stage_id' => 'C42:X', 'source_id' => 'WEBFORM', 'title_prefix' => 'CRM', 'responsible_id' => 412, 'notify_user_ids' => [352]]);
    });
    $this->import = fn (array $options = []) => [Artisan::call('ane:workflow:import', ['tenant' => 'prod', 'arquivo' => $this->rel, ...$options]), Artisan::output()];
    $this->inProd = fn (Closure $fn) => $this->asTenant($this->prod, $fn);
    expect(Artisan::call('ane:workflow:export', ['tenant' => 'local', 'fluxo' => 'Atendimento', 'arquivo' => $this->rel]))->toBe(0);
});

afterEach(fn () => @unlink(base_path($this->rel)));

it('leva o fluxo com os agentes do destino e o Bitrix desligado, uma vez só', function () {
    [$code, $out] = ($this->import)(['--simular' => true]);
    expect($code)->toBe(0)->and($out)->toContain('seria publicado')
        ->and(($this->inProd)(fn () => [Workflow::query()->sole()->publishedVersion->version, BitrixSettings::query()->count()]))->toBe([1, 0]);

    [$code, $out] = ($this->import)();
    expect($code)->toBe(0)->and($out)->toContain('publicado como v2', 'DESLIGADO');
    ($this->inProd)(function () {
        $w = Workflow::query()->sole();
        $graph = $w->publishedVersion->toGraph();
        expect($w->active)->toBeTrue()->and($graph->nodesOfType('bitrix'))->toHaveCount(1)
            ->and($graph->agentIds())->toEqualCanonicalizing(Agent::query()->pluck('id')->all())
            ->and(BitrixSettings::query()->sole()->only(['enabled', 'category_id', 'notify_user_ids']))->toBe(['enabled' => false, 'category_id' => 42, 'notify_user_ids' => [352]]);
    });
    expect(file_get_contents(base_path($this->rel)))->not->toContain($this->flow->agents['recepcao']->id);

    [, $out] = ($this->import)();
    expect($out)->toContain('já está publicado nesta versão (v2)');
});

it('só liga o Bitrix com a opção e o webhook, e mantém os ajustes do servidor', function () {
    config(['ane.bitrix.webhook_url' => null]);
    [$code, $out] = ($this->import)(['--ligar-bitrix' => true]);
    expect($code)->toBe(1)->and($out)->toContain('ANE_BITRIX_WEBHOOK_URL')->and(($this->inProd)(fn () => Workflow::query()->sole()->publishedVersion->version))->toBe(1);

    config(['ane.bitrix.webhook_url' => 'https://exemplo.bitrix24.com.br/rest/412/segredoteste/']);
    ($this->inProd)(fn () => BitrixSettings::create(['category_id' => 7]));
    [$code, $out] = ($this->import)(['--ligar-bitrix' => true]);
    expect($code)->toBe(0)->and($out)->not->toContain('segredoteste')
        ->and(($this->inProd)(fn () => BitrixSettings::query()->sole()->only(['enabled', 'category_id'])))->toBe(['enabled' => true, 'category_id' => 7]);
});

it('não passa por cima de um fluxo alterado no painel do servidor, a não ser com --forcar', function () {
    ($this->inProd)(function () {
        $w = Workflow::query()->sole();
        app(WorkflowService::class)->saveDraft($w, array_replace_recursive($w->graph, ['stages' => [['label' => 'Mudou aqui']]]));
    });
    [$code, $out] = ($this->import)();
    expect($code)->toBe(1)->and($out)->toContain('alterado no painel (rascunho)')
        ->and(($this->inProd)(fn () => Workflow::query()->sole()->graph['stages'][0]['label']))->toBe('Mudou aqui');

    [$code] = ($this->import)(['--forcar' => true]);
    expect($code)->toBe(0)->and(($this->inProd)(fn () => Workflow::query()->sole()->publishedVersion->version))->toBe(2);
});

it('para sem mudar nada quando falta um agente ou o arquivo', function () {
    ($this->inProd)(fn () => Agent::query()->where('key', 'especialista')->update(['key' => 'outra']));
    [$code, $out] = ($this->import)();
    expect($code)->toBe(1)->and($out)->toContain('Falta o agente `especialista`');
    expect(Artisan::call('ane:workflow:import', ['tenant' => 'prod', 'arquivo' => 'flows/nao-existe.json']))->toBe(1);
});

it('o fluxo versionado no projeto tem o nó do Bitrix e nenhum segredo ou ID de agente', function () {
    $file = WorkflowFile::read(base_path('flows/analise-de-arquivos.json'));
    expect(array_column($file['grafo']['nodes'], 'type'))->toContain('bitrix')
        ->and($file['versoes_conhecidas'])->not->toBeEmpty()
        ->and((string) json_encode($file, JSON_UNESCAPED_SLASHES))->not->toContain('/rest/')->not->toContain('agent_id');
});

it('instala a imagem do projeto quando ela falta no servidor', function () {
    Storage::fake('media');
    config(['ane.media.disk' => 'media']);
    $key = '9b2488d3bcce4777c52fb1eb.png';
    $file = json_decode((string) file_get_contents(base_path($this->rel)), true);
    $file['grafo']['nodes'][] = ['id' => 'foto', 'type' => 'transformar', 'position' => ['x' => 0, 'y' => 0], 'data' => ['atribuicoes' => [['campo' => 'imagem', 'valor' => $key]]]];
    foreach ($file['grafo']['edges'] as &$edge) {
        $edge['target'] = $edge['target'] === 'bitrix' ? 'foto' : $edge['target'];
    }
    unset($edge);
    $file['grafo']['edges'][] = ['id' => 'e_foto', 'source' => 'foto', 'target' => 'bitrix', 'type' => 'fluxo'];
    file_put_contents(base_path($this->rel), json_encode($file));

    [$code, $out] = ($this->import)(['--simular' => true]);
    expect($code)->toBe(0)->and($out)->toContain('seria instalada')->and(($this->inProd)(fn () => app(FlowImages::class)->exists($key)))->toBeFalse();
    [$code, $out] = ($this->import)();
    expect($code)->toBe(0)->and($out)->toContain("Imagem $key instalada")->and(($this->inProd)(fn () => app(FlowImages::class)->exists($key)))->toBeTrue();
    expect(($this->inProd)(fn () => app(FlowImages::class)->put($key, 'outro conteúdo')))->toBeFalse();
});
