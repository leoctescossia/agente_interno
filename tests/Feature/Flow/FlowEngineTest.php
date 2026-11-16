<?php

use App\Domain\Flow\Calculators\Calculator;
use App\Domain\Flow\Calculators\CalculatorRegistry;
use App\Domain\Memory\FieldValue;
use App\Domain\Memory\Fonte;
use Tests\Support\FlowFixture as F;

$identidade = fn (bool $frente, bool $verso) => ['documentos' => ['identidade' => ['frente_recebida' => $frente, 'verso_recebido' => $verso]]];

it('conversa nova: apresenta a saudação, encadeia e faz a primeira pergunta', function () {
    $d = F::decide(F::state(null), F::interp('neutra'));

    expect(F::plan($d))->toBe(['template:saudacao', 'template:pedir_nome'])
        ->and($d->etapa())->toBe('coleta_nome')
        ->and($d->status)->toBe('aguardando_cliente')
        ->and($d->plan[1]->pendingQuestion)->toBeTrue()
        ->and($d->plan[1]->mode)->toBe('exato');
});

it('(1) cliente que responde normalmente avança e a mensagem recebe as variáveis do estado', function () {
    $d = F::decide(F::state('coleta_nome'), F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'João da Silva')]]));

    expect($d->etapa())->toBe('envio_documento')
        ->and(F::plan($d))->toBe(['template:pedir_documento'])
        ->and($d->plan[0]->variables)->toBe(['nome' => 'João da Silva'])
        ->and($d->state->field('nome_cliente')->fonte)->toBe(Fonte::Confirmado)
        ->and($d->state->field('nome_cliente')->mensagemOrigem)->toBeNull();
});

it('registra a mensagem de origem do campo', function () {
    $d = F::decide(F::state('coleta_nome'), F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [[...F::field('nome_cliente', 'Ana'), 'seq_origem' => 7]]]));

    expect($d->state->field('nome_cliente')->mensagemOrigem)->toBe('msg-7');
});

it('(2) pergunta entre etapas: responde, preserva a etapa e não conta tentativa', function () {
    $d = F::decide(F::state('envio_documento', ['nome_cliente' => 'Ana']), F::interp('duvida', 0.9, ['precisa_conhecimento' => ['consultar' => true, 'consulta' => 'é seguro?']]));

    expect(F::plan($d))->toBe(['resposta_conhecimento', 'reapresentar_pergunta:pedir_documento'])
        ->and($d->plan[0]->query)->toBe('é seguro?')
        ->and($d->etapa())->toBe('envio_documento')
        ->and($d->state->tentativas('envio_documento'))->toBe(0)
        ->and($d->mutations)->toBe([]);
});

it('(3) mudança de assunto também preserva a etapa', function () {
    $d = F::decide(F::state('coleta_nome'), F::interp('fora_de_contexto'));

    expect($d->etapa())->toBe('coleta_nome')->and(F::plan($d))->toBe(['resposta_conhecimento', 'reapresentar_pergunta:pedir_nome']);
});

it('(6) dado informado antes de ser pedido: a etapa já satisfeita é pulada', function () {
    $d = F::decide(F::state(null), F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'Ana Souza')]]));

    expect(F::plan($d))->toBe(['template:saudacao', 'template:pedir_documento'])
        ->and($d->etapa())->toBe('envio_documento')
        ->and(F::traced($d))->toContain('etapa_pulada');
});

it('(7) correção explícita sobrescreve o dado confirmado e é auditada', function () {
    $d = F::decide(F::state('envio_documento', ['nome_cliente' => 'Ana Souza']), F::interp('correcao', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'Ana Souza Lima')]]));

    expect($d->state->field('nome_cliente')->valor)->toBe('Ana Souza Lima')
        ->and($d->etapa())->toBe('envio_documento')
        ->and(F::plan($d))->toBe(['reapresentar_pergunta:pedir_documento'])
        ->and(collect($d->mutations)->firstWhere('path', 'dados.nome_cliente')->reason)->toBe('correcao_do_cliente');
});

it('valor diferente sem correção explícita é recusado e gera divergência tratada pelo fluxo', function () {
    $d = F::decide(F::state('envio_documento', ['nome_cliente' => 'Ana Souza']), F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'Beatriz')]]));

    expect($d->state->field('nome_cliente')->valor)->toBe('Ana Souza')
        ->and($d->events)->toContain('divergencia')
        // a transição por evento leva de volta à coleta, com a mensagem da transição (sem pular a etapa)
        ->and($d->etapa())->toBe('coleta_nome')
        ->and(F::plan($d))->toBe(['template:nome_divergente']);
});

it('(8) confiança baixa pede esclarecimento, não avança e não grava dados', function () {
    $d = F::decide(F::state('coleta_nome'), F::interp('dado_fornecido', 0.4, ['campos_extraidos' => [F::field('nome_cliente', 'Ana')]]));

    expect(F::plan($d))->toBe(['esclarecimento'])
        ->and($d->etapa())->toBe('coleta_nome')
        ->and($d->state->field('nome_cliente'))->toBeNull()
        ->and($d->state->tentativas('coleta_nome'))->toBe(0);
});

