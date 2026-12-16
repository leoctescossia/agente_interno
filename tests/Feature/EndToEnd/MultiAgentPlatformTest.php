<?php

/*
 * Ponta a ponta (fase G): o caminho completo da plataforma com os drivers REAIS de três provedores
 * (OpenAI, OpenRouter e Anthropic), só com o HTTP simulado. Cobre: API de entrada → motor em grafo →
 * passagem de vez → consulta entre agentes (ferramenta) → resposta final → callback assinado →
 * consulta da conversa → turno seguinte retomando no responsável → painel (execução e custos).
 */

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Providers\DriverRegistry;
use App\Domain\Ai\Providers\Drivers\AnthropicDriver;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Runtime\Models\ExecutionEvent;
use App\Domain\Ai\Runtime\Models\ExecutionStep;
use App\Domain\Ai\Workflows\WorkflowService;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Delivery\Callback\CallbackSigner;
use App\Domain\Delivery\DeliveryDispatcher;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Events\ExecutionUpdated;
use App\Jobs\DeliverJob;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\Panel;

/** Corpo SSE (eventos `data:`; com `event:` para a Anthropic). */
function e2eSse(array $events, bool $named = false): string
{
    $out = '';
    foreach ($events as $event) {
        $out .= ($named ? 'event: '.$event['type']."\n" : '').'data: '.json_encode($event, JSON_UNESCAPED_UNICODE)."\n\n";
    }

    return $out;
}

/** Saída no contrato, como texto que o modelo devolveria. */
function e2eOut(array $over): string
{
    return (string) json_encode(json_decode(AgentFlow::out($over)->text, true), JSON_UNESCAPED_UNICODE);
}

/** OpenAI (Responses API): texto em pedaços e uso. */
function openAiReply(string $text, string $reasoning = ''): string
{
    return e2eSse(array_values(array_filter([
        $reasoning !== '' ? ['type' => 'response.reasoning_summary_text.delta', 'delta' => $reasoning] : null,
        ['type' => 'response.output_text.delta', 'delta' => mb_substr($text, 0, 20)],
        ['type' => 'response.output_text.delta', 'delta' => mb_substr($text, 20)],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_'.uniqid(), 'model' => 'gpt-e2e', 'status' => 'completed', 'output' => [],
            'usage' => ['input_tokens' => 1000, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 100, 'output_tokens_details' => ['reasoning_tokens' => 0]]]],
    ])));
}

/** OpenRouter (Chat Completions): texto ou chamada de ferramenta, com o custo informado pelo provedor. */
function openRouterReply(?string $text, ?array $toolCall = null): string
{
    $delta = $toolCall !== null
        ? ['tool_calls' => [['index' => 0, 'id' => $toolCall['id'], 'function' => ['name' => $toolCall['name'], 'arguments' => json_encode($toolCall['arguments'], JSON_UNESCAPED_UNICODE)]]]]
        : ['content' => $text];

    return e2eSse([
        ['id' => 'gen-'.uniqid(), 'model' => 'vendor/modelo-e2e', 'choices' => [['delta' => $delta, 'finish_reason' => $toolCall !== null ? 'tool_calls' : 'stop']]],
        ['id' => 'gen-x', 'choices' => [], 'usage' => ['prompt_tokens' => 800, 'completion_tokens' => 80, 'cost' => 0.0005]],
    ])."data: [DONE]\n\n";
}

/** Anthropic (Messages, streaming): resposta em texto, com raciocínio resumido. */
function anthropicReply(string $text, string $thinking): PsrResponse
{
    return new PsrResponse(200, ['Content-Type' => 'text/event-stream'], e2eSse([
        ['type' => 'message_start', 'message' => ['id' => 'msg_e2e', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-e2e', 'content' => [],
            'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 600, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => $thinking]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => $text]],
        ['type' => 'content_block_stop', 'index' => 1],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 60]],
        ['type' => 'message_stop'],
    ], named: true));
}

