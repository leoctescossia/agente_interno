<?php

use App\Domain\Knowledge\KnowledgeBase;
use App\Domain\Knowledge\KnowledgeIndexer;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Knowledge\Tools\KnowledgeSearchTool;
use App\Domain\Knowledge\Tools\ToolCall;
use App\Domain\Knowledge\Tools\ToolContext;
use App\Domain\Knowledge\Tools\ToolRunner;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Llm\Models\ModelPrice;
use App\Domain\Support\Parameters\ParameterSnapshot;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\IndexKnowledgeVersionJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    ['tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn, $tenant = null) => $this->asTenant($tenant ?? $this->tenant, $fn);
    ModelPrice::create(['model' => 'text-embedding-3-small', 'input_per_mtok_micros' => 20_000, 'cached_input_per_mtok_micros' => 0, 'output_per_mtok_micros' => 0, 'valid_from' => now()->subDay()]);

    /** Cadastra, indexa e (opcionalmente) aprova. */
    $this->doc = fn (string $title, string $content, string $category = 'faq', bool $approve = true, $tenant = null) => ($this->as)(function () use ($title, $content, $category, $approve) {
        $version = app(KnowledgeBase::class)->addVersion($title, $category, $content, 'teste');
        app(KnowledgeIndexer::class)->index($version);

        return $approve ? app(KnowledgeBase::class)->approve($version->fresh(), 'ana') : $version->fresh();
    }, $tenant);
    $this->params = fn (array $over = []) => new ParameterSnapshot([...config('ane.parameters'), 'conhecimento.limiar_similaridade' => 0.3, ...$over]);
    $this->search = fn (string $q, array $over = [], $tenant = null) => ($this->as)(fn () => app(ToolRunner::class)->run(KnowledgeSearchTool::NAME, ['consulta' => $q], new ToolContext(($this->params)($over))), $tenant);

    $this->faq = "# Pagamento\n\nO pagamento da mensalidade pode ser feito por boleto bancário ou Pix até o dia do vencimento.\n\n# Cancelamento\n\nO cancelamento pode ser pedido a qualquer momento pelo atendimento, sem multa.";
});

it('cadastra versão e indexa em trechos com embeddings (custo registrado); conteúdo igual não cria versão', function () {
    Queue::fake();
    $version = ($this->as)(fn () => app(KnowledgeBase::class)->addVersion('FAQ', 'faq', $this->faq, 'teste'));
    Queue::assertPushedOn('knowledge', IndexKnowledgeVersionJob::class);
    expect($version->status)->toBe('indexing');

    ($this->as)(fn () => app(KnowledgeIndexer::class)->index($version));
    $version = ($this->as)(fn () => $version->fresh());

    expect($version->status)->toBe('indexed')->and($version->chunk_count)->toBe(2)
        ->and((int) DB::selectOne('select vector_dims(embedding) as d from knowledge_chunks limit 1')->d)->toBe(1536);
    ($this->as)(fn () => expect(LlmCall::query()->where('purpose', 'conhecimento.indexacao')->sole()->cost_micros)->not->toBeNull());

    $same = ($this->as)(fn () => app(KnowledgeBase::class)->addVersion('FAQ', 'faq', $this->faq, 'teste', $version->document));
    expect($same->id)->toBe($version->id);
});

it('só versão indexada pode ser aprovada; aprovar aposenta a aprovada anterior do mesmo documento', function () {
    $v1 = ($this->doc)('FAQ', $this->faq);
    $v2 = ($this->as)(fn () => app(KnowledgeBase::class)->addVersion('FAQ', 'faq', $this->faq."\n\n# Horário\n\nAtendemos das 8h às 18h.", 'teste', $v1->document));

    expect(fn () => ($this->as)(fn () => app(KnowledgeBase::class)->approve($v2)))->toThrow(InvalidArgumentException::class, 'indexadas');

    ($this->as)(fn () => app(KnowledgeIndexer::class)->index($v2));
    ($this->as)(fn () => app(KnowledgeBase::class)->approve($v2->fresh()));

    expect(($this->as)(fn () => $v1->fresh()->status))->toBe('retired')
        ->and(($this->as)(fn () => $v2->fresh()->status))->toBe('approved');
});

it('busca top-k acima do limiar, só em versões aprovadas e só do próprio tenant', function () {
    ($this->doc)('FAQ', $this->faq);
    ($this->doc)('Rascunho', 'O pagamento por cartão de crédito será aceito em breve.', approve: false);
    ['tenant' => $other] = $this->makeClient();
    ($this->doc)('FAQ outro tenant', 'O pagamento por boleto bancário tem desconto exclusivo.', tenant: $other);

    $result = ($this->search)('como faço o pagamento da mensalidade, boleto ou pix?');

    $texts = array_column($result->output['trechos'], 'texto');
    expect($result->ok)->toBeTrue()
        ->and($texts[0])->toContain('boleto bancário ou Pix')
        ->and(implode(' ', $texts))->not->toContain('cartão de crédito')->not->toContain('desconto exclusivo')
        ->and($result->output['trechos'][0]['id'])->toStartWith('kb:');

    expect(($this->search)('previsão do tempo amanhã', ['conhecimento.limiar_similaridade' => 0.3])->output['trechos'])->toBe([]);
});

