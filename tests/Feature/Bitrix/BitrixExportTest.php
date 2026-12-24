<?php

use App\Domain\Ai\Workflows\Graph;
use App\Domain\Ai\Workflows\GraphValidator;
use App\Domain\Bitrix\BitrixExports;
use App\Domain\Bitrix\Models\BitrixExport;
use App\Domain\Bitrix\Models\BitrixSettings;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\Models\ConversationStateRecord;
use App\Domain\Panel\Role;
use App\Jobs\ExportToBitrixJob;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AgentFlow;
use Tests\Support\Panel;

const BX_URL = 'https://exemplo.bitrix24.com.br/rest/412/segredoteste';

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant->fresh(), $fn);
    Queue::fake([ExportToBitrixJob::class]);
    config(['ane.bitrix.webhook_url' => BX_URL]);

    // Bitrix falso: guarda as chamadas; `$this->bx[método]` troca a resposta.
    $this->calls = [];
    $this->bx = [];
    Http::fake(['*.bitrix24.com.br/*' => function ($request) {
        $method = basename((string) parse_url($request->url(), PHP_URL_PATH));
        $this->calls[] = [$method, $request->data()];
        $custom = $this->bx[$method] ?? null;
        $result = $custom instanceof Closure ? $custom($request->data()) : $custom;
        if ($result instanceof PromiseInterface) {
            return $result;
        }

        return Http::response(['result' => $result ?? match ($method) {
            'crm.deal.fields' => json_decode((string) file_get_contents(base_path('tests/Fixtures/bitrix_deal_fields.json')), true),
            'crm.contact.add' => 501,
            'crm.deal.add' => 9001,
            'crm.duplicate.findbycomm', 'crm.contact.list', 'crm.deal.list' => [],
            'im.notify.system.add' => 77,
            default => true,
        }]);
    }]);
    $this->methods = fn () => array_column($this->calls, 0);
    $this->sent = fn (string $method) => collect($this->calls)->firstWhere(0, $method)[1] ?? null;

    $this->settings = fn (array $over = []) => ($this->as)(fn () => BitrixSettings::create(['enabled' => true, 'category_id' => 42, 'stage_id' => 'C42:UC_M3Y7VP',
        'source_id' => 'WEBFORM', 'title_prefix' => 'CRM - Allp Fit - Ane', 'responsible_id' => 412, 'notify_user_ids' => [352], ...$over]));

    // Conversa concluída, com dados e arquivos, e o envio registrado.
    $this->prepare = function (array $data = [], array $sides = ['frente', 'verso']): BitrixExport {
        $this->postMessage($this->key, $this->messagePayload(['text' => 'oi', 'message_id' => 'm-1']));

        return ($this->as)(function () use ($data, $sides) {
            $conversation = Conversation::query()->sole();
            $conversation->forceFill(['wa_contact' => '5547999990000'])->save();
            $values = ['nome_cliente' => 'Ana', 'documento_nome' => 'Ana Lima Souza', 'titular_nome' => 'ANA L SOUZA', 'titular_documento' => '529.982.247-25', 'email' => 'ana@example.com',
                'valor_total' => 280.5, 'distribuidora' => 'Celesc Distribuição S.A.', 'uf' => 'SC', 'cep' => '89200-000', 'endereco' => 'Rua das Flores, 10, Centro, Joinville',
                'grupo_subgrupo' => 'B1', 'unidade_consumidora' => '0012345678', 'unidade_academia' => 'joinville', 'cpf' => '52998224725', 'documento_tipo' => 'RG', 'numero_documento' => '1234567', ...$data];
            ConversationStateRecord::create(['conversation_id' => $conversation->id, 'version' => 1, 'core' => ['etapa' => 'concluido'],
                'dados' => array_map(fn ($v) => ['valor' => $v, 'fonte' => 'documento', 'confianca' => 1.0], array_filter($values, fn ($v) => $v !== null))]);
            Storage::fake('media');
            $message = Message::query()->sole();
            $file = function (string $name, string $type, ?string $side, array $validations = []) use ($conversation, $message) {
                Storage::disk('media')->put("t/$name", "conteudo-$name");
                $attachment = MessageAttachment::create(['conversation_id' => $conversation->id, 'message_id' => $message->id, 'external_id' => $name, 'kind' => 'image', 'status' => 'analyzed',
                    'detected_mime' => str_ends_with($name, 'pdf') ? 'application/pdf' : 'image/jpeg', 'storage_disk' => 'media', 'storage_path' => "t/$name", 'filename' => $name]);
                MediaAnalysis::create(['conversation_id' => $conversation->id, 'attachment_id' => $attachment->id, 'page' => 1, 'pipeline_version' => '7', 'status' => 'analyzed',
                    'classification' => $type, 'side' => $side, 'validations' => $validations]);
                $this->travel(1)->seconds();
            };
            $file('recusada.pdf', 'fatura_energia', null, ['fatura' => ['valida' => false]]);
            $file('conta.pdf', 'fatura_energia', null, ['fatura' => ['valida' => true]]);
            foreach ($sides as $side) {
                $file("$side.jpg", 'documento_identidade', $side);
            }

            return BitrixExport::create(['conversation_id' => $conversation->id, 'next_attempt_at' => now()]);
        });
    };
    $this->export = function (BitrixExport $export): BitrixExport {
        app()->call([new ExportToBitrixJob($this->tenant->id, $export->id), 'handle']);

        return ($this->as)(fn () => $export->fresh());
    };
});

