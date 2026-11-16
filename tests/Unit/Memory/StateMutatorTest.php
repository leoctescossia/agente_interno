<?php

use App\Domain\Memory\ConversationState;
use App\Domain\Memory\FieldValue;
use App\Domain\Memory\Fonte;
use App\Domain\Memory\StateMutator;
use App\Domain\Memory\StateWorkspace;

function workspaceWith(?FieldValue $current): StateWorkspace
{
    return new StateWorkspace(new ConversationState(dados: $current !== null ? ['nome' => $current->toArray()] : []));
}

function fv(string $valor, Fonte $fonte, float $confianca = 0.9): FieldValue
{
    return new FieldValue($valor, $fonte, $confianca);
}

it('aplica a matriz de sobrescrita (valores diferentes)', function (Fonte $atual, Fonte $novo, bool $correcao, bool $grava, ?string $evento) {
    $ws = workspaceWith(fv('Ana', $atual));

    $event = (new StateMutator)->propose($ws, 'nome', fv('Bia', $novo), $correcao, 'teste');

    expect($ws->field('nome')->valor)->toBe($grava ? 'Bia' : 'Ana')
        ->and($event)->toBe($evento);

    $mutation = $ws->mutations()[0];
    expect($mutation->accepted)->toBe($grava)->and($mutation->path)->toBe('dados.nome');
})->with([
    'inferido não sobrescreve confirmado' => [Fonte::Confirmado, Fonte::Inferido, false, false, null],
    'inferido não sobrescreve documento' => [Fonte::Documento, Fonte::Inferido, false, false, null],
    'inferido não sobrescreve externo' => [Fonte::Externo, Fonte::Inferido, false, false, null],
    'documento sobrescreve inferido' => [Fonte::Inferido, Fonte::Documento, false, true, null],
    'documento sobrescreve documento' => [Fonte::Documento, Fonte::Documento, false, true, null],
    'documento diverge do confirmado' => [Fonte::Confirmado, Fonte::Documento, false, false, 'divergencia'],
    'externo sobrescreve inferido' => [Fonte::Inferido, Fonte::Externo, false, true, null],
    'externo diverge do documento' => [Fonte::Documento, Fonte::Externo, false, false, 'divergencia'],
    'externo diverge do confirmado' => [Fonte::Confirmado, Fonte::Externo, false, false, 'divergencia'],
    'confirmado sobrescreve inferido' => [Fonte::Inferido, Fonte::Confirmado, false, true, null],
    'confirmado sobre documento grava e avisa' => [Fonte::Documento, Fonte::Confirmado, false, true, 'divergencia'],
    'confirmado sobre confirmado sem correção' => [Fonte::Confirmado, Fonte::Confirmado, false, false, 'divergencia'],
    'confirmado sobre confirmado com correção' => [Fonte::Confirmado, Fonte::Confirmado, true, true, null],
]);

it('inferido só sobrescreve inferido com confiança maior', function () {
    $ws = workspaceWith(fv('Ana', Fonte::Inferido, 0.8));
    $mutator = new StateMutator;

    $mutator->propose($ws, 'nome', fv('Bia', Fonte::Inferido, 0.7), false, 't');
    expect($ws->field('nome')->valor)->toBe('Ana');

    $mutator->propose($ws, 'nome', fv('Bia', Fonte::Inferido, 0.9), false, 't');
    expect($ws->field('nome')->valor)->toBe('Bia');
});

it('mesmo valor só promove a fonte quando a nova é mais forte', function () {
    $ws = workspaceWith(fv('Ana Souza', Fonte::Inferido));
    $mutator = new StateMutator;

    $mutator->propose($ws, 'nome', fv('  ana   souza ', Fonte::Confirmado), false, 't');
    expect($ws->field('nome')->fonte)->toBe(Fonte::Confirmado)
        ->and($ws->mutations()[0]->reason)->toBe('fonte_promovida');

    $mutator->propose($ws, 'nome', fv('Ana Souza', Fonte::Inferido), false, 't');
    expect($ws->field('nome')->fonte)->toBe(Fonte::Confirmado)->and($ws->mutations())->toHaveCount(1);
});

it('campo vazio recebe qualquer fonte e o estado original não muda', function () {
    $original = new ConversationState;
    $ws = new StateWorkspace($original);

    (new StateMutator)->propose($ws, 'nome', fv('Ana', Fonte::Inferido), false, 't');

    expect($ws->field('nome')->valor)->toBe('Ana')->and($original->dados)->toBe([]);
});