it('filtra por categoria (playbooks)', function () {
    ($this->doc)('FAQ', $this->faq);
    ($this->doc)('Objeções', 'Se o cliente achar caro, explique que o pagamento é mensal e pode ser cancelado sem multa.', 'playbook:objecoes');

    $result = ($this->as)(fn () => app(ToolRunner::class)->run(KnowledgeSearchTool::NAME, ['consulta' => 'cancelado sem multa', 'categorias' => ['playbook:objecoes']], new ToolContext(($this->params)())));

    expect(array_column($result->output['trechos'], 'categoria'))->each->toBe('playbook:objecoes');
});

it('registra toda chamada, usa cache até a base mudar e respeita o limite por turno', function () {
    ($this->doc)('FAQ', $this->faq);
    $context = new ToolContext(($this->params)(['ferramentas.max_por_turno' => 3]));
    $run = fn (string $q) => ($this->as)(fn () => app(ToolRunner::class)->run(KnowledgeSearchTool::NAME, ['consulta' => $q], $context));

    $first = $run('pagamento por pix');
    $second = $run('pagamento por pix');
    expect($first->cacheHit)->toBeFalse()->and($second->cacheHit)->toBeTrue()->and($second->output)->toBe($first->output);

    ($this->doc)('Novo', 'O pagamento por pix é confirmado na hora.'); // muda a revisão da base
    expect($run('pagamento por pix')->cacheHit)->toBeFalse();

    $limited = $run('outra pergunta');
    expect($limited->ok)->toBeFalse()->and($limited->error)->toBe('limite_por_turno');

    ($this->as)(fn () => expect(ToolCall::query()->orderBy('created_at')->pluck('status')->all())->toBe(['ok', 'ok', 'ok', 'limit']));
});

it('ferramenta desconhecida, entrada inválida ou falha não derrubam o turno', function () {
    $context = new ToolContext(($this->params)());
    $runner = fn () => app(ToolRunner::class);

    expect(($this->as)(fn () => $runner()->run('nao_existe', [], $context))->error)->toBe('ferramenta_desconhecida')
        ->and(($this->as)(fn () => $runner()->run(KnowledgeSearchTool::NAME, ['consulta' => 1], $context))->error)->toBe('entrada_invalida');

    ($this->doc)('FAQ', $this->faq);
    $this->llm->embedFailure = new LlmException('503');
    expect(($this->as)(fn () => $runner()->run(KnowledgeSearchTool::NAME, ['consulta' => 'pix agora'], $context))->ok)->toBeFalse();
});

it('base vazia não gasta embedding da consulta', function () {
    expect(($this->search)('qualquer coisa')->output)->toBe(['trechos' => []])
        ->and($this->llm->embeddings)->toBe([]);
});

it('falha de indexação marca a versão como failed', function () {
    $this->llm->embedFailure = new LlmException('modelo inexistente', retryable: false);
    $version = ($this->as)(fn () => app(KnowledgeBase::class)->addVersion('FAQ', 'faq', $this->faq));

    (new IndexKnowledgeVersionJob($this->tenant->id, $version->id))->handle(app(TenantContext::class), app(KnowledgeIndexer::class));

    expect(($this->as)(fn () => $version->fresh())->status)->toBe(KnowledgeDocumentVersion::FAILED);
});

it('comandos: cadastrar, indexar, aprovar e buscar', function () {
    $file = tempnam(sys_get_temp_dir(), 'kb');
    file_put_contents($file, $this->faq);

    $this->artisan('ane:kb:add', ['tenant' => $this->tenant->slug, 'file' => $file, '--title' => 'FAQ', '--sync' => true, '--approve' => true])
        ->expectsOutputToContain('approved (2 trechos)')->assertSuccessful();
    $this->artisan('ane:kb:search', ['tenant' => $this->tenant->slug, 'query' => 'cancelamento sem multa'])
        ->expectsOutputToContain('[faq]')->assertSuccessful();
});

it('etiquetas filtram a busca e voltam nos trechos', function () {
    $pay = ($this->doc)('Pagamento', $this->faq);
    $other = ($this->doc)('Pagamento Cemig', "# Pagamento\n\nNa Cemig, o pagamento da mensalidade pode ser feito por boleto bancário ou Pix até o vencimento.");
    ($this->as)(function () use ($pay, $other) {
        $pay->document->update(['tags' => ['geral']]);
        $other->document->update(['tags' => ['cemig', 'minas']]);
    });

    $q = 'como faço o pagamento da mensalidade, boleto ou pix?';
    $all = ($this->search)($q, ['conhecimento.limiar_similaridade' => 0.1]);
    $only = ($this->as)(fn () => app(ToolRunner::class)->run(KnowledgeSearchTool::NAME, ['consulta' => $q, 'etiquetas' => ['Cemig']],
        new ToolContext(($this->params)(['conhecimento.limiar_similaridade' => 0.1]))));

    expect(collect($all->output['trechos'])->pluck('titulo')->unique()->sort()->values()->all())->toBe(['Pagamento', 'Pagamento Cemig'])
        ->and(collect($only->output['trechos'])->pluck('titulo')->unique()->values()->all())->toBe(['Pagamento Cemig'])
        ->and($only->output['trechos'][0]['etiquetas'])->toBe(['cemig', 'minas']);
});