it('cria o contato e o deal, manda os arquivos com o ID do deal, vincula e avisa', function () {
    ($this->settings)();
    $export = ($this->export)(($this->prepare)());

    expect($export->only(['status', 'contact_id', 'deal_id', 'pending', 'error', 'notified']))
        ->toBe(['status' => 'concluido', 'contact_id' => 501, 'deal_id' => 9001, 'pending' => [], 'error' => null, 'notified' => [352]]);
    expect(array_values(array_diff(($this->methods)(), ['crm.deal.fields', 'crm.contact.list', 'crm.deal.list', 'crm.duplicate.findbycomm'])))
        ->toBe(['crm.contact.add', 'crm.deal.add', 'crm.item.update', 'crm.deal.contact.add', 'im.notify.system.add']);

    expect(($this->sent)('crm.contact.add')['fields'])->toBe([
        'NAME' => 'ANA LIMA SOUZA',
        'PHONE' => [['VALUE' => '+5547999990000', 'VALUE_TYPE' => 'WORK']],
        'EMAIL' => [['VALUE' => 'ana@example.com', 'VALUE_TYPE' => 'WORK']],
        'ADDRESS' => 'Rua das Flores, 10, Centro, Joinville - SC - CEP 89200-000',
        'UF_CRM_1725471224920' => '529.982.247-25',
        'UF_CRM_CONTACT_1730469211989' => '1234567',
        'SOURCE_ID' => 'WEBFORM', 'ASSIGNED_BY_ID' => 412,
        'ORIGINATOR_ID' => 'ANE', 'ORIGIN_ID' => $export->id,
    ]);
    expect(($this->sent)('crm.deal.add')['fields'])->toBe([
        'TITLE' => 'CRM - Allp Fit - Ane - ANA LIMA SOUZA', 'CATEGORY_ID' => 42, 'STAGE_ID' => 'C42:UC_M3Y7VP', 'SOURCE_ID' => 'WEBFORM', 'ASSIGNED_BY_ID' => 412,
        'CURRENCY_ID' => 'BRL', 'OPPORTUNITY' => 280.5, 'IS_MANUAL_OPPORTUNITY' => 'Y',
        'UF_CRM_1727792650758' => '280.5|BRL', 'UF_CRM_1727792809416' => '56', 'UF_CRM_1727896539465' => '66', 'UF_CRM_1747774036409' => '1298',
        'UF_CRM_1727896461865' => '110', 'UF_CRM_1759944598254' => '0012345678', 'UF_CRM_1753823473272' => '529.982.247-25', 'UF_CRM_1761834580685' => '2174',
        'ORIGINATOR_ID' => 'ANE', 'ORIGIN_ID' => $export->id,
    ]);
    expect(($this->sent)('crm.item.update'))->toBe(['entityTypeId' => 2, 'id' => 9001, 'fields' => [
        'ufCrm_1726227856577' => [['fatura(ANA LIMA SOUZA).pdf', base64_encode('conteudo-conta.pdf')]],
        'ufCrm_68D53BCC3F685' => [['documento(ANA LIMA SOUZA).jpg', base64_encode('conteudo-frente.jpg')], ['documento_verso(ANA LIMA SOUZA).jpg', base64_encode('conteudo-verso.jpg')]],
    ]]);
    expect(($this->sent)('crm.deal.contact.add'))->toBe(['id' => 9001, 'fields' => ['CONTACT_ID' => 501, 'SORT' => 10, 'IS_PRIMARY' => 'Y']])
        ->and(($this->sent)('im.notify.system.add'))->toBe(['USER_ID' => 352, 'MESSAGE' => '🚨 ATENÇÃO – NOVO DEAL DA ALLP FIT GERADO! Link: https://exemplo.bitrix24.com.br/crm/deal/details/9001/']);
});

