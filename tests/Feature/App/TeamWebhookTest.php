<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Media\Fetch\HostResolver;
use App\Domain\Media\MediaPipeline;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\Models\WebhookReceipt;
use App\Domain\Webhooks\TeamWebhooks;
use App\Domain\Webhooks\WebhookReplies;
use App\Domain\Webhooks\WhatsAppSender;
use App\Jobs\AnalyzeAttachmentJob;
use App\Jobs\SendWhatsAppRepliesJob;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\Panel;
use Tests\Support\SyntheticMedia;

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant->fresh(), $fn);
    $this->flow = ($this->as)(fn () => AgentFlow::make(null, ['clara' => ['name' => 'Clara']]));
    $this->team = fn (string $key, array $agents) => ($this->as)(function () use ($key, $agents) {
        $service = app(AgentService::class);
        $agent = $service->create(['key' => $key, 'name' => ucfirst($key), 'kind' => Agent::KIND_SUPERVISION, 'role' => 'x', 'prompt' => 'x',
            'provider_model_id' => $this->flow->model->id, 'settings' => ['supervisiona' => $agents]]);
        $service->publish($agent, 'teste');

        return app(TeamRoster::class)->find($agent->id);
    });
    $this->marta = ($this->team)('marta', [$this->flow->agents['clara']->id]);
    $this->webhook = ($this->as)(fn () => app(TeamWebhooks::class)->save($this->marta, ['enabled' => true, 'wait_s' => 10]));
    $this->webhook->forceFill(['wait_s' => 0])->saveQuietly(); // os testes não esperam: a fila é falsa
    // Formato do sistema de chats, com dados fictícios. Cada item: [id, texto, tipo, link].
    $this->payload = function (array $items, array $over = []): array {
        $messages = array_map(fn (array $i) => ['id' => $i[0], 'type' => $i[2] ?? 'text', 'body' => $i[1], 'media_url' => $i[3] ?? null, 'media_url_original' => null, 'sent_at' => '2026-12-19T22:11:05-03:00'], $items);
        $last = end($messages);

        return array_replace_recursive(['message_id' => $last['id'], 'messages' => $messages, 'wamid' => 'wamid.TESTE', 'type' => $last['type'], 'types' => array_column($messages, 'type'),
            'has_media' => false, 'body' => $last['body'], 'media_url' => $last['media_url'], 'media_url_original' => null, 'images_merged' => false, 'images_merged_count' => null,
            'contact' => ['id' => 1, 'name' => 'Cliente Teste', 'wa_id' => '5584999990000', 'ai_enabled' => true], 'number' => ['id' => 8, 'label' => 'Número teste', 'phone_number_id' => '1'],
            'received_at' => '2026-12-19T22:11:05-03:00'], $over);
    };
    $this->send = fn (array $items = [[1, 'oi']], array $over = [], ?string $token = null) => $this->postJson('/api/webhook/'.($token ?? $this->webhook->token), ($this->payload)($items, $over));
    $this->answer = function (): void {
        $this->travel(20)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run(Turn::query()->where('status', 'collecting')->sole()->id));
    };
});

it('recebe a mensagem, guarda na conversa da equipe e entrega a resposta uma vez só', function () {
    ($this->send)([[221, 'Sim']])->assertOk()->assertExactJson([])->assertHeader('Ane-Status', 'processando');

    ($this->as)(function () {
        $message = Message::query()->sole();
        expect($message->conversation->conversation_key)->toBe('wh-'.substr($this->webhook->id, -12).':8-5584999990000')
            ->and($message->content)->toBe('Sim')
            ->and($this->webhook->fresh()->last_received_at)->not->toBeNull();
    });

    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Olá!', 'Tudo bem?']]));
    ($this->answer)();

    // O reenvio da mesma mensagem recebe a resposta, inclusive se a primeira chamada caiu no caminho.
    ($this->send)([[221, 'Sim']])->assertHeader('Ane-Status', 'respondida')->assertExactJson([['reply' => "Olá!\n\nTudo bem?"]]);
    ($this->send)([[221, 'Sim']])->assertJsonPath('0.reply', "Olá!\n\nTudo bem?");
    // Mensagem nova não repete a anterior.
    ($this->send)([[222, 'e aí']])->assertHeader('Ane-Status', 'processando')->assertExactJson([]);
});

