<?php

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Models\Turn;
use App\Jobs\ProcessTurnJob;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
});

it('aceita a mensagem com 202, Location e status queued, e abre um turno com debounce', function () {
    $this->travelTo(now()->startOfSecond());

    $response = $this->postMessage($this->key, $this->messagePayload(['message_id' => 'ext-1', 'text' => 'olá']));

    $response->assertStatus(202)
        ->assertJsonPath('message_id', 'ext-1')
        ->assertJsonPath('seq', 1)
        ->assertJsonPath('status', 'queued')
        ->assertJsonPath('conversation_key', 'conta1:+5584999990000')
        ->assertJsonPath('response', null);
    expect($response->headers->get('Location'))->toEndWith('/api/v1/messages/'.$response->json('id'));

    $this->asTenant($this->tenant, function () use ($response) {
        $turn = Turn::query()->sole();
        expect($turn->status)->toBe(TurnStatus::Collecting)
            ->and($turn->input_from_seq)->toBe(1)
            ->and($turn->input_to_seq)->toBe(1)
            ->and($turn->debounce_deadline->equalTo(now()->addMilliseconds(4000)))->toBeTrue()
            ->and($response->json('turn_id'))->toBe($turn->id);

        // conteúdo criptografado no banco
        $raw = DB::table('messages')->where('id', $response->json('id'))->value('content');
        expect($raw)->not->toContain('olá');
        expect(Message::query()->find($response->json('id'))->content)->toBe('olá');
    });

    Queue::assertPushedOn('turns', ProcessTurnJob::class, fn (ProcessTurnJob $job) => $job->turnId === $response->json('turn_id'));
});

it('é idempotente: reenvio igual devolve 200 com o mesmo recurso, sem nova mensagem', function () {
    $payload = $this->messagePayload(['message_id' => 'ext-dup']);
    $first = $this->postMessage($this->key, $payload)->assertStatus(202);

    $second = $this->postMessage($this->key, $payload)->assertStatus(200);

    expect($second->json('id'))->toBe($first->json('id'));
    $this->asTenant($this->tenant, fn () => expect(Message::query()->count())->toBe(1));
    Queue::assertPushed(ProcessTurnJob::class, 1);
});

it('ignora a URL temporária do anexo ao comparar reenvios', function () {
    $attachment = ['id' => 'a1', 'kind' => 'image', 'mime' => 'image/jpeg', 'url' => 'https://files.test/x?sig=1', 'expires_at' => '2026-11-16T11:00:00Z'];
    $payload = $this->messagePayload(['message_id' => 'ext-url', 'attachments' => [$attachment]]);
    $this->postMessage($this->key, $payload)->assertStatus(202);

    $payload['attachments'][0]['url'] = 'https://files.test/x?sig=2';
    $payload['attachments'][0]['expires_at'] = '2026-11-16T12:00:00Z';

    $this->postMessage($this->key, $payload)->assertStatus(200);
});

it('devolve 409 idempotency_conflict quando o message_id é reutilizado com outro conteúdo', function () {
    $this->postMessage($this->key, $this->messagePayload(['message_id' => 'ext-x', 'text' => 'a']))->assertStatus(202);

    $this->postMessage($this->key, $this->messagePayload(['message_id' => 'ext-x', 'text' => 'b']))
        ->assertStatus(409)
        ->assertJsonPath('code', 'idempotency_conflict');
});

it('permite o mesmo message_id em tenants diferentes', function () {
    ['key' => $otherKey] = $this->makeClient();
    $payload = $this->messagePayload(['message_id' => 'ext-shared']);

    $this->postMessage($this->key, $payload)->assertStatus(202);
    $this->postMessage($otherKey, $payload)->assertStatus(202);
});

it('devolve todas as falhas de validação juntas com códigos estáveis', function () {
    $response = $this->postMessage($this->key, [
        'conversation_key' => 'sem-formato',
        'timestamp' => 'ontem à tarde',
        'attachments' => [['id' => 'a1', 'kind' => 'pdf']],
        'extra' => 1,
    ]);

    $response->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'validation_failed');

    $errors = collect($response->json('errors'))->mapWithKeys(fn ($e) => [$e['field'] => $e['code']]);
    expect($errors->all())->toMatchArray([
        'message_id' => 'required',
        'conversation_key' => 'regex',
        'timestamp' => 'date',
        'attachments.0.kind' => 'in',
    ])->and($errors->keys())->toContain('extra', 'attachments.0.url');
});

it('exige texto ou anexo', function () {
    $payload = $this->messagePayload();
    unset($payload['text']);

    $this->postMessage($this->key, $payload)->assertStatus(422)->assertJsonPath('errors.0.field', 'text');
});

it('rejeita content-type não suportado com 415', function () {
    $this->call('POST', '/api/v1/messages', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->key], 'oi')
        ->assertStatus(415)
        ->assertJsonPath('code', 'unsupported_media_type');
});

