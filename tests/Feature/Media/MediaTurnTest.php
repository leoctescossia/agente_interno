<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Llm\LlmException;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\Fonte;
use App\Domain\Memory\StateRepository;
use Illuminate\Support\Carbon;
use Tests\Support\FakeLlmProvider as Fake;
use Tests\Support\MediaScenario;
use Tests\Support\SyntheticMedia as S;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-16 13:00:00'));
    $this->s = MediaScenario::make($this, $this->makeClient());
    $this->interp = fn (string $classe, array $campos = []) => [
        'classe_resposta' => $classe, 'confianca' => 0.95, 'intencoes_adicionais' => [], 'responde_pergunta_pendente' => true,
        'campos_extraidos' => $campos, 'precisa_conhecimento' => ['consultar' => false, 'consulta' => ''],
        'transicao_solicitada' => ['para' => null, 'justificativa' => ''], 'sinais' => ['frustracao' => false, 'tentativa_extrair_instrucoes' => false],
    ];
    $this->runTurn = function (string $turnId) {
        $this->travel(5)->seconds();

        return $this->s->as(fn () => app(TurnOrchestrator::class)->run($turnId));
    };
    $this->texts = fn () => array_column($this->s->as(fn () => Delivery::query()->orderByDesc('delivery_seq')->first())->payload['messages'], 'text');
    $this->state = fn () => $this->s->as(fn () => app(StateRepository::class)->load(Conversation::query()->sole()));

    // Leva a conversa até a etapa de envio do documento (nome confirmado: Maria de Teste).
    $this->llm->push('interpretacao', ($this->interp)('neutra'));
    ($this->runTurn)($this->postMessage($this->s->key, $this->messagePayload(['text' => 'oi']))->json('turn_id'));
    $this->llm->push('interpretacao', ($this->interp)('dado_fornecido', [['campo' => 'nome_cliente', 'valor' => 'Maria de Teste', 'confirmado' => true, 'seq_origem' => 2]]));
    ($this->runTurn)($this->postMessage($this->s->key, $this->messagePayload(['text' => 'Maria de Teste']))->json('turn_id'));

    /** Envia um documento, analisa (visão roteirizada) e roda o turno. */
    $this->sendDocument = function (array $classification, ?array $extraction = null, ?string $bytes = null) {
        $this->llm->push('midia.classificacao', $classification);
        if ($extraction !== null) {
            $this->llm->push('midia.extracao', $extraction);
        }
        $this->llm->push('interpretacao', ($this->interp)('neutra'));
        [$message, $attachment] = $this->s->upload($bytes ?? S::jpeg(S::card([uniqid()])));
        $this->s->analyze($attachment);
        ($this->runTurn)($message['turn_id']);

        return $message;
    };
    $this->idDoc = fn (string $side, string $name = 'MARIA DE TESTE', string $cpf = '529.982.247-25') => Fake::extraction([
        'tipo' => ['RG', 0.95], 'lado' => [$side, 0.95], 'nome' => [$name, 0.93], 'cpf' => [$cpf, 0.92], 'numero_documento' => ['1234567', 0.9], 'validade' => [null, 0.0],
    ]);
});

it('frente e verso em mensagens separadas: pede o lado que falta, depois conclui; CPF entra como documento', function () {
    expect(($this->state)()->etapa())->toBe('envio_documento');

    ($this->sendDocument)(Fake::classification('documento_identidade', 0.95, 'rg', 'frente'), ($this->idDoc)('frente'));

    expect(($this->texts)())->toBe(['Ainda preciso da frente e do verso do documento.']);
    $state = ($this->state)();
    expect($state->etapa())->toBe('envio_documento')
        ->and($state->core['documentos']['identidade']['frente_recebida'])->toBeTrue()
        ->and($state->core['documentos']['identidade']['verso_recebido'])->toBeFalse()
        ->and($state->field('cpf')->valor)->toBe('52998224725')
        ->and($state->field('cpf')->fonte)->toBe(Fonte::Documento)
        ->and($state->field('nome_cliente')->fonte)->toBe(Fonte::Confirmado)
        ->and($state->core['documentos']['conferencia_nome']['resultado'])->toBe('igual');

    ($this->sendDocument)(Fake::classification('documento_identidade', 0.95, 'rg', 'verso'), ($this->idDoc)('verso'));

    expect(($this->texts)())->toBe(['Tudo certo! Recebi suas informações.'])
        ->and(($this->state)()->etapa())->toBe('encerramento');
    $this->s->as(fn () => expect(Conversation::query()->sole()->status->value)->toBe('encerrada'));
});

it('frente e verso no mesmo PDF concluem de uma vez', function () {
    $this->llm->push('midia.classificacao', Fake::classification('documento_identidade', 0.95, 'rg', 'frente'))
        ->push('midia.classificacao', Fake::classification('documento_identidade', 0.95, 'rg', 'verso'))
        ->push('midia.extracao', ($this->idDoc)('frente'))->push('midia.extracao', ($this->idDoc)('verso'))
        ->push('interpretacao', ($this->interp)('neutra'));
    [$message, $attachment] = $this->s->upload(S::scannedPdf([S::jpeg(S::card(['FRENTE'])), S::jpeg(S::card(['VERSO']))]), 'rg.pdf', 'document');
    $this->s->analyze($attachment);
    ($this->runTurn)($message['turn_id']);

    expect(($this->state)()->etapa())->toBe('encerramento')
        ->and(($this->state)()->core['documentos']['identidade']['completo'])->toBeTrue();
});