it('a resposta que passou do tempo sai na próxima chamada, e quem divide o turno não a repete', function () {
    ($this->send)([[1, 'oi']]);
    ($this->send)([[2, 'tudo bem?']]);
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Tudo!']]));
    ($this->answer)();

    ($this->as)(function () {
        [$one, $two] = Message::query()->where('direction', 'in')->orderBy('seq')->get()->all();
        $replies = app(WebhookReplies::class);
        expect($one->turn_id)->toBe($two->turn_id)
            ->and(array_column($replies->claim($one, false), 'text'))->toBe(['Tudo!'])
            ->and($replies->claim($two, false))->toBe([]);
    });

    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Atrasada']]));
    ($this->send)([[3, 'e aí']]);
    ($this->answer)();
    // Atendimento humano: entra no histórico, sem turno, e não solta a resposta guardada.
    ($this->send)([[4, 'falando com a pessoa']], ['contact' => ['ai_enabled' => false]])->assertHeader('Ane-Status', 'ia_desligada')->assertExactJson([]);
    ($this->as)(fn () => expect(Turn::query()->where('status', 'collecting')->count())->toBe(0)->and(Message::query()->where('direction', 'in')->count())->toBe(4));
    ($this->send)([[5, 'voltei']])->assertExactJson([['reply' => 'Atrasada']]);
});

it('lê o lote de mensagens com arquivo por link, sem duplicar no reenvio', function () {
    $items = [[10, 'segue a conta'], [11, null, 'document', 'https://arquivos.test/midia/conta%20luz.pdf?sig=1'], [12, null, 'reaction']];
    ($this->send)($items)->assertOk();
    ($this->send)($items)->assertOk();

    ($this->as)(function () {
        $messages = Message::query()->orderBy('seq')->get();
        expect($messages)->toHaveCount(2)->and($messages->pluck('turn_id')->unique())->toHaveCount(1);
        $file = $messages[1]->attachments()->sole();
        expect($file->kind)->toBe('document')->and($file->filename)->toBe('conta luz.pdf')->and($file->source_url)->toBe('https://arquivos.test/midia/conta%20luz.pdf?sig=1');
    });

    // Arquivo só no topo (imagens unidas) e mensagem sem conteúdo.
    ($this->send)([[13, null, 'image']], ['media_url' => 'https://arquivos.test/unida.jpg'])->assertOk();
    ($this->as)(fn () => expect(Message::query()->orderByDesc('seq')->first()->attachments()->sole()->kind)->toBe('image'));
    ($this->send)([[14, null, 'reaction']])->assertOk()->assertHeader('Ane-Status', 'sem_resposta');
});

it('recusa endereço errado, webhook desligado, fluxo indisponível e mensagem inválida', function () {
    ($this->send)(token: str_repeat('a', 48))->assertNotFound();
    $this->postJson('/api/webhook/'.$this->webhook->token, ['qualquer' => 'coisa'])->assertStatus(422);
    ($this->send)([[1, null, 'image', 'http://10.0.0.1/x.jpg']])->assertStatus(422);

    ($this->as)(fn () => $this->webhook->update(['enabled' => false]));
    ($this->send)()->assertStatus(403)->assertJsonPath('code', 'webhook_disabled');

    ($this->as)(fn () => $this->webhook->update(['enabled' => true]));
    ($this->as)(fn () => Workflow::query()->first()->forceFill(['archived_at' => now()])->save());
    ($this->send)()->assertStatus(503)->assertJsonPath('code', 'webhook_without_flow');
    ($this->as)(fn () => expect(Message::query()->count())->toBe(0));
});

