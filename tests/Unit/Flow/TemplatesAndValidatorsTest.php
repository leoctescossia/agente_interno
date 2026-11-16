<?php

use App\Domain\Flow\Exceptions\FlowRuntimeError;
use App\Domain\Flow\ParameterSnapshot;
use App\Domain\Flow\Templates\MessagePacker;
use App\Domain\Flow\Templates\TemplateRenderer;
use App\Domain\Memory\FieldValidator;
use App\Domain\Support\Validators\Cpf;

it('renderiza variáveis e filtros da lista branca', function () {
    $r = new TemplateRenderer;

    expect($r->render('Oi, {{ nome | primeiro_nome }}! Valor: {{ v | moeda }} em {{ d | data }}.', ['nome' => 'joão da silva', 'v' => 1234.5, 'd' => '2026-11-16']))
        ->toBe('Oi, João! Valor: R$ 1.234,50 em 16/11/2026.')
        ->and($r->render('{{ x | maiusculas }}', ['x' => 'abc']))->toBe('ABC');
});

it('falha ao renderizar sem a variável', function () {
    expect(fn () => (new TemplateRenderer)->render('Oi {{ nome }}', []))->toThrow(FlowRuntimeError::class);
});

it('analisa variáveis, filtros desconhecidos e marcação quebrada', function () {
    expect(TemplateRenderer::analyze('{{ a }} e {{ b | moeda }} e {{ a }}'))->toBe(['variables' => ['a', 'b'], 'errors' => []])
        ->and(TemplateRenderer::analyze('{{ a | exec }}')['errors'])->toContain('filtro desconhecido `exec`')
        ->and(TemplateRenderer::analyze('Oi {{ nome }')['errors'])->toContain('marcação {{ }} malformada');
});

it('empacota no máximo N mensagens unindo as do fim e calcula o delay', function () {
    $params = new ParameterSnapshot(['saida.max_mensagens' => 2, 'saida.delay_base_ms' => 500, 'saida.ms_por_caractere' => 10, 'saida.delay_min_ms' => 600, 'saida.delay_max_ms' => 1000]);

    $packed = (new MessagePacker)->pack(['um', 'dois', 'três', ' '], $params);

    expect(array_map(fn ($m) => $m->text, $packed))->toBe(['um', "dois\n\ntrês"])
        ->and($packed[0]->delayMs)->toBe(600)
        ->and((new MessagePacker)->pack([str_repeat('x', 200)], $params)[0]->delayMs)->toBe(1000);
});

it('valida CPF pelos dígitos verificadores', function (string $cpf, bool $valid) {
    expect(Cpf::isValid($cpf))->toBe($valid);
})->with([
    ['529.982.247-25', true],
    ['52998224725', true],
    ['529.982.247-24', false],
    ['111.111.111-11', false],
    ['123', false],
]);

it('valida e normaliza campos conforme a definição', function (array $def, mixed $value, bool $ok, mixed $normalized) {
    $result = app(FieldValidator::class)->validate($def, $value);

    expect($result['ok'])->toBe($ok)->and($result['value'])->toBe($normalized);
})->with([
    'cpf com máscara' => [['type' => 'string', 'x-validador' => 'cpf'], '529.982.247-25', true, '52998224725'],
    'cpf inválido' => [['type' => 'string', 'x-validador' => 'cpf'], '000.000.000-01', false, null],
    'telefone' => [['type' => 'string', 'x-validador' => 'telefone'], '(84) 99999-0000', true, '+5584999990000'],
    'data brasileira' => [['type' => 'string', 'x-validador' => 'data'], '05/03/1990', true, '1990-03-05'],
    'email' => [['type' => 'string', 'x-validador' => 'email'], 'Ana@Exemplo.com', true, 'ana@exemplo.com'],
    'inteiro' => [['type' => 'integer', 'minimum' => 1], '42', true, 42],
    'abaixo do mínimo' => [['type' => 'integer', 'minimum' => 1], 0, false, null],
    'enum' => [['type' => 'string', 'enum' => ['a', 'b']], 'c', false, null],
    'texto vazio' => [['type' => 'string'], '   ', false, null],
    'booleano' => [['type' => 'boolean'], true, true, true],
]);
