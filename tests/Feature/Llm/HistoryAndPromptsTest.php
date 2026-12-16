<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnContext;
use App\Domain\Llm\Models\PromptVersion;
use App\Domain\Llm\Prompts\PromptRepository;
use App\Domain\Memory\HistoryLoader;
use Illuminate\Support\Str;

beforeEach(function () {
    ['tenant' => $this->tenant, 'key' => $this->key] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);

    /** Cria uma conversa com N interações já respondidas e um turno aberto com uma mensagem nova. */
    $this->conversation = function (int $interactions, string $newText = 'meu nome é Ana') {
        return ($this->as)(function () use ($interactions, $newText) {
            $c = Conversation::create(['conversation_key' => 'c:'.Str::random(8)]);
            $seq = 0;
            for ($i = 1; $i <= $interactions; $i++) {
                $this->travel(1)->seconds();
                Message::create(['conversation_id' => $c->id, 'seq' => ++$seq, 'direction' => 'in', 'role' => 'cliente', 'content' => "pergunta $i", 'received_at' => now()]);
                Message::create(['conversation_id' => $c->id, 'seq' => ++$seq, 'direction' => 'in', 'role' => 'cliente', 'content' => "complemento $i", 'received_at' => now()]);
                Message::create(['conversation_id' => $c->id, 'part' => 1, 'direction' => 'out', 'role' => 'ane', 'content' => "resposta $i", 'received_at' => now()]);
            }
            $this->travel(1)->seconds();
            $turn = Turn::create(['conversation_id' => $c->id, 'status' => 'processing', 'input_from_seq' => $seq + 1, 'input_to_seq' => $seq + 1,
                'first_message_at' => now(), 'last_message_at' => now(), 'debounce_deadline' => now()]);
            Message::create(['conversation_id' => $c->id, 'turn_id' => $turn->id, 'seq' => $seq + 1, 'direction' => 'in', 'role' => 'cliente', 'content' => $newText, 'received_at' => now()]);

            return new TurnContext($this->tenant, $c, $turn, Message::query()->where('turn_id', $turn->id)->get());
        });
    };
});

it('(10) conversa longa: o histórico traz só as últimas N interações, em ordem cronológica, sem o turno atual', function () {
    $ctx = ($this->conversation)(35);

    $history = ($this->as)(fn () => app(HistoryLoader::class)->forTurn($ctx->turn, 30));

    expect(count($history))->toBe(30 * 3)
        ->and($history[0]['texto'])->toBe('pergunta 6')
        ->and(end($history)['texto'])->toBe('resposta 35')
        ->and(array_column($history, 'texto'))->not->toContain('meu nome é Ana');
});

it('o tamanho do histórico é parâmetro (historico.interacoes)', function () {
    $ctx = ($this->conversation)(10);

    $history = ($this->as)(fn () => app(HistoryLoader::class)->forTurn($ctx->turn, 2));

    expect(array_column($history, 'texto'))->toBe(['pergunta 9', 'complemento 9', 'resposta 9', 'pergunta 10', 'complemento 10', 'resposta 10'])
        ->and($history[2]['papel'])->toBe('ane');
});

it('prompts: versão nova quando o arquivo muda e versão do tenant tem precedência', function () {
    $repo = app(PromptRepository::class);
    $v1 = ($this->as)(fn () => $repo->get('media.classificacao'));

    ($this->as)(fn () => PromptVersion::create(['tenant_id' => $this->tenant->id, 'key' => 'media.classificacao', 'version' => 1, 'content' => 'estilo próprio', 'sha256' => hash('sha256', 'x'), 'source' => 'painel']));
    expect(($this->as)(fn () => $repo->get('media.classificacao'))->content)->toBe('estilo próprio');

    PromptVersion::query()->whereKey($v1->id)->update(['sha256' => 'antigo']);
    $this->artisan('ane:prompts:sync')->assertSuccessful();
    expect(PromptVersion::query()->whereNull('tenant_id')->where('key', 'media.classificacao')->where('active', true)->sole()->version)->toBe(2);
});