it('cada equipe usa o próprio fluxo e não alcança a conversa da outra', function () {
    [$second, $other] = ($this->as)(function () {
        $active = Workflow::query()->where('active', true)->sole();
        $second = Workflow::create(['name' => 'Segundo', 'graph' => $active->graph]);
        $version = WorkflowVersion::create(['workflow_id' => $second->id, 'version' => 1, 'graph' => $active->graph, 'published_by' => 'teste']);
        $second->forceFill(['published_version_id' => $version->id])->save();
        $team = ($this->team)('paulo', [$this->flow->agents['clara']->id]);
        // Dois fluxos possíveis: é preciso escolher.
        expect(fn () => app(TeamWebhooks::class)->save($team, ['enabled' => true]))->toThrow(InvalidArgumentException::class);
        $other = app(TeamWebhooks::class)->save($team, ['enabled' => true, 'workflow_id' => $second->id]);
        $other->forceFill(['wait_s' => 0])->saveQuietly();

        return [$second, $other];
    });

    ($this->send)([[7, 'igual']])->assertOk();
    ($this->send)([[7, 'outra equipe']], token: $other->token)->assertOk();

    ($this->as)(function () use ($second, $other) {
        $repository = app(WorkflowRepository::class);
        expect(Conversation::query()->count())->toBe(2)
            ->and($repository->versionFor(Conversation::query()->where('api_client_id', $other->api_client_id)->sole())->workflow_id)->toBe($second->id)
            ->and($repository->versionFor(Conversation::query()->where('api_client_id', $this->webhook->api_client_id)->sole())->workflow_id)->not->toBe($second->id);
    });
});

it('configurações: liga por equipe, troca o endereço, e só o admin mexe', function () {
    $url = "/painel/{$this->tenant->slug}/configuracoes";
    $id = $this->marta->id();
    $this->actingAs(Panel::user(Role::Admin, tenant: $this->tenant));

    $this->get($url)->assertInertia(fn (Assert $p) => $p->component('Settings/Index')->where('webhooks.0.name', 'Equipe Marta')->where('webhooks.0.enabled', true)
        ->where('webhooks.0.url', fn (string $v) => str_ends_with($v, '/api/webhook/'.$this->webhook->token))->has('webhooks.0.workflows', 1));
    $this->put("$url/webhooks/$id", ['enabled' => false])->assertSessionHas('status');
    $this->put("$url/webhooks/$id", ['wait_s' => 999])->assertSessionHasErrors('wait_s');
    $this->post("$url/webhooks/$id/novo-endereco")->assertSessionHas('status');

    $fresh = ($this->as)(fn () => TeamWebhook::query()->sole());
    expect($fresh->enabled)->toBeFalse()->and($fresh->token)->not->toBe($this->webhook->token)
        ->and(DB::table('team_webhooks')->value('token'))->not->toContain($fresh->token);
    ($this->send)()->assertNotFound();

    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));
    $this->put("$url/webhooks/$id", ['enabled' => true])->assertForbidden();
});