it('dado inferido não basta para avançar: reapresenta e conta tentativa', function () {
    $d = F::decide(F::state('coleta_nome'), F::interp('dado_fornecido', 0.9, ['campos_extraidos' => [F::field('nome_cliente', 'Ana', confirmado: false)]]));

    expect($d->state->field('nome_cliente')->fonte)->toBe(Fonte::Inferido)
        ->and($d->etapa())->toBe('coleta_nome')
        ->and(F::plan($d))->toBe(['reapresentar_pergunta:pedir_nome'])
        ->and($d->state->tentativas('coleta_nome'))->toBe(1);
});

it('classe fora das esperadas pede esclarecimento e conta tentativa', function () {
    $d = F::decide(F::state('coleta_nome'), F::interp('negativa'));

    expect(F::plan($d))->toBe(['esclarecimento'])->and($d->state->tentativas('coleta_nome'))->toBe(1);
});

it('tentativas estouradas executam a ação configurada (handoff)', function () {
    $d = F::decide(F::state('coleta_nome', core: ['tentativas' => ['coleta_nome' => 2]]), F::interp('negativa'));

    expect($d->actions)->toBe([['type' => 'handoff', 'reason' => 'tentativas_estouradas']])
        ->and($d->status)->toBe('humano')
        ->and(F::plan($d))->toBe(['template:muitas_tentativas']);
});

it('pedido de humano usa o gatilho padrão do núcleo', function () {
    $d = F::decide(F::state('envio_documento'), F::interp('pedido_humano'));

    expect($d->actions)->toBe([['type' => 'handoff', 'reason' => 'pedido_do_cliente']])
        ->and(F::plan($d))->toBe(['template:transferindo']);
});

it('gatilho do fluxo: frustração depois de tentativas vira handoff', function () {
    $d = F::decide(F::state('coleta_nome', core: ['tentativas' => ['coleta_nome' => 2]]), F::interp('neutra', 0.9, ['sinais' => ['frustracao' => true]]));

    expect($d->actions[0]['reason'])->toBe('frustracao');
});

it('(9) cliente que volta depois de dias: o fluxo enxerga tempo_inativo e retoma', function () {
    $d = F::decide(F::state('coleta_nome'), F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'Ana')]]), idle: 3 * 86400);

    expect(F::plan($d))->toBe(['template:retomada', 'template:pedir_documento']);

    $sameDay = F::decide(F::state('coleta_nome'), F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'Ana')]]), idle: 600);
    expect(F::plan($sameDay))->toBe(['template:pedir_documento']);
});

it('resposta + dúvida na mesma fala: grava, responde, retoma e só avança no turno seguinte (Q13)', function () {
    $interp = F::interp('dado_fornecido', 0.95, [
        'campos_extraidos' => [F::field('nome_cliente', 'Ana')],
        'intencoes_adicionais' => [['classe' => 'duvida', 'confianca' => 0.9, 'trecho' => 'tem custo?']],
    ]);

    $d = F::decide(F::state('coleta_nome'), $interp);
    expect($d->state->field('nome_cliente')->valor)->toBe('Ana')
        ->and($d->etapa())->toBe('coleta_nome')
        ->and(F::plan($d))->toBe(['resposta_conhecimento', 'retomar_etapa:pedir_nome'])
        ->and($d->plan[0]->query)->toBe('tem custo?');

    $next = F::decide($d->state, F::interp('afirmativa'));
    expect($next->etapa())->toBe('envio_documento');

    $advancing = F::decide(F::state('coleta_nome'), $interp, ['fluxo.avancar_com_duvida' => true]);
    expect($advancing->etapa())->toBe('envio_documento')
        ->and(F::plan($advancing))->toBe(['resposta_conhecimento', 'template:pedir_documento']);
});

it('bloqueio da etapa impede a conclusão e responde com o template', function () use ($identidade) {
    $d = F::decide(F::state('envio_documento', ['nome_cliente' => 'Ana'], $identidade(true, false)), F::interp('neutra'));

    expect(F::plan($d))->toBe(['template:documento_pendente'])->and($d->etapa())->toBe('envio_documento');
});

it('conclui o fluxo: ação ao concluir, status ao entrar e etapa final', function () use ($identidade) {
    $d = F::decide(F::state('envio_documento', ['nome_cliente' => 'Ana'], $identidade(true, true)), F::interp('neutra'));

    expect($d->etapa())->toBe('encerramento')
        ->and($d->status)->toBe('encerrada')
        ->and(F::plan($d))->toBe(['template:encerramento'])
        ->and($d->state->field('documento_recebido')->valor)->toBeTrue()
        ->and($d->state->field('documento_recebido')->fonte)->toBe(Fonte::Externo);
});