beforeEach(function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
    ['key' => $this->key, 'tenant' => $this->tenant, 'secret' => $this->secret] = $this->makeClient(slug: 'empresa-e2e');
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);

    // Anthropic pelo SDK oficial com transporte Guzzle simulado; OpenAI e OpenRouter pelo Http do Laravel.
    $this->anthropicHistory = [];
    $this->anthropicQueue = new MockHandler;
    $stack = HandlerStack::create($this->anthropicQueue);
    $stack->push(Middleware::history($this->anthropicHistory));
    app(DriverRegistry::class)->fake(ProviderType::Anthropic, new AnthropicDriver(new GuzzleClient(['handler' => $stack])));

    $this->agents = ($this->as)(function () {
        $caps = ['tools' => true, 'structured_output' => true, 'reasoning' => true, 'effort' => true];
        $model = function (ProviderType $type, string $name, array $price = []) use ($caps) {
            $connection = ProviderConnection::create(['name' => $type->value, 'type' => $type, 'api_key' => 'sk-e2e-'.$type->value]);

            return ProviderModel::create(['connection_id' => $connection->id, 'model' => $name, 'label' => $name, 'enabled' => true, 'capabilities' => $caps, ...$price]);
        };
        $models = [
            'recepcao' => $model(ProviderType::OpenAi, 'gpt-e2e', ['input_per_mtok_micros' => 2_000_000, 'output_per_mtok_micros' => 8_000_000]),
            'especialista' => $model(ProviderType::OpenRouter, 'vendor/modelo-e2e'),
            'analista' => $model(ProviderType::Anthropic, 'claude-e2e', ['input_per_mtok_micros' => 3_000_000, 'output_per_mtok_micros' => 15_000_000]),
        ];

        $service = app(AgentService::class);
        $agents = [];
        foreach ($models as $key => $providerModel) {
            $agent = $service->create(['name' => ucfirst($key), 'role' => "Papel de $key", 'instructions' => "Instruções de $key",
                'prompt' => "Você é $key.", 'provider_model_id' => $providerModel->id, 'show_reasoning' => true]);
            $service->publish($agent, 'e2e');
            $agents[$key] = $agent->fresh();
        }

        // Gatilho (retoma o responsável) → Recepção; Recepção passa a vez para Especialista; Especialista consulta Analista.
        $graph = AgentFlow::defaultGraph(['recepcao' => $agents['recepcao'], 'especialista' => $agents['especialista']]);
        $graph['nodes'][] = ['id' => 'a_analista', 'type' => 'agente', 'position' => ['x' => 640, 'y' => 300], 'data' => ['agent_id' => $agents['analista']->id]];
        $graph['edges'][] = ['id' => 'e_consulta', 'source' => 'a_especialista', 'target' => 'a_analista', 'type' => 'consulta'];
        $workflows = app(WorkflowService::class);
        $workflow = $workflows->create('Atendimento e2e');
        $workflows->saveDraft($workflow, $graph);
        $workflows->publish($workflow, 'e2e');
        $workflows->activate($workflow);

        return $agents;
    });

    $this->turn = function (string $text) {
        $id = $this->postMessage($this->key, $this->messagePayload(['text' => $text]))->assertAccepted()->json('turn_id');
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));

        return ($this->as)(fn () => Turn::query()->findOrFail($id));
    };
    $this->deliverAll = function () {
        foreach (($this->as)(fn () => Delivery::query()->where('status', 'pending')->orderBy('delivery_seq')->pluck('id')) as $id) {
            (new DeliverJob($this->tenant->id, $id))->handle(app(TenantContext::class), app(DeliveryDispatcher::class));
        }
    };
});