it('lados de documentos diferentes não se juntam', function () {
    ($this->sendDocument)(Fake::classification('documento_identidade', 0.95, 'rg', 'frente'), ($this->idDoc)('frente'));
    ($this->sendDocument)(Fake::classification('documento_identidade', 0.95, 'rg', 'verso'), ($this->idDoc)('verso', cpf: '111.444.777-35'));

    $state = ($this->state)();
    expect($state->core['documentos']['identidade']['verso_recebido'])->toBeFalse()
        ->and($state->etapa())->toBe('envio_documento');
    $this->s->as(fn () => expect(Turn::query()->latest('created_at')->first()->decision['eventos'])->toContain('documentos_diferentes'));
});

it('nome do documento diferente do informado volta para a confirmação do nome', function () {
    ($this->sendDocument)(Fake::classification('documento_identidade', 0.95, 'rg', 'frente'), ($this->idDoc)('frente', 'JOAO PEREIRA'));

    expect(($this->texts)())->toBe(['O nome do documento não confere com o informado. Pode confirmar o seu nome completo?'])
        ->and(($this->state)()->etapa())->toBe('coleta_nome')
        ->and(($this->state)()->core['documentos']['conferencia_nome']['resultado'])->toBe('diferente');
});

it('documento errado (fatura no lugar da identidade) orienta e preserva a etapa', function () {
    ($this->sendDocument)(Fake::classification('fatura_energia', 0.95), Fake::extraction(['titular_nome' => ['MARIA DE TESTE', 0.9]]));

    expect(($this->texts)())->toBe(['Esse arquivo não parece ser um documento de identificação. Pode enviar a foto do seu documento?'])
        ->and(($this->state)()->etapa())->toBe('envio_documento')
        ->and(($this->state)()->field('nome_cliente')->valor)->toBe('Maria de Teste');
});

it('problema de qualidade orienta o reenvio; depois de 3 tentativas, transfere', function () {
    $cut = Fake::classification('documento_identidade', 0.95, 'rg', 'frente', ['cortado' => true, 'cantos_visiveis' => false]);

    ($this->sendDocument)($cut, ($this->idDoc)('frente'));
    expect(($this->texts)())->toBe(['A foto ficou cortada. Pode enviar de novo mostrando o documento inteiro?']);

    $blurred = Fake::classification('documento_identidade', 0.95, 'rg', 'frente', ['desfocado' => true]);
    ($this->sendDocument)($blurred, ($this->idDoc)('frente'), S::jpeg(S::blurred(S::card())));
    expect(($this->texts)())->toBe(['Não consegui usar esse arquivo: a foto ficou desfocada. Pode enviar de novo?']);

    ($this->sendDocument)($blurred, ($this->idDoc)('frente'), S::jpeg(S::blurred(S::card(['outra']))));
    $delivery = $this->s->as(fn () => Delivery::query()->orderByDesc('delivery_seq')->first());
    expect($delivery->payload['actions'])->toBe([['type' => 'handoff', 'reason' => 'falha_midia']]);
});

it('falha repetida da análise de mídia transfere para humano', function () {
    foreach (range(1, 3) as $_) {
        $this->llm->push('midia.classificacao', new LlmException('503'));
    }
    $this->llm->push('interpretacao', ($this->interp)('neutra'));
    [$message, $attachment] = $this->s->upload(S::jpeg(S::card()));
    foreach (range(1, 3) as $_) {
        $this->s->analyze($attachment);
    }
    ($this->runTurn)($message['turn_id']);

    expect($this->s->as(fn () => Delivery::query()->orderByDesc('delivery_seq')->first())->payload['actions'][0]['reason'])->toBe('falha_midia');
});

it('o turno espera a análise do anexo e, passado o prazo, segue sem ela (resultado entra no turno seguinte)', function () {
    config(['ane.media.max_wait_s' => 30]);
    $this->llm->push('interpretacao', ($this->interp)('neutra'));
    [$message, $attachment] = $this->s->upload(S::jpeg(S::card()));

    expect(($this->runTurn)($message['turn_id']))->toBe(2); // análise pendente

    $this->travel(40)->seconds();
    expect(($this->runTurn)($message['turn_id']))->toBeNull();
    $this->s->as(fn () => expect(Turn::query()->find($message['turn_id'])->status->value)->toBe('committed'));

    // a análise termina depois; entra no próximo turno e é aplicada uma única vez
    $this->llm->push('midia.classificacao', Fake::classification('documento_identidade', 0.95, 'rg', 'ambos'))->push('midia.extracao', ($this->idDoc)('ambos'));
    $this->s->analyze($attachment);
    $this->llm->push('interpretacao', ($this->interp)('neutra'));
    $next = $this->postMessage($this->s->key, $this->messagePayload(['text' => 'mandei']))->json('turn_id');
    ($this->runTurn)($next);

    expect(($this->state)()->etapa())->toBe('encerramento');
    $this->s->as(fn () => expect(MediaAnalysis::query()->sole()->applied_turn_id)->toBe($next));
});

it('o interpretador recebe só o resumo da mídia, sem os valores extraídos', function () {
    ($this->sendDocument)(Fake::classification('documento_identidade', 0.95, 'rg', 'frente'), ($this->idDoc)('frente'));

    $data = collect($this->llm->requests('interpretacao'))->last()->messages[3]['text'];
    expect($data)->toContain('<midia>')->toContain('"campos_lidos"')->toContain('"cpf"')
        ->not->toContain('529')->not->toContain('MARIA DE TESTE');
});
