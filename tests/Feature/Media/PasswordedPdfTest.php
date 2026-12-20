<?php

use App\Domain\Ai\Supervision\Supervisor;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Media\Pdf\PasswordedFiles;
use Tests\Support\AgentFlow;
use Tests\Support\FakeLlmProvider as Fake;
use Tests\Support\MediaScenario;
use Tests\Support\SyntheticMedia as S;

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    $this->flow = ($this->as)(fn () => AgentFlow::make());
    $this->s = new MediaScenario($this, $this->tenant, $this->key);
    $this->run = function (string $turnId): ?int {
        $this->travel(5)->seconds();

        return ($this->as)(fn () => app(TurnOrchestrator::class)->run($turnId));
    };
    $this->say = fn (string $text, string $id) => $this->postMessage($this->key, $this->messagePayload(['text' => $text, 'message_id' => $id]))->json('turn_id');
    $this->input = fn (int $i) => $this->flow->driver->requests[$i]['request']->messages[0]->text;
    $this->locked = function (?string $text = null): array {
        [$message, $file] = $this->s->upload(S::encryptedPdf(S::textPdf([['CONTA DE ENERGIA', 'Titular: MARIA DE TESTE']])), 'conta.pdf', 'document', $text);

        return [$message, $this->s->analyze($file)];
    };
});

it('abre o PDF com a senha enviada depois, lê e avisa o agente; senha errada mantém fechado', function () {
    [$message, $file] = ($this->locked)();
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['O arquivo tem senha. Pode mandar sem senha?']]));
    expect(($this->run)($message['turn_id']))->toBeNull()
        ->and(($this->input)(0))->toContain('"conta.pdf" está protegido por senha (confirmado pelo sistema)');

    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Essa senha não abriu.']]));
    ($this->run)(($this->say)('a senha é 99999', 's1'));
    expect(($this->input)(1))->toContain('continua fechado por senha');

    $turn = ($this->say)('desculpa, a senha é: senha-usuario.', 's2');
    expect(($this->run)($turn))->toBe(2); // espera a leitura do arquivo aberto
    $opened = ($this->as)(fn () => MessageAttachment::query()->where('duplicate_of', $file->id)->sole());
    $this->llm->push('midia.classificacao', Fake::classification('fatura_energia', 0.95));
    $this->llm->push('midia.extracao', Fake::extraction(['titular_nome' => ['MARIA DE TESTE', 0.95]]));
    expect($this->s->analyze($opened)->status)->toBe('analyzed')
        ->and($this->s->analyses($opened)->sole()->fields['titular_nome']['valor'])->toBe('MARIA DE TESTE');

    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Consegui abrir!']]));
    expect(($this->run)($turn))->toBeNull()
        ->and(($this->input)(2))->toContain('foi aberto pelo sistema com a senha')->toContain('"tipo":"fatura_energia"')->not->toContain('continua fechado')
        ->and(($this->as)(fn () => Delivery::query()->where('event', 'response.ready')->count()))->toBe(3)
        ->and(($this->as)(fn () => MessageAttachment::query()->count()))->toBe(2);
});

it('senha na mesma mensagem do arquivo já abre', function () {
    [$message, $file] = ($this->locked)('segue a conta, senha senha-usuario');

    expect(($this->run)($message['turn_id']))->toBe(2)
        ->and(($this->as)(fn () => MessageAttachment::query()->where('duplicate_of', $file->id)->exists()))->toBeTrue();
});

it('separa as possíveis senhas do texto do cliente', function (string $text, array $expected) {
    expect(PasswordedFiles::candidates([$text]))->toContain(...$expected);
})->with([
    ['a senha é 12345', ['12345']],
    ['senha: Ab#9x!', ['Ab#9x', 'Ab#9x!']],
    ['529.982.247-25', ['52998224725', '52998', '5299', '529982']],
    ['é 529 982', ['529982']],
]);

it('supervisora recebe a causa confirmada da recusa do arquivo', function () {
    [, $file] = ($this->locked)();
    $analysis = ($this->as)(fn () => MediaAnalysis::query()->where('attachment_id', $file->id)->sole());

    expect(implode(' ', (new ReflectionMethod(Supervisor::class, 'readingNotes'))->invoke(null, $analysis)))
        ->toContain('CONFIRMADA pelo sistema')->toContain('protegido por senha');
});
