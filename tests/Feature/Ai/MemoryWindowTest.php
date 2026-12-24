<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Memory\MemoryWindow;
use App\Domain\Memory\StateRepository;
use App\Domain\Panel\Role;
use Tests\Support\AgentFlow;
use Tests\Support\Panel;

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant->fresh(), $fn);
    $this->flow = ($this->as)(fn () => AgentFlow::make());
    $this->limit = function (?int $days): void {
        $settings = $this->tenant->fresh()->settings;
        data_set($settings, MemoryWindow::SETTING, $days);
        $this->tenant->fresh()->forceFill(['settings' => $settings])->save();
    };
    // Devolve o contexto que o modelo recebeu.
    $this->say = function (string $id, string $text, array $out = []): string {
        $this->flow->driver->push(AgentFlow::out($out));
        $turn = $this->postMessage($this->key, $this->messagePayload(['text' => $text, 'message_id' => $id]))->json('turn_id');
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($turn));

        return (string) json_encode(end($this->flow->driver->requests), JSON_UNESCAPED_UNICODE);
    };
    ($this->say)('a', 'mensagem antiga', ['mensagens' => ['resposta antiga'], 'notas' => 'nota antiga', 'dados' => [AgentFlow::field('nome_cliente', 'Ana Lima')]]);
    $this->travel(5)->days();
});

it('sem limite, o agente lembra de tudo', function () {
    expect(($this->say)('b', 'voltei'))->toContain('mensagem antiga', 'resposta antiga', 'nota antiga', 'Ana Lima');
});

it('com limite, mensagens e notas antigas saem da memória, mas os dados do cliente ficam e nada é apagado', function () {
    ($this->limit)(3);
    expect(($this->say)('b', 'voltei', ['mensagens' => ['resposta nova']]))->not->toContain('mensagem antiga')->not->toContain('resposta antiga')->not->toContain('nota antiga')
        ->not->toContain('(primeiro contato)')->toContain('Não é o primeiro contato', 'Ana Lima', 'voltei');
    expect(($this->say)('c', 'mais uma'))->toContain('voltei', 'resposta nova');

    ($this->as)(function () {
        expect(Message::query()->pluck('content')->all())->toContain('mensagem antiga', 'resposta antiga')
            ->and(app(StateRepository::class)->load(Conversation::query()->sole())->field('nome_cliente')->valor)->toBe('Ana Lima');
    });
});

it('mensagens dentro do prazo continuam na memória', function () {
    ($this->limit)(7);
    expect(($this->say)('b', 'voltei'))->toContain('mensagem antiga')->not->toContain('Não é o primeiro contato');
});

it('a opção fica em Configurações, só para admin, e pode voltar a não ter limite', function () {
    $url = "/painel/{$this->tenant->slug}/configuracoes";
    $days = fn () => MemoryWindow::days($this->tenant->fresh());
    $this->actingAs(Panel::user(Role::Admin, [], $this->tenant));
    $this->put($url, ['memory_days' => 30])->assertSessionHasNoErrors();
    expect($days())->toBe(30);
    $this->get($url)->assertInertia(fn ($page) => $page->where('memoryDays', 30));
    $this->put($url, ['memory_days' => 0])->assertSessionHasErrors('memory_days');
    $this->put($url, ['memory_days' => null])->assertSessionHasNoErrors();
    expect($days())->toBeNull();
    $this->actingAs(Panel::user(Role::Leitura, [], $this->tenant))->put($url, ['memory_days' => 1])->assertForbidden();
});
