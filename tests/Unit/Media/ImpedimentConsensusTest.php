<?php

use App\Domain\Ai\Runtime\ClientTextCapture;
use App\Domain\Ai\Runtime\ConditionEvaluator;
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

it('propaganda ou aviso de Tarifa Social não torna a conta inelegível (D-166)', function (string $text) {
    expect(DocumentImpediments::isLowIncome($text))->toBeFalse();
})->with([
    'banner da EDP' => ['Tarifa social: Garanta seu desconto na conta de luz! Famílias com renda de até um salário mínimo têm direito ao desconto no consumo de energia elétrica. Atualize seus dados cadastrais até o final do ano para manter seu desconto ativo.'],
    'convite' => ['Você pode ter direito ao desconto da Tarifa Social.'],
    'famílias' => ['Famílias de baixa renda podem ter desconto. Saiba como solicitar.'],
    'pedido de NIS' => ['Tarifa Social: informe seu NIS à distribuidora.'],
]);

it('saída da Baixa Renda não recusa, e a entrada continua recusando (D-169)', function () {
    expect(DocumentImpediments::isLowIncome('Esta unidade consumidora foi reclassificada de: Res. Baixa Renda para: Residencial, o que elevará a tarifa.'))->toBeFalse()
        ->and(DocumentImpediments::isLowIncome('Unidade reclassificada de: Residencial para: Residencial Baixa Renda.'))->toBeTrue();
});

it('frase da lei pré-impressa em conta Residencial Normal não é benefício (D-169)', function () {
    $footnote = 'Fatura com redução pela aplicação da Tarifa Social de Energia Elétrica, criada pela Lei nº 10.438; Fatura com redução pela aplicação do Desconto Social, criado pela Lei nº 15.235';

    expect(DocumentImpediments::isFootnoteOnNormalClass($footnote, 'RESIDENCIAL PLENO / SUBCLASSE: RESIDENCIAL NORMAL'))->toBeTrue()
        ->and(DocumentImpediments::isFootnoteOnNormalClass($footnote, 'Residencial Baixa Renda'))->toBeFalse()
        ->and(DocumentImpediments::isFootnoteOnNormalClass($footnote.'; Subvenção Baixa Renda', 'RESIDENCIAL NORMAL'))->toBeFalse();
});

it('desconto com valor em reais prova o benefício; a frase sem valor não (D-169)', function () {
    expect(DocumentImpediments::statesDiscountAmount('Fatura com redução de R$ 17,97 pela aplicação do Desconto Social, criado pela Lei nº 15.235'))->toBeTrue()
        ->and(DocumentImpediments::statesDiscountAmount('Fatura com redução pela aplicação do Desconto Social'))->toBeFalse();
});

it('classe de Tarifa Social ou Desconto Social é benefício; Residencial Normal não (D-169)', function () {
    expect(DocumentImpediments::isLowIncomeClass('RESIDENCIAL / Tarifa Social'))->toBeTrue()
        ->and(DocumentImpediments::isLowIncomeClass('Residencial desconto social'))->toBeTrue()
        ->and(DocumentImpediments::isLowIncomeClass('RESIDENCIAL PLENO / SUBCLASSE: RESIDENCIAL NORMAL'))->toBeFalse();
});

it('o benefício ativo continua valendo com propaganda ao lado', function () {
    expect(DocumentImpediments::isLowIncome('Subclasse Residencial Baixa Renda. Atualize seu cadastro para manter o benefício.'))->toBeTrue();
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

it('mensagem de impedimento chama o cliente pelo nome, diz de quem é a conta, sem emoji, e oferece outra conta da família', function () {
    $other = DocumentImpediments::message(['baixa_renda'], 'leonardo', 'FILIPE SOUZA LIMA');
    expect($other)->toStartWith('Leonardo, analisei a conta que você me enviou (em nome de Filipe Souza Lima) e vi que ela tem a Tarifa Social (Baixa Renda) ativa.')
        ->toContain('outra conta de luz na família')
        ->not->toContain('Filipe,')
        ->and(preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $other))->toBe(0);

    // Mesmo primeiro nome: não repete o titular. Sem nome do cliente: não inventa saudação.
    expect(DocumentImpediments::message(['baixa_renda'], 'Leo', 'LEO DA SILVA'))->toStartWith('Leo, analisei a conta que você me enviou e vi que')
        ->and(DocumentImpediments::message(['energia_injetada'], null, null))->toStartWith('Analisei a conta que você me enviou e vi que ela já recebe energia injetada');
});

it('nomes parecidos: mesmo primeiro nome e último sobrenome, sem acento nem partículas', function () {
    $same = ConditionEvaluator::similarNames(...);
    expect($same('WILLIAM DE SOUZA LOPES', 'William Lopes'))->toBeTrue()
        ->and($same('JOÃO DA SILVA', 'joao silva'))->toBeTrue()
        ->and($same('THAIANE MARTINS DE LIMA', 'HIGOR LIMA'))->toBeFalse()
        ->and($same('WILLIAM LOPES', 'WILLIAM SANTOS'))->toBeFalse()
        ->and($same('WILLIAM', 'WILLIAM LOPES'))->toBeFalse();
});

it('saldo de créditos: decide pela quantidade em kWh, não pelos dígitos de datas da frase', function () {
    expect(DocumentImpediments::hasInjectedCredits('Saldo de créditos expirados no ciclo ref 12/26: 0,00 kWh'))->toBeFalse()
        ->and(DocumentImpediments::hasInjectedCredits('Saldo de créditos ref 11/2026: 152,30 kWh'))->toBeTrue()
        ->and(DocumentImpediments::hasInjectedCredits('Créditos de energia injetada: 1.234,5kWh'))->toBeTrue()
        ->and(DocumentImpediments::hasInjectedCredits('0'))->toBeFalse()
        ->and(DocumentImpediments::hasInjectedCredits('85,2'))->toBeTrue()
        ->and(DocumentImpediments::hasInjectedCredits('Saldo de créditos de energia injetada'))->toBeTrue()
        ->and(DocumentImpediments::hasInjectedCredits('Não possui créditos'))->toBeFalse();

    $readings = [['creditos' => ['valor' => 'Saldo de créditos expirados no ciclo ref 12/26: 0,00 kWh', 'confianca' => 0.92, 'legivel' => true]]];
    expect(MediaConsensus::fields($readings)['impedimentos'])->toBe([]);
});

it('extrai e-mails válidos da mensagem do cliente', function () {
    expect(ClientTextCapture::emails('meu email é Leo.Teste@Exemplo.com.'))->toBe(['leo.teste@exemplo.com'])
        ->and(ClientTextCapture::emails('a@b.com e A@B.com'))->toBe(['a@b.com'])
        ->and(ClientTextCapture::emails('sem email aqui, só @fulano'))->toBe([]);
});