it('baixa do link principal e, se falhar, da Meta com o token, que não vai para outro endereço', function () {
    $this->app->instance(HostResolver::class, new class implements HostResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
    $meta = 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1&hash=x';
    $image = SyntheticMedia::jpeg(SyntheticMedia::selfie());
    Http::fake(['bom.test/*' => Http::response($image), 'vencido.test/*' => Http::response('', 403),
        'lookaside.fbsbx.com/*' => fn ($r) => $r->hasHeader('Authorization', 'Bearer token-meta') ? Http::response($image) : Http::response('', 401)]);

    $receive = function (int $id, ?string $url) use ($meta): MessageAttachment {
        $payload = ($this->payload)([[$id, null, 'image', $url]]);
        $payload['messages'][0]['media_url_original'] = $meta;
        $this->postJson('/api/webhook/'.$this->webhook->token, $payload)->assertOk();
        $file = ($this->as)(fn () => MessageAttachment::query()->orderByDesc('id')->first());
        (new AnalyzeAttachmentJob($this->tenant->id, $file->id))->handle(app(TenantContext::class), app(MediaPipeline::class));

        return ($this->as)(fn () => $file->fresh());
    };

    // Sem token, o principal basta; com ele vencido, a falha aparece.
    expect($receive(1, 'https://bom.test/foto.jpg')->status)->toBe('analyzed');
    Http::assertSentCount(1);
    expect($receive(2, 'https://vencido.test/foto.jpg')->status)->toBe('failed');

    ($this->as)(fn () => $this->webhook->update(['meta_token' => 'token-meta']));
    expect($receive(3, 'https://vencido.test/foto.jpg')->status)->toBe('analyzed')
        ->and($receive(4, null)->status)->toBe('analyzed');
    Http::assertNotSent(fn ($r) => ! str_contains($r->url(), 'lookaside.fbsbx.com') && $r->hasHeader('Authorization'));
});

it('guarda o token da Meta sem devolvê-lo ao painel nem à auditoria', function () {
    $url = "/painel/{$this->tenant->slug}/configuracoes";
    $this->actingAs(Panel::user(Role::Admin, tenant: $this->tenant));
    $this->put("$url/webhooks/{$this->marta->id()}", ['meta_token' => 'EAAsegredo'])->assertSessionHas('status');

    expect(($this->as)(fn () => $this->webhook->fresh()->meta_token))->toBe('EAAsegredo')
        ->and(DB::table('team_webhooks')->value('meta_token'))->not->toContain('EAAsegredo')
        ->and(json_encode(DB::table('audit_logs')->get()))->not->toContain('EAAsegredo');
    $this->get($url)->assertInertia(fn (Assert $p) => $p->where('webhooks.0.hasMetaToken', true)->missing('webhooks.0.meta_token'))->assertDontSee('EAAsegredo');
});

it('histórico: guarda o que chegou e o que foi respondido, inclusive o que foi recusado', function () {
    ($this->send)([[1, 'oi']])->assertOk();
    $this->postJson('/api/webhook/'.$this->webhook->token, ['contact' => ['wa_id' => '5584999990000']], ['Authorization' => 'Bearer segredo'])->assertStatus(422);
    ($this->as)(fn () => $this->webhook->forceFill(['enabled' => false])->save());
    ($this->send)([[2, 'oi de novo']])->assertForbidden();
    ($this->send)([[3, 'x']], [], str_repeat('a', 48))->assertNotFound(); // endereço desconhecido: não dá para saber de quem é

    $rows = ($this->as)(fn () => WebhookReceipt::query()->orderBy('received_at')->get());
    expect($rows)->toHaveCount(3)
        ->and($rows[0])->http_status->toBe(200)->contact->toBe('5584999990000')->messages_count->toBe(1)->duration_ms->not->toBeNull()
        ->and(json_decode($rows[0]->body, true)['messages'][0]['body'])->toBe('oi')
        ->and($rows[1])->http_status->toBe(422)->result->toBe('rejeitada')
        ->and($rows[1]->headers)->not->toHaveKey('authorization') // segredos do pedido não vão para o histórico
        ->and($rows[2])->http_status->toBe(403)->result->toBe('rejeitada')->error_code->toBe('webhook_disabled');
});

it('histórico: o painel mostra, filtra e só o admin enxerga', function () {
    ($this->send)([[1, 'oi']])->assertOk();
    ($this->send)([[2, 'olá']], ['contact' => ['wa_id' => '5584888880000']])->assertOk();
    $url = "/painel/{$this->tenant->slug}/webhooks/historico";

    $this->actingAs(Panel::user(Role::Admin, tenant: $this->tenant));
    $this->get($url)->assertInertia(fn (Assert $p) => $p->component('Webhooks/History')->has('receipts.data', 2)->where('receipts.data.0.team', 'Equipe Marta'));
    $this->get("$url?contato=8888")->assertInertia(fn (Assert $p) => $p->has('receipts.data', 1)->where('receipts.data.0.contact', '5584888880000'));
    $id = ($this->as)(fn () => WebhookReceipt::query()->where('contact', '5584888880000')->value('id'));
    $this->get("$url?ver=$id")->assertInertia(fn (Assert $p) => $p->where('selected.id', $id)->where('selected.body', fn (string $b) => json_decode($b, true)['messages'][0]['body'] === 'olá'));

    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));
    $this->get($url)->assertForbidden();
});

it('histórico: o expurgo apaga só o que passou do prazo', function () {
    ($this->send)([[1, 'oi']])->assertOk();
    $this->travel(91)->days();
    ($this->send)([[2, 'oi']])->assertOk();

    $this->artisan('ane:purge-webhook-receipts')->assertSuccessful();

    expect(($this->as)(fn () => WebhookReceipt::query()->count()))->toBe(1);
});