it('deixa vazio o que não reconhece e pede no aviso', function () {
    ($this->settings)();
    $export = ($this->export)(($this->prepare)(['unidade_academia' => 'Sorocaba', 'distribuidora' => 'CPFL'], ['ambos']));

    $deal = ($this->sent)('crm.deal.add')['fields'];
    expect($deal)->not->toHaveKeys(['UF_CRM_1761834580685', 'UF_CRM_1747774036409'])
        ->and($export->status)->toBe('concluido')
        ->and($export->pending)->toBe(['Distribuidora (lido: CPFL)', 'Academia Allp Fit (lido: Sorocaba)'])
        ->and(($this->sent)('im.notify.system.add')['MESSAGE'])->toContain('Preencha no card: Distribuidora (lido: CPFL); Academia Allp Fit (lido: Sorocaba).')
        ->and(($this->sent)('crm.item.update')['fields']['ufCrm_68D53BCC3F685'])->toHaveCount(1);
});

it('conta em nome de empresa vai como Pessoa Jurídica', function () {
    ($this->settings)();
    ($this->export)(($this->prepare)(['titular_documento' => '11.222.333/0001-81']));
    expect(($this->sent)('crm.deal.add')['fields']['UF_CRM_1727792809416'])->toBe('58');
});

it('reaproveita o contato da mesma pessoa e não o de um parente com o mesmo telefone', function (string $name, int $contact, bool $reused) {
    ($this->settings)();
    $this->bx['crm.duplicate.findbycomm'] = ['CONTACT' => [300]];
    $this->bx['crm.contact.list'] = fn (array $p) => isset($p['filter']['@ID']) ? [['ID' => '300', 'NAME' => $name, 'SECOND_NAME' => null, 'LAST_NAME' => null]] : [];
    $export = ($this->export)(($this->prepare)());

    expect($export->contact_id)->toBe($contact)->and($export->contact_reused)->toBe($reused)
        ->and(in_array('crm.contact.add', ($this->methods)(), true))->toBe(! $reused)
        ->and(($this->methods)())->not->toContain('crm.contact.update');
})->with([['Ana Lima Souza', 300, true], ['José Souza', 501, false]]);

it('falha passageira continua do passo que faltou, sem criar outro deal', function () {
    ($this->settings)();
    $export = ($this->prepare)();
    $this->bx['crm.item.update'] = fn () => Http::response(['error' => 'QUERY_LIMIT_EXCEEDED', 'error_description' => 'Too many requests'], 503);
    $export = ($this->export)($export);

    expect($export->status)->toBe('pendente')->and($export->deal_id)->toBe(9001)->and($export->attempts)->toBe(1)
        ->and(($this->methods)())->not->toContain('im.notify.system.add');
    Queue::assertPushed(ExportToBitrixJob::class, fn ($job) => $job->delay === 30);

    unset($this->bx['crm.item.update']);
    $export = ($this->export)($export);
    expect($export->status)->toBe('concluido')
        ->and(array_count_values(($this->methods)()))->toMatchArray(['crm.contact.add' => 1, 'crm.deal.add' => 1, 'crm.item.update' => 2, 'im.notify.system.add' => 1]);
});

it('resposta perdida na criação do deal: acha o deal pela marca em vez de duplicar', function () {
    ($this->settings)();
    $export = ($this->prepare)();
    $this->bx['crm.deal.add'] = fn () => throw new ConnectionException('cURL error 28 for '.BX_URL.'/crm.deal.add');
    $export = ($this->export)($export);
    expect($export->status)->toBe('pendente')->and($export->error)->toBe('crm.deal.add: sem resposta do Bitrix24.')->not->toContain('segredoteste');

    $this->bx['crm.deal.list'] = fn (array $p) => $p['filter'] === ['ORIGINATOR_ID' => 'ANE', 'ORIGIN_ID' => $export->id] ? [['ID' => '9001']] : [];
    $export = ($this->export)($export);
    expect($export->status)->toBe('concluido')->and($export->deal_id)->toBe(9001)
        ->and(array_count_values(($this->methods)())['crm.deal.add'])->toBe(1);
});