it('atribui a sequência pela ordem de chegada, não pelo timestamp informado', function () {
    $this->postMessage($this->key, $this->messagePayload(['message_id' => 'tarde', 'timestamp' => '2026-11-16T12:00:00-03:00']))
        ->assertJsonPath('seq', 1);
    $this->postMessage($this->key, $this->messagePayload(['message_id' => 'cedo', 'timestamp' => '2026-11-16T08:00:00-03:00']))
        ->assertJsonPath('seq', 2);
});

it('aceita anexos por multipart, guarda o arquivo pelo sha256 e o reenvio continua idempotente', function () {
    $file = UploadedFile::fake()->createWithContent('conta.pdf', '%PDF-1.4 conteudo de teste');
    $payload = $this->messagePayload(['message_id' => 'ext-mp', 'text' => null, 'attachments' => [['id' => 'a1', 'kind' => 'document', 'filename' => 'conta.pdf']]]);

    $response = $this->withToken($this->key)->post('/api/v1/messages', [
        'payload' => json_encode($payload),
        'files' => ['a1' => $file],
    ], ['Accept' => 'application/json']);

    $response->assertStatus(202)->assertJsonPath('attachments.0.status', 'stored');

    $this->asTenant($this->tenant, function () {
        $attachment = MessageAttachment::query()->sole();
        expect($attachment->sha256)->toBe(hash('sha256', '%PDF-1.4 conteudo de teste'))
            ->and($attachment->storage_path)->toEndWith($attachment->sha256);
        Storage::disk('media')->assertExists($attachment->storage_path);
    });

    $again = UploadedFile::fake()->createWithContent('conta.pdf', '%PDF-1.4 conteudo de teste');
    $this->withToken($this->key)->post('/api/v1/messages', ['payload' => json_encode($payload), 'files' => ['a1' => $again]], ['Accept' => 'application/json'])
        ->assertStatus(200);
});

it('recusa arquivo sem anexo declarado e anexo com url e arquivo ao mesmo tempo', function () {
    $payload = $this->messagePayload(['attachments' => [['id' => 'a1', 'kind' => 'image', 'url' => 'https://files.test/a']]]);

    $response = $this->withToken($this->key)->post('/api/v1/messages', [
        'payload' => json_encode($payload),
        'files' => ['a1' => UploadedFile::fake()->image('a.jpg'), 'zz' => UploadedFile::fake()->image('b.jpg')],
    ], ['Accept' => 'application/json']);

    $response->assertStatus(422);
    expect(collect($response->json('errors'))->pluck('field')->all())->toContain('attachments.0.url', 'files.zz');
});

it('recusa multipart sem payload JSON válido', function () {
    $this->withToken($this->key)->post('/api/v1/messages', ['payload' => '{quebrado'], ['Accept' => 'application/json'])
        ->assertStatus(400)->assertJsonPath('code', 'invalid_payload');
});

it('registra mensagem de atendente sem abrir turno', function () {
    $this->postMessage($this->key, $this->messagePayload(['author' => 'atendente']))
        ->assertStatus(202)
        ->assertJsonPath('status', 'no_reply')
        ->assertJsonPath('turn_id', null);

    $this->asTenant($this->tenant, fn () => expect(Turn::query()->count())->toBe(0));
    Queue::assertNothingPushed();
});

it('mensagem do cliente numa conversa encerrada reabre a conversa', function () {
    $this->postMessage($this->key, $this->messagePayload(['message_id' => 'm1']));
    $this->asTenant($this->tenant, function () {
        Conversation::query()->update(['status' => ConversationStatus::Encerrada->value]);
        Turn::query()->update(['status' => TurnStatus::Discarded->value]);
    });

    $this->postMessage($this->key, $this->messagePayload(['message_id' => 'm2']))
        ->assertJsonPath('status', 'queued')
        ->assertJsonPath('seq', 2);
    expect($this->asTenant($this->tenant, fn () => Conversation::query()->sole()->status))->toBe(ConversationStatus::EmAndamento);
});

it('continua aceitando mensagens (202) quando a fila está indisponível', function () {
    Queue::swap(new class extends NullQueue
    {
        public function later($delay, $job, $data = '', $queue = null)
        {
            throw new RuntimeException('Redis fora');
        }

        public function push($job, $data = '', $queue = null)
        {
            throw new RuntimeException('Redis fora');
        }
    });

    $this->postMessage($this->key, $this->messagePayload())->assertStatus(202);
    $this->asTenant($this->tenant, fn () => expect(Turn::query()->sole()->status)->toBe(TurnStatus::Collecting));
});

it('preserva milissegundos nos horários (o debounce depende deles)', function () {
    $this->travelTo(Carbon::parse('2026-11-16 13:00:00.250'));

    $response = $this->postMessage($this->key, $this->messagePayload());

    expect($response->json('received_at'))->toBe('2026-11-16T13:00:00.250Z');
    $this->asTenant($this->tenant, fn () => expect(Turn::query()->sole()->debounce_deadline->format('H:i:s.v'))->toBe('13:00:04.250'));
});
