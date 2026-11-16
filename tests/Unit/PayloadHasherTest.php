<?php

use App\Domain\Conversation\ConversationKey;
use App\Domain\Conversation\PayloadHasher;
use App\Domain\Conversation\Turn\TurnScheduler;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;

it('o hash não depende da ordem das chaves', function () {
    expect(PayloadHasher::hash(['a' => 1, 'b' => ['x' => 1, 'y' => 2]]))
        ->toBe(PayloadHasher::hash(['b' => ['y' => 2, 'x' => 1], 'a' => 1]));
});

it('o hash muda com o conteúdo e com o arquivo enviado', function () {
    $base = ['text' => 'a', 'attachments' => [['id' => 'f', 'kind' => 'image']]];

    expect(PayloadHasher::hash($base))->not->toBe(PayloadHasher::hash([...$base, 'text' => 'b']))
        ->and(PayloadHasher::hash($base, ['f' => 'aaa']))->not->toBe(PayloadHasher::hash($base, ['f' => 'bbb']));
});

it('autor e sombra ausentes equivalem aos padrões', function () {
    expect(PayloadHasher::hash(['text' => 'a']))->toBe(PayloadHasher::hash(['text' => 'a', 'author' => 'cliente', 'shadow' => false]));
});

it('valida o formato da conversation_key', function (string $key, bool $valid) {
    expect(ConversationKey::isValid($key))->toBe($valid);
})->with([
    ['conta1:+5584999990000', true],
    ['loja_2:cliente.123', true],
    ['Conta1:+55', false],
    ['semdoispontos', false],
    ['conta1:', false],
    ['conta1:a b', false],
]);

it('o prazo do debounce respeita a janela e a espera máxima, sobrescrevíveis por tenant', function () {
    $scheduler = new TurnScheduler;
    $first = Carbon::parse('2026-11-16 10:00:00');
    $tenant = new Tenant(['settings' => []]);

    expect($scheduler->deadline($tenant, $first, $first)->toTimeString())->toBe('10:00:04')
        ->and($scheduler->deadline($tenant, $first, $first->copy()->addSeconds(13))->toTimeString())->toBe('10:00:15');

    $custom = new Tenant(['settings' => ['debounce' => ['window_ms' => 1000, 'max_wait_ms' => 5000]]]);
    expect($scheduler->deadline($custom, $first, $first->copy()->addSeconds(2))->toTimeString())->toBe('10:00:03');
});
