<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Tenancy\Exceptions\CrossTenantWrite;
use App\Domain\Tenancy\Exceptions\MissingTenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->a = $this->makeClient();
    $this->b = $this->makeClient();
    $this->msgA = $this->postMessage($this->a['key'], $this->messagePayload(['message_id' => 'a-1']))->json();
});

it('um tenant não lê mensagens nem conversas de outro pela API', function () {
    $this->withToken($this->b['key'])->getJson('/api/v1/messages/'.$this->msgA['id'])->assertStatus(404);
    $this->withToken($this->b['key'])->getJson('/api/v1/conversations/conta1:+5584999990000')->assertStatus(404);
    $this->withToken($this->b['key'])->postJson('/api/v1/conversations/conta1:+5584999990000/handoff')->assertStatus(404);
});

it('a mesma conversation_key em tenants diferentes são conversas diferentes', function () {
    $this->postMessage($this->b['key'], $this->messagePayload(['message_id' => 'b-1']))->assertJsonPath('seq', 1);

    expect(Conversation::query()->withoutGlobalScopes()->count())->toBe(2);
});

it('consultar dados de tenant sem contexto é erro, não vazamento', function () {
    expect(fn () => Message::query()->count())->toThrow(MissingTenantContext::class);
});

it('o escopo global filtra pelo tenant atual', function () {
    $this->postMessage($this->b['key'], $this->messagePayload(['message_id' => 'b-1']));

    $ids = $this->asTenant($this->b['tenant'], fn () => Message::query()->pluck('external_message_id')->all());
    expect($ids)->toBe(['b-1']);
});

it('impede gravar com tenant_id de outro tenant', function () {
    $conversationA = $this->asTenant($this->a['tenant'], fn () => Conversation::query()->sole());

    expect(fn () => $this->asTenant($this->b['tenant'], fn () => Message::create([
        'tenant_id' => $this->a['tenant']->id, 'conversation_id' => $conversationA->id,
        'direction' => 'in', 'role' => 'cliente', 'received_at' => now(),
    ])))->toThrow(CrossTenantWrite::class);
});

it('o banco recusa referência cruzada entre tenants (FK composta)', function () {
    $conversationA = $this->asTenant($this->a['tenant'], fn () => Conversation::query()->sole());

    expect(fn () => DB::table('messages')->insert([
        'id' => (string) Str::uuid7(),
        'tenant_id' => $this->b['tenant']->id,
        'conversation_id' => $conversationA->id,
        'direction' => 'in', 'role' => 'cliente',
        'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('o tenant_id é imutável', function () {
    expect(fn () => $this->asTenant($this->a['tenant'], function () {
        $conversation = Conversation::query()->sole();
        $conversation->tenant_id = $this->b['tenant']->id;
        $conversation->save();
    }))->toThrow(CrossTenantWrite::class);
});
