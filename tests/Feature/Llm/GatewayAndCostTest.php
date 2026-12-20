<?php

use App\Domain\Llm\LlmCallContext;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmGateway;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Llm\Models\ModelPrice;
use Tests\Support\FakeLlmProvider;

beforeEach(function () {
    ['tenant' => $this->tenant] = $this->makeClient();
    $this->req = new LlmRequest('interpreter', 'interpretacao', [['role' => 'user', 'text' => 'x']], promptVersionIds: ['p1']);
    $this->call = fn () => $this->asTenant($this->tenant, fn () => app(LlmGateway::class)->call($this->req, new LlmCallContext));
    $this->calls = fn () => $this->asTenant($this->tenant, fn () => LlmCall::query()->orderBy('created_at')->get());
    ModelPrice::create(['model' => 'gpt-6.1-terra', 'input_per_mtok_micros' => 2_000_000, 'cached_input_per_mtok_micros' => 500_000, 'output_per_mtok_micros' => 8_000_000, 'valid_from' => now()->subDay()]);
});

it('registra cada chamada com tokens, cache e custo pelo preço vigente', function () {
    $this->llm->push('interpretacao', FakeLlmProvider::json(['ok' => 1], 'gpt-6.1-terra', in: 10_000, cached: 8_000, out: 1_000));

    ($this->call)();

    $call = ($this->calls)()->sole();
    // (2.000 × 2 + 8.000 × 0,5 + 1.000 × 8) micro-USD = 16.000 micro-USD = US$ 0,016
    expect($call->cost_micros)->toBe(16_000)
        ->and($call->cached_tokens)->toBe(8_000)
        ->and($call->status)->toBe('ok')
        ->and($call->prompt_versions)->toBe(['p1']);
});

it('usa o preço da vigência certa e registra custo nulo para modelo sem preço', function () {
    ModelPrice::query()->update(['valid_to' => now()->subHour()]);
    ModelPrice::create(['model' => 'gpt-6.1-terra', 'input_per_mtok_micros' => 4_000_000, 'cached_input_per_mtok_micros' => 0, 'output_per_mtok_micros' => 0, 'valid_from' => now()->subHour()]);
    $this->llm->push('interpretacao', FakeLlmProvider::json([], 'gpt-6.1-terra', in: 1_000_000, out: 0));
    $this->llm->push('interpretacao', FakeLlmProvider::json([], 'modelo-sem-preco'));

    ($this->call)();
    config(['ane.llm.slots.interpreter.model' => 'modelo-sem-preco']);
    ($this->call)();

    expect(($this->calls)()->pluck('cost_micros')->all())->toBe([4_000_000, null]);
});

it('sem preço em model_prices, usa a tabela de preços do painel (D-154)', function () {
    ModelPrice::query()->delete();
    $this->llm->push('interpretacao', FakeLlmProvider::json([], 'gpt-6.1-terra', in: 1_000_000, cached: 0, out: 0));

    ($this->call)();

    expect(($this->calls)()->sole()->cost_micros)->toBe(1_000_000);
});

it('cai para o modelo de contingência do slot e registra a falha', function () {
    config(['ane.llm.slots.interpreter.fallback' => 'modelo-reserva']);
    $this->llm->push('interpretacao', new LlmException('timeout'))->push('interpretacao', FakeLlmProvider::json(['ok' => 1], 'modelo-reserva'));

    $response = ($this->call)();

    expect($response->model)->toBe('modelo-reserva')
        ->and(($this->calls)()->pluck('status')->all())->toBe(['error', 'ok'])
        ->and($this->llm->calls[1]['model'])->toBe('modelo-reserva');
});

it('abre o disjuntor após falhas seguidas e deixa de chamar o modelo', function () {
    config(['ane.llm.circuit_breaker.failures' => 2]);
    foreach (range(1, 3) as $_) {
        $this->llm->push('interpretacao', new LlmException('503'));
    }

    foreach (range(1, 3) as $_) {
        try {
            ($this->call)();
        } catch (LlmException) {
        }
    }

    expect($this->llm->calls)->toHaveCount(2);
    expect(fn () => ($this->call)())->toThrow(LlmException::class, 'Disjuntor aberto');
});

it('comando cadastra preço encerrando a vigência anterior', function () {
    $this->artisan('ane:llm:price', ['model' => 'gpt-6.1-terra', 'input' => '1.25', 'cached' => '0.125', 'output' => '10'])->assertSuccessful();

    $prices = ModelPrice::query()->orderBy('valid_from')->get();
    expect($prices)->toHaveCount(2)
        ->and($prices[0]->valid_to)->not->toBeNull()
        ->and($prices[1]->input_per_mtok_micros)->toBe(1_250_000);
});