it('a transição pedida pelo LLM é ignorada quando a condição do fluxo não permite', function () use ($identidade) {
    $d = F::decide(F::state('envio_documento', ['nome_cliente' => 'Ana'], $identidade(false, false)), F::interp('afirmativa', 0.99, ['transicao_solicitada' => ['para' => 'encerramento']]));

    expect($d->etapa())->toBe('envio_documento')
        ->and(F::traced($d))->toContain('transicao_do_llm_ignorada');
});

it('erro ao avaliar uma condição nunca autoriza avanço', function () {
    // `interpretacao.campos` sem campos é uma lista vazia: acessar uma propriedade dela falha na execução.
    $yaml = str_replace(
        'quando: "dados.nome_cliente.fonte == \'confirmado\'"',
        'quando: "interpretacao.campos.nome_cliente != null or dados.nome_cliente.fonte == \'confirmado\'"',
        F::yaml(),
    );

    $d = F::decide(F::state('coleta_nome'), F::interp('afirmativa'), flow: F::flow($yaml));

    expect($d->etapa())->toBe('coleta_nome')
        ->and(F::traced($d))->toContain('erro_expressao');
});

it('sem mídia ainda, as variáveis midia.* existem com valores padrão', function () {
    $d = F::decide(F::state('envio_documento', ['nome_cliente' => 'Ana']), F::interp('afirmativa'));

    expect($d->etapa())->toBe('envio_documento')
        ->and(F::traced($d))->not->toContain('erro_expressao');
});

it('dado inválido (CPF) não é gravado e gera evento', function () {
    $d = F::decide(F::state('coleta_nome'), F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('cpf', '123.456.789-00')]]));

    expect($d->state->field('cpf'))->toBeNull()->and($d->events)->toContain('dado_invalido');
});

it('campo não declarado no fluxo é ignorado', function () {
    $d = F::decide(F::state('coleta_nome'), F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('senha', 'x')]]));

    expect($d->state->dados)->toBe([])->and(F::traced($d))->toContain('campo_ignorado');
});

it('é determinístico: mesma entrada, mesma decisão', function () {
    $state = F::state('coleta_nome');
    $interp = F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'Ana')]]);

    expect(F::decide($state, $interp)->toArray())->toBe(F::decide($state, $interp)->toArray());
});

it('não altera o estado recebido (o motor não grava nada)', function () {
    $state = F::state('coleta_nome');

    F::decide($state, F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'Ana')]]));

    expect($state->dados)->toBe([])->and($state->etapa())->toBe('coleta_nome');
});

it('limita o encadeamento de etapas e transfere em vez de travar', function () {
    $yaml = str_replace('fluxo: fixture_neutro', 'fluxo: encadeado', F::yaml());
    $flow = F::flow($yaml);

    $d = F::decide(F::state(null), F::interp('neutra'), ['fluxo.max_encadeamento' => 0], flow: $flow);

    expect($d->actions[0]['reason'])->toBe('erro_fluxo');
});

it('condição de entrada recusada faz o motor tentar a próxima transição; calculadora grava o resultado', function () {
    app()->singleton(CalculatorRegistry::class, fn () => new CalculatorRegistry([new class implements Calculator
    {
        public function name(): string
        {
            return 'dobro';
        }

        public function calculate(array $arguments): mixed
        {
            return $arguments[0] * 2;
        }
    }]));

    $yaml = <<<'YAML'
schema_version: 1
fluxo: calculo
etapa_inicial: pergunta
dados_schema: { type: object, properties: { idade: { type: integer }, dobro: { type: integer } } }
templates: { esclarecimento: "{{ pergunta }}", sem_base: x, contingencia: y, q: Idade?, adulto: Adulto, jovem: Jovem }
etapas:
  - id: pergunta
    mensagem: { template: q }
    transicoes:
      - { para: adulto, quando: "dados.idade.valor != null" }
      - { para: jovem, quando: "dados.idade.valor != null" }
  - id: adulto
    condicao_entrada: "dados.idade.valor >= 18"
    mensagem: { template: adulto }
    espera_resposta: false
  - id: jovem
    mensagem: { template: jovem }
    espera_resposta: false
    ao_entrar:
      - { tipo: calcular, calculadora: dobro, argumentos: ["dados.idade.valor"], campo: dobro }
YAML;
    $flow = F::flow($yaml);

    $d = F::decide(F::state('pergunta'), F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('idade', 12)]]), flow: $flow);

    expect($d->etapa())->toBe('jovem')
        ->and(F::traced($d))->toContain('entrada_recusada')
        ->and($d->state->field('dobro')->valor)->toBe(24);
});

it('uma dúvida na primeira mensagem é respondida antes da saudação', function () {
    $d = F::decide(F::state(null), F::interp('duvida'));

    expect(F::plan($d))->toBe(['resposta_conhecimento', 'template:saudacao', 'template:pedir_nome']);
});

it('documento divergente do confirmado também é recusado com evento', function () {
    $state = F::state('envio_documento', ['nome_cliente' => new FieldValue('Ana', Fonte::Documento, 0.9)]);

    $d = F::decide($state, F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'Ana Lima')]]));

    expect($d->state->field('nome_cliente')->valor)->toBe('Ana Lima')->and($d->events)->toContain('divergencia');
});
