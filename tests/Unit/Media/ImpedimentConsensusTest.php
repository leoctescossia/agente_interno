<?php

use App\Domain\Media\Consensus\MediaConsensus;
use App\Domain\Media\DocumentImpediments;
use App\Domain\Memory\ConversationState;
use App\Domain\Memory\FieldValue;
use App\Domain\Memory\Fonte;
use App\Domain\Memory\StateMutator;
use App\Domain\Memory\StateWorkspace;

it('reconhece os impedimentos documentais sem confundir texto genérico ou cancelado', function () {
    expect(DocumentImpediments::isLowIncome('Desconto Social'))->toBeTrue()
        ->and(DocumentImpediments::isLowIncome('Baixa Renda'))->toBeTrue()
        ->and(DocumentImpediments::isLowIncome('Benefício Social Cancelado; Desconto Social'))->toBeTrue()
        ->and(DocumentImpediments::isLowIncome('Benefício Social Cancelado'))->toBeFalse()
        ->and(DocumentImpediments::isLowIncome('Baixa tensão'))->toBeFalse()
        ->and(DocumentImpediments::isLowIncome('Lei 10.438/2002 - Tarifa Social'))->toBeFalse()
        ->and(DocumentImpediments::hasInjectedEnergy('0', '0'))->toBeFalse()
        ->and(DocumentImpediments::hasInjectedEnergy('120,5', null))->toBeTrue()
        ->and(DocumentImpediments::hasInjectedEnergy(null, 'Crédito de energia: 80 kWh'))->toBeTrue()
        ->and(DocumentImpediments::hasInjectedEnergy(null, 'Sem créditos de geração'))->toBeFalse();
});

it('consenso de classificação: média das leituras vencedoras e votos', function () {
    $consensus = MediaConsensus::classification([
        ['tipo' => 'fatura_energia', 'confianca' => 0.9, 'subtipo' => null, 'lado' => null, 'qualidade' => [], 'texto_instrucional_detectado' => false],
        ['tipo' => 'sem_relacao', 'confianca' => 0.95, 'subtipo' => null, 'lado' => null, 'qualidade' => [], 'texto_instrucional_detectado' => false],
        ['tipo' => 'fatura_energia', 'confianca' => 0.85, 'subtipo' => null, 'lado' => null, 'qualidade' => [], 'texto_instrucional_detectado' => false],
    ]);

    expect($consensus['classification']['tipo'])->toBe('fatura_energia')
        ->and($consensus['classification']['confianca'])->toBe(0.875)
        ->and($consensus['meta']['votos'])->toBe(2)
        ->and($consensus['meta']['total'])->toBe(3)
        ->and($consensus['meta']['concordancia'])->toBe(0.667)
        ->and($consensus['meta']['unanimidade'])->toBeFalse();
});

it('consenso de campos vota valores e preserva impedimento reconhecido por qualquer leitura', function () {
    $readings = [
        [
            'titular_nome' => ['valor' => 'MARIA DE TESTE', 'confianca' => 0.95, 'legivel' => true],
            'baixa_renda' => ['valor' => 'Não', 'confianca' => 0.8, 'legivel' => true],
        ],
        [
            'titular_nome' => ['valor' => 'MARIA DE TESTE', 'confianca' => 0.9, 'legivel' => true],
            'baixa_renda' => ['valor' => null, 'confianca' => 0.0, 'legivel' => false],
        ],
        [
            'titular_nome' => ['valor' => 'MARIA DE TESTE', 'confianca' => 0.92, 'legivel' => true],
            'baixa_renda' => ['valor' => 'Desconto Social', 'confianca' => 0.7, 'legivel' => true],
        ],
    ];

    $consensus = MediaConsensus::fields($readings);

    expect($consensus['fields']['titular_nome']['valor'])->toBe('MARIA DE TESTE')
        ->and($consensus['fields']['titular_nome']['confianca'])->toBe(0.923)
        ->and($consensus['fields']['baixa_renda']['valor'])->toBe('Desconto Social')
        ->and($consensus['fields']['baixa_renda']['confianca'])->toBe(0.7)
        ->and($consensus['impedimentos'])->toBe(['baixa_renda'])
        ->and($consensus['meta']['campos']['baixa_renda']['impedimento']['votos'])->toBe(1)
        ->and($consensus['meta']['campos']['baixa_renda']['impedimento']['forcado'])->toBeTrue();
});

it('impedimento documental não é sobrescrito por confirmado do cliente', function () {
    $ws = new StateWorkspace(new ConversationState(dados: [
        'baixa_renda' => ['valor' => 'Desconto Social', 'fonte' => Fonte::Documento->value, 'confianca' => 0.9, 'confirmado_em' => null, 'mensagem_origem' => null],
        'valor_total' => ['valor' => 646.79, 'fonte' => Fonte::Documento->value, 'confianca' => 0.95, 'confirmado_em' => null, 'mensagem_origem' => null],
    ]));
    $mutator = new StateMutator;

    $event = $mutator->propose($ws, 'baixa_renda', new FieldValue('Não recebo baixa renda', Fonte::Confirmado, 0.9), false, 'agente');

    expect($event)->toBe(StateMutator::EVENT_DIVERGENCIA)
        ->and($ws->field('baixa_renda')->valor)->toBe('Desconto Social')
        ->and($ws->field('baixa_renda')->fonte)->toBe(Fonte::Documento)
        ->and($ws->mutations()[0]->accepted)->toBeFalse()
        ->and($ws->mutations()[0]->reason)->toBe('recusada:impedimento_documental_prevalece');

    // Demais campos seguem a matriz normal (documento pode divergir de confirmado).
    $other = $mutator->propose($ws, 'valor_total', new FieldValue('700', Fonte::Confirmado, 0.9), false, 'agente');
    expect($other)->toBe(StateMutator::EVENT_DIVERGENCIA)
        ->and($ws->field('valor_total')->valor)->toBe('700');
});
