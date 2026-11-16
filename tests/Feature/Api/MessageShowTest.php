<?php

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    config(['ane.wait.poll_ms' => 20]);
});

it('consulta a mensagem pelo id', function () {
    $id = $this->postMessage($this->key, $this->messagePayload(['message_id' => 'ext-9']))->json('id');

    $this->withToken($this->key)->getJson("/api/v1/messages/$id")
        ->assertOk()
        ->assertJsonPath('message_id', 'ext-9')
        ->assertJsonPath('status', 'queued');
});

it('long-poll devolve o estado atual ao esgotar o wait', function () {
    $id = $this->postMessage($this->key, $this->messagePayload())->json('id');

    $started = microtime(true);
    $this->withToken($this->key)->getJson("/api/v1/messages/$id?wait=1")->assertOk()->assertJsonPath('status', 'queued');

    expect(microtime(true) - $started)->toBeGreaterThanOrEqual(0.9);
});

it('valida o parâmetro wait', function (string $wait) {
    $id = $this->postMessage($this->key, $this->messagePayload())->json('id');

    $this->withToken($this->key)->getJson("/api/v1/messages/$id?wait=$wait")->assertStatus(422)->assertJsonPath('errors.0.field', 'wait');
})->with(['0', '26', 'abc']);

it('devolve 404 para id inexistente ou malformado', function () {
    $this->withToken($this->key)->getJson('/api/v1/messages/01a1e4b3-0000-7000-8000-000000000000')->assertStatus(404);
    $this->withToken($this->key)->getJson('/api/v1/messages/nao-e-uuid')->assertStatus(404);
});

it('normaliza telefones para E.164', function () {
    $this->withToken($this->key)->getJson('/api/v1/phone-numbers/normalize?number='.urlencode('(84) 99999-0000'))
        ->assertOk()
        ->assertExactJson(['valid' => true, 'e164' => '+5584999990000', 'type' => 'mobile', 'region' => 'BR']);

    $this->withToken($this->key)->getJson('/api/v1/phone-numbers/normalize?number=123')
        ->assertOk()->assertJsonPath('valid', false);

    $this->withToken($this->key)->getJson('/api/v1/phone-numbers/normalize?number=1&region=br')->assertStatus(422);
});