it('arquivos recusados de vez: a equipe é avisada e o reenvio completa', function () {
    ($this->settings)();
    $export = ($this->prepare)();
    $this->bx['crm.item.update'] = fn () => Http::response(['error' => 'ACCESS_DENIED', 'error_description' => 'Access denied.'], 400);
    $export = ($this->export)($export);
    expect($export->status)->toBe('falhou')->and($export->error)->toContain('ACCESS_DENIED')
        ->and(($this->sent)('im.notify.system.add')['MESSAGE'])->toContain('Arquivos (não enviado)');

    unset($this->bx['crm.item.update']);
    $this->actingAs(Panel::user(Role::Admin, [], $this->tenant))
        ->post("/painel/{$this->tenant->slug}/configuracoes/bitrix/envios/{$export->id}/reenviar")->assertRedirect();
    $export = ($this->export)(($this->as)(fn () => $export->fresh()));
    expect($export->status)->toBe('concluido')->and($export->pending)->toBe([])
        ->and(array_count_values(($this->methods)()))->toMatchArray(['crm.deal.add' => 1, 'im.notify.system.add' => 1]);
});

it('desiste depois de todas as tentativas', function () {
    ($this->settings)();
    $export = ($this->prepare)();
    $this->bx['crm.contact.add'] = fn () => Http::response('', 502);
    foreach (range(1, 5) as $i) {
        $export = ($this->export)($export);
    }
    expect($export->status)->toBe('falhou')->and($export->attempts)->toBe(5)->and(($this->methods)())->not->toContain('crm.deal.add');
});

it('retoma o envio cujo job se perdeu', function () {
    ($this->settings)();
    ($this->prepare)();
    expect(($this->as)(fn () => app(BitrixExports::class)->sweep()))->toBe(0);
    $this->travel(11)->minutes();
    expect(($this->as)(fn () => app(BitrixExports::class)->sweep()))->toBe(1);
    Queue::assertPushed(ExportToBitrixJob::class, 1);
});

describe('nó do fluxo', function () {
    beforeEach(function () {
        $this->flow = ($this->as)(fn () => AgentFlow::make(function (array $graph) {
            $graph['nodes'][] = ['id' => 'bx', 'type' => 'bitrix', 'position' => ['x' => 0, 'y' => 0], 'data' => []];
            $graph['edges'] = array_map(fn ($e) => $e['id'] === 'e_recepcao_out' ? [...$e, 'target' => 'bx'] : $e, $graph['edges']);
            $graph['edges'][] = ['id' => 'e_bx', 'source' => 'bx', 'target' => 'resposta', 'type' => 'fluxo'];
            foreach (['titular_nome', 'titular_documento', 'email', 'valor_total', 'distribuidora', 'uf', 'grupo_subgrupo', 'unidade_consumidora', 'unidade_academia'] as $key) {
                $graph['fields'][] = ['key' => $key, 'label' => $key, 'type' => 'texto'];
            }

            return $graph;
        }));
        $this->say = function (string $id, array $over = []) {
            $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Pronto!']]));
            $turn = $this->postMessage($this->key, $this->messagePayload(['text' => 'ok', 'message_id' => $id, ...$over]))->json('turn_id');
            $this->travel(5)->seconds();
            ($this->as)(fn () => app(TurnOrchestrator::class)->run($turn));

            return $turn;
        };
        $this->count = fn () => ($this->as)(fn () => BitrixExport::query()->count());
    });

    it('agenda o envio uma vez só por conversa e responde ao cliente', function () {
        ($this->settings)();
        ($this->say)('n-1');
        ($this->say)('n-2');
        expect(($this->count)())->toBe(1)->and($this->calls)->toBe([])
            ->and(($this->as)(fn () => Message::query()->where('direction', 'out')->count()))->toBe(2);
        Queue::assertPushed(ExportToBitrixJob::class, 1);
    });

    it('desligado, no simulador ou em reexecução de teste não envia nada', function () {
        ($this->say)('n-1'); // sem configuração
        $settings = ($this->settings)(['enabled' => false]);
        ($this->say)('n-2');
        ($this->as)(fn () => $settings->update(['enabled' => true]));
        ($this->say)('n-3', ['conversation_key' => 'simulador:abc']);
        ($this->as)(function () {
            $turn = Turn::query()->first();
            $turn->dry_run = true;
            expect(app(BitrixExports::class)->skipReason($turn->conversation, $turn))->toBe('reexecução de teste');
        });
        expect(($this->count)())->toBe(0);
        Queue::assertNothingPushed();
    });

    it('o validador exige os dados que o envio usa', function () {
        $graph = $this->flow->workflow->graph;
        $graph['fields'] = array_values(array_filter($graph['fields'], fn ($f) => $f['key'] !== 'unidade_academia'));
        $problems = ($this->as)(fn () => app(GraphValidator::class)->problems(Graph::fromArray($graph)));
        expect($problems)->toBe([['node' => 'bx', 'message' => 'O envio ao Bitrix24 usa dados que este fluxo não tem: unidade_academia.']]);
    });
});