it('com o envio pela Meta ligado, o texto antes da imagem segue na resposta e a imagem com o que vem depois sai pela Meta, na ordem, avisando o agregador', function () {
    Queue::fake();
    $this->webhook->forceFill(['meta_token' => 'token-meta', 'send_images' => true, 'outbound_log_url' => 'https://agregador.test/api/n8n/log-outbound', 'outbound_sent_by' => 'cobranca'])->saveQuietly();
    $url = 'https://app.test/saida/t/exemplo.png?signature=abc';
    $seed = fn () => ($this->as)(fn () => Delivery::create(['conversation_id' => Conversation::query()->sole()->id, 'api_client_id' => $this->webhook->api_client_id, 'delivery_seq' => Delivery::query()->max('delivery_seq') + 1,
        'event' => Delivery::EVENT_RESPONSE_READY, 'status' => DeliveryStatus::Skipped, 'payload' => ['messages' => [
            ['seq' => 1, 'type' => 'text', 'text' => 'Preciso da sua conta.'], ['seq' => 2, 'type' => 'image', 'text' => '', 'image_url' => $url],
            ['seq' => 3, 'type' => 'text', 'text' => 'Enviei um exemplo de foto.', 'delay_ms' => 1500],
        ]]]));
    $call = fn (int $id) => ($this->send)([[$id, 'oi']], ['number' => ['phone_number_id' => '1581189455078390']]);

    ($this->send)([[1, 'oi']])->assertOk();
    $seed();
    $call(2)->assertOk()->assertHeader('Ane-Status', 'respondida')->assertExactJson([['reply' => 'Preciso da sua conta.']]);
    Queue::assertPushed(SendWhatsAppRepliesJob::class, fn ($job) => $job->phoneNumberId === '1581189455078390' && $job->to === '5584999990000' && $job->delay === 3
        && array_column($job->messages, 'type') === ['image', 'text'] && $job->messages[0]['image_url'] === $url);

    // O job manda cada item pela Meta, na ordem, e avisa o agregador (sem autenticação) com o wamid de cada um.
    Http::fake(['graph.facebook.com/*' => Http::sequence()->push(['messages' => [['id' => 'wamid.IMG']]])->push(['messages' => [['id' => 'wamid.TXT']]]), 'agregador.test/*' => Http::response(['ok' => true])]);
    $job = Queue::pushedJobs()[SendWhatsAppRepliesJob::class][0]['job'];
    $this->travelTo(now()); // sem esperar de verdade entre as mensagens
    $job->handle(app(TenantContext::class), app(WhatsAppSender::class));
    $sent = Http::recorded()->map(fn ($pair) => $pair[0])->values();
    expect($sent->map(fn ($r) => parse_url($r->url(), PHP_URL_HOST).'|'.($r['type'] ?? '?'))->all())->toBe([
        'graph.facebook.com|image', 'agregador.test|image', 'graph.facebook.com|text', 'agregador.test|text']);
    expect($sent[0]->hasHeader('Authorization', 'Bearer token-meta'))->toBeTrue()->and($sent[0]['image']['link'])->toBe($url)->and($sent[0]['to'])->toBe('5584999990000')
        ->and($sent[1]->hasHeader('Authorization'))->toBeFalse()->and($sent[1]['wamid'])->toBe('wamid.IMG')->and($sent[1]['media_link'])->toBe($url)->and($sent[1]['sent_by'])->toBe('cobranca')
        ->and($sent[2]['text']['body'])->toBe('Enviei um exemplo de foto.')->and($sent[3]['body'])->toBe('Enviei um exemplo de foto.')->and($sent[3]['wamid'])->toBe('wamid.TXT');
});

it('envio pela Meta desligado ou sem o token: tudo segue na resposta, a imagem como link', function () {
    $url = 'https://app.test/saida/t/exemplo.png?signature=abc';
    $seed = fn () => ($this->as)(fn () => Delivery::create(['conversation_id' => Conversation::query()->sole()->id, 'api_client_id' => $this->webhook->api_client_id, 'delivery_seq' => Delivery::query()->max('delivery_seq') + 1,
        'event' => Delivery::EVENT_RESPONSE_READY, 'status' => DeliveryStatus::Skipped, 'payload' => ['messages' => [
            ['seq' => 1, 'type' => 'text', 'text' => 'Segue:'], ['seq' => 2, 'type' => 'image', 'text' => '', 'image_url' => $url]]]]));
    $call = fn (int $id) => ($this->send)([[$id, 'oi']], ['number' => ['phone_number_id' => '1581189455078390']]);
    $expected = [['reply' => "Segue:\n\n$url"]];
    Queue::fake();
    ($this->send)([[1, 'oi']])->assertOk();

    $seed();
    $call(2)->assertOk()->assertExactJson($expected); // desligado
    $this->webhook->forceFill(['send_images' => true])->saveQuietly();
    $seed();
    $call(3)->assertOk()->assertExactJson($expected); // sem token da Meta
    Queue::assertNotPushed(SendWhatsAppRepliesJob::class);

});
