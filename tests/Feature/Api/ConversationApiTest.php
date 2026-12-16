<?php

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->url = '/api/v1/conversations/'.rawurlencode('conta1:+5584999990000');
});

it('mostra o estado da conversa (chave com percent-encoding)', function () {
    $this->postMessage($this->key, $this->messagePayload());

    $this->withToken($this->key)->getJson($this->url)
        ->assertOk()
        ->assertJsonPath('conversation_key', 'conta1:+5584999990000')
        ->assertJsonPath('status', 'em_andamento')
        ->assertJsonPath('last_seq', 1)
        ->assertJsonPath('etapa', null);
});

it('devolve 404 para conversa inexistente e 400 para chave fora do formato', function () {
    $this->withToken($this->key)->getJson('/api/v1/conversations/conta1:nada')->assertStatus(404)->assertJsonPath('code', 'not_found');
    $this->withToken($this->key)->getJson('/api/v1/conversations/SEM_FORMATO')->assertStatus(400)->assertJsonPath('code', 'invalid_conversation_key');
});

it('não há mais handoff nem resume na API (plataforma só de agentes de IA)', function () {
    $this->postMessage($this->key, $this->messagePayload());

    $this->withToken($this->key)->postJson($this->url.'/handoff')->assertNotFound();
    $this->withToken($this->key)->postJson($this->url.'/resume')->assertNotFound();
});

it('mostra o agente responsável e o fluxo que atendeu', function () {
    $this->postMessage($this->key, $this->messagePayload());

    $this->withToken($this->key)->getJson($this->url)
        ->assertOk()
        ->assertJsonPath('agente_responsavel', null)
        ->assertJsonPath('flow_version', null)
        ->assertJsonPath('aguardando_resposta', false);
});