it('atende com três agentes em três provedores: passagem de vez, consulta, callback, retomada e painel', function () {
    Http::fake([
        'api.openai.com/v1/responses' => Http::sequence()
            ->push(openAiReply(e2eOut(['etapa' => 'qualificacao', 'motivo_etapa' => 'informou o consumo', 'acao' => 'transferir',
                'transferir_para' => 'especialista', 'resumo_para_proximo' => 'Cliente gasta 420 kWh e quer proposta.',
                'mensagens' => ['Vou te passar para o especialista.'], 'dados' => [AgentFlow::field('consumo_kwh', '420')]]), 'Consumo informado; especialista calcula.')),
        'openrouter.ai/api/v1/chat/completions' => Http::sequence()
            ->push(openRouterReply(null, ['id' => 'tc1', 'name' => 'consultar_agente', 'arguments' => ['agente' => 'analista', 'pergunta' => 'Economia para 420 kWh?']]))
            ->push(openRouterReply(e2eOut(['etapa' => 'proposta', 'motivo_etapa' => 'economia calculada',
                'mensagens' => ['Com 420 kWh, sua economia estimada é de 85%.', 'Pode me mandar seu CPF para eu gerar a proposta?']])))
            ->push(openRouterReply(e2eOut(['etapa' => 'proposta', 'motivo_etapa' => 'aguardando CPF', 'mensagens' => ['Perfeito, aguardo o CPF.']]))),
        'caller.test/*' => Http::response('ok', 200),
    ]);
    $this->anthropicQueue->append(anthropicReply('Economia estimada de 85% com 420 kWh.', 'Tarifa média vezes consumo.'));

    // 1º turno: Recepção (OpenAI) passa a vez; Especialista (OpenRouter) consulta o Analista (Anthropic) e responde.
    $turn = ($this->turn)('Oi! Gasto uns 420 kWh e quero uma proposta.');
    expect($turn->status->value)->toBe('committed')
        ->and($turn->error)->toBeNull();

    ($this->as)(function () use ($turn) {
        $execution = Execution::query()->where('turn_id', $turn->id)->sole();
        expect($execution->status)->toBe('ok')
            ->and($execution->output['mensagens'])->toBe(['Vou te passar para o especialista.', 'Com 420 kWh, sua economia estimada é de 85%.', 'Pode me mandar seu CPF para eu gerar a proposta?'])
            ->and(ExecutionStep::query()->where('execution_id', $execution->id)->orderBy('seq')->pluck('kind')->all())->toBe(['no', 'no', 'consulta', 'no'])
            ->and(ExecutionEvent::query()->where('execution_id', $execution->id)->where('type', 'agent.transfer')->sole()->payload)->toMatchArray(['from' => 'recepcao', 'to' => 'especialista'])
            ->and(ExecutionEvent::query()->where('execution_id', $execution->id)->where('type', 'agent.mention')->sole()->payload)->toMatchArray(['from' => 'especialista', 'to' => 'analista']);

        // Custo por provedor: preço do catálogo (OpenAI, Anthropic) e custo informado (OpenRouter).
        $costs = LlmCall::query()->where('turn_id', $turn->id)->pluck('cost_micros', 'model')->all();
        expect($costs)->toBe(['gpt-e2e' => 2000 + 800, 'vendor/modelo-e2e' => 500, 'claude-e2e' => 1800 + 900]);
    });

    // O pedido a cada provedor saiu com o modelo e o prompt do agente certo; o especialista recebeu o resumo da passagem.
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.openai.com') && $r['model'] === 'gpt-e2e' && str_contains((string) $r['instructions'], 'Você é recepcao.'));
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'openrouter.ai') && $r['model'] === 'vendor/modelo-e2e'
        && str_contains(json_encode($r['messages'], JSON_UNESCAPED_UNICODE), 'Cliente gasta 420 kWh e quer proposta.'));
    $anthropicBody = json_decode((string) $this->anthropicHistory[0]['request']->getBody(), true);
    expect($anthropicBody['model'])->toBe('claude-e2e')
        ->and(json_encode($anthropicBody, JSON_UNESCAPED_UNICODE))->toContain('Economia para 420 kWh?');

    // Callback assinado com as três mensagens, na ordem.
    ($this->deliverAll)();
    Http::assertSent(function (Request $r) {
        if (! str_contains($r->url(), 'caller.test')) {
            return false;
        }
        $body = json_decode($r->body(), true);

        return CallbackSigner::verify($r->header('Ane-Signature')[0], $r->body(), $this->secret, now: now()->getTimestamp())
            && $body['event'] === 'response.ready'
            && array_column($body['messages'], 'text') === ['Vou te passar para o especialista.', 'Com 420 kWh, sua economia estimada é de 85%.', 'Pode me mandar seu CPF para eu gerar a proposta?'];
    });

    // A API mostra a conversa na etapa e com o responsável novos.
    $this->withToken($this->key)->getJson('/api/v1/conversations/conta1:+5584999990000')->assertOk()
        ->assertJsonPath('etapa', 'proposta')
        ->assertJsonPath('agente_responsavel', 'especialista')
        ->assertJsonPath('flow_version', 'Atendimento e2e v1');

    // 2º turno: retoma direto no Especialista (sem passar pela Recepção nem pela OpenAI).
    $second = ($this->turn)('Já te mando.');
    expect($second->status->value)->toBe('committed');
    expect(Http::recorded(fn (Request $r) => str_contains($r->url(), 'api.openai.com'))->count())->toBe(1)
        ->and(Http::recorded(fn (Request $r) => str_contains($r->url(), 'openrouter.ai'))->count())->toBe(3);
    ($this->as)(fn () => expect(Execution::query()->where('turn_id', $second->id)->sole()->output['mensagens'])->toBe(['Perfeito, aguardo o CPF.']));

    // Painel: a execução aparece com os passos, o raciocínio e o custo; a tela de custos separa os modelos.
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));
    $executionId = ($this->as)(fn () => Execution::query()->where('turn_id', $turn->id)->value('id'));
    $this->get("/painel/empresa-e2e/execucoes/{$executionId}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Executions/Index')
        ->where('selected.id', $executionId)
        ->has('selected.steps', 4)
        ->where('selected.steps.2.kind', 'consulta')
        ->where('selected.steps.2.reasoning', 'Tarifa média vezes consumo.')
        ->etc());
    $this->get('/painel/empresa-e2e/custos?dias=7')->assertInertia(fn (Assert $page) => $page
        ->where('total', 2800 + 500 * 3 + 2700)
        ->has('byModel', 3));
});

it('Reverb fora não atrasa nem derruba o turno: a transmissão é abandonada na primeira falha', function () {
    Http::fake([
        'api.openai.com/v1/responses' => Http::response(openAiReply(e2eOut(['mensagens' => ['Olá!']]), 'pensando')),
        'caller.test/*' => Http::response('ok', 200),
    ]);
    $attempts = 0;
    Event::listen(ExecutionUpdated::class, function () use (&$attempts) {
        $attempts++;
        throw new RuntimeException('Reverb fora do ar');
    });

    $turn = ($this->turn)('oi');

    expect($turn->status->value)->toBe('committed')
        ->and($attempts)->toBe(1)
        ->and(($this->as)(fn () => ExecutionEvent::query()->count()))->toBeGreaterThan(3); // gravado mesmo sem tempo real
});
