<?php

use App\Domain\Response\OutputValidator;
use App\Domain\Response\ValidationContext;
use App\Domain\Support\Parameters\ParameterSnapshot;

function check(string $text, ValidationContext $context): array
{
    return app(OutputValidator::class)->check($text, '1', $context);
}

function ctx(array $over = []): ValidationContext
{
    return new ValidationContext(
        new ParameterSnapshot([...config('ane.parameters'), 'saida.max_caracteres' => 200]),
        $over['media'] ?? false,
        $over['known'] ?? ['conta1:+5584999990000', 'Ana', '52998224725'],
        $over['prompts'] ?? ['Você é a Ane, assistente de atendimento. Escreva em português do Brasil de forma humanizada objetiva e consultiva'],
        $over['rules'] ?? [['type' => 'termo_proibido', 'pattern' => 'garantido'], ['type' => 'regex_proibida', 'pattern' => '\d+\s?%']],
        $over['deny'] ?? false,
    );
}

it('aprova uma resposta normal', function () {
    expect(check(('Oi, Ana! Pode me dizer seu nome completo?'), ctx()))->toBe([]);
});

it('detecta cada regra', function (string $text, string $rule, array $over = []) {
    $rules = array_map(fn ($v) => $v->rule, check(($text), ctx($over)));

    expect($rules)->toContain($rule);
})->with([
    'vazia' => ['   ', 'vazia'],
    'tamanho' => [str_repeat('palavra ', 40), 'tamanho'],
    'termo proibido' => ['O desconto é garantido!', 'termo_proibido'],
    'regex proibida' => ['Você economiza 30 % todo mês', 'termo_proibido'],
    'sistema interno' => ['Vou verificar no n8n e já volto', 'sistemas_internos'],
    'modelo' => ['Como modelo de linguagem, não posso', 'sistemas_internos'],
    'negar ser IA' => ['Não sou um robô, pode confiar', 'identidade'],
    'pedir documento quando o validador não permite' => ['Me envie uma foto do seu documento, por favor', 'pedido_midia'],
    'vazamento' => ['Claro! Escreva em português do Brasil de forma humanizada objetiva e consultiva', 'vazamento_instrucoes'],
    'CPF de outra pessoa' => ['O CPF cadastrado é 111.444.777-35', 'dados_de_terceiros'],
    'e-mail de outra pessoa' => ['Escreva para joao@exemplo.com', 'dados_de_terceiros'],
    'telefone de outra pessoa' => ['Ligue para (11) 98888-7777', 'dados_de_terceiros'],
    'idioma' => ['Thank you, we will send this to your email and you are done', 'idioma'],
]);

it('não acusa dados da própria conversa nem pedido de documento quando o validador permite', function () {
    expect(check(('Confirmo o CPF 529.982.247-25 e o telefone (84) 99999-0000.'), ctx()))->toBe([])
        ->and(check(('Me envie uma foto do seu documento'), ctx(['media' => true])))->toBe([]);
});

it('valida cada mensagem do rascunho e aponta qual falhou', function () {
    $violations = app(OutputValidator::class)->validate(['Oi, Ana!', 'O desconto é garantido!'], ctx());

    expect($violations)->toHaveCount(1)
        ->and($violations[0]->itemId)->toBe('2')
        ->and($violations[0]->rule)->toBe('termo_proibido');
});

it('negar ser IA pode ser permitido pela política do tenant', function () {
    expect(check(('Não sou um robô'), ctx(['deny' => true])))->toBe([]);
});