describe('configuração', function () {
    beforeEach(function () {
        $this->url = "/painel/{$this->tenant->slug}/configuracoes/bitrix";
        $this->form = ['enabled' => true, 'category_id' => 42, 'stage_id' => 'C42:UC_M3Y7VP', 'source_id' => 'WEBFORM', 'title_prefix' => 'CRM', 'responsible_id' => 412, 'notify_user_ids' => [352, 352]];
    });

    it('salva sem guardar nem mostrar o webhook, que fica só no .env', function () {
        $this->actingAs(Panel::user(Role::Admin, [], $this->tenant));
        $this->put($this->url, $this->form)->assertSessionHasNoErrors();
        $this->get($this->url)->assertOk()->assertDontSee('segredoteste')
            ->assertInertia(fn ($page) => $page->where('webhook', ['host' => 'exemplo.bitrix24.com.br', 'userId' => 412]));
        expect(($this->as)(fn () => BitrixSettings::query()->sole())->notify_user_ids)->toBe([352])
            ->and(json_encode([DB::table('bitrix_settings')->get(), DB::table('audit_logs')->get()]))->not->toContain('segredoteste');
    });

    it('não liga sem um webhook válido no .env', function (?string $url) {
        config(['ane.bitrix.webhook_url' => $url]);
        $this->actingAs(Panel::user(Role::Admin, [], $this->tenant))->put($this->url, $this->form)->assertSessionHasErrors('enabled');
        $this->post($this->url.'/testar')->assertSessionHas('error');
        expect($this->calls)->toBe([]);
    })->with([null, '', 'http://exemplo.bitrix24.com.br/rest/1/a/', 'https://evil.com/rest/1/a/', 'https://evil.com/x.bitrix24.com.br/rest/1/a/', 'https://127.0.0.1/rest/1/a/']);

    it('o histórico mostra os passos, os dados enviados e filtra', function () {
        ($this->settings)();
        $export = ($this->prepare)();
        $this->bx['crm.item.update'] = fn () => Http::response(['error' => 'QUERY_LIMIT_EXCEEDED'], 503);
        ($this->export)($export);
        unset($this->bx['crm.item.update']);
        ($this->export)(($this->as)(fn () => $export->fresh()));
        expect(DB::table('bitrix_exports')->value('summary'))->not->toContain('LIMA');

        $this->actingAs(Panel::user(Role::Admin, [], $this->tenant));
        $this->get($this->url.'/historico?ver='.$export->id)->assertOk()->assertDontSee('segredoteste')->assertInertia(fn ($page) => $page
            ->where('exports.total', 1)->where('selected.status', 'concluido')->where('selected.name', 'ANA LIMA SOUZA')->where('selected.dealId', 9001)
            ->where('selected.summary.Academia Allp Fit', 'Joinville - SC')->where('selected.summary.Distribuidora', 'CELESC')
            ->where('selected.events', fn ($events) => collect($events)->map(fn ($e) => $e['attempt'].' '.$e['step'].' '.($e['ok'] ? 'ok' : 'falhou'))->all()
                === ['1 contato ok', '1 deal ok', '1 envio falhou', '2 arquivos ok', '2 vinculo ok', '2 aviso ok']));
        foreach (['situacao=falhou' => 0, 'situacao=concluido' => 1, 'busca=9001' => 1, 'busca=99999' => 1, 'busca=123' => 0, 'busca=abc' => 0] as $query => $total) {
            $this->get($this->url.'/historico?'.$query)->assertInertia(fn ($page) => $page->where('exports.total', $total));
        }
        $this->actingAs(Panel::user(Role::Leitura, [], $this->tenant))->get($this->url.'/historico')->assertForbidden();
    });

    it('só admin abre', function () {
        $this->actingAs(Panel::user(Role::Leitura, [], $this->tenant))->get($this->url)->assertForbidden();
    });

    it('testar conexão aponta a permissão que falta', function () {
        ($this->settings)();
        $this->bx['scope'] = ['crm'];
        $this->actingAs(Panel::user(Role::Admin, [], $this->tenant))->post($this->url.'/testar')->assertSessionHas('error', 'O webhook responde, mas falta a permissão: im.');
    });
});
