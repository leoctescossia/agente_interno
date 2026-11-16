<?php

use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeLlmProvider as Fake;
use Tests\Support\MediaScenario;
use Tests\Support\SyntheticMedia as S;

it('apaga o arquivo vencido e mantém os campos extraídos (LGPD, D-06)', function () {
    $s = MediaScenario::make($this, $this->makeClient());
    $this->llm->push('midia.classificacao', Fake::classification('documento_identidade', 0.95, 'rg', 'frente'))
        ->push('midia.extracao', Fake::extraction(['nome' => ['MARIA DE TESTE', 0.9], 'cpf' => ['529.982.247-25', 0.9]]));
    [, $attachment] = $s->upload(S::jpeg(S::card()));
    $attachment = $s->analyze($attachment);
    $path = $attachment->storage_path;

    $this->artisan('ane:purge-media')->assertSuccessful();
    Storage::disk('media')->assertExists($path); // ainda no prazo

    $this->travel(31)->days();
    $this->artisan('ane:purge-media')->expectsOutputToContain('expurgados: 1')->assertSuccessful();

    Storage::disk('media')->assertMissing($path);
    expect($s->as(fn () => $attachment->fresh())->status)->toBe('purged')
        ->and($s->analyses($attachment)->sole()->fields['cpf']['valor'])->toBe('529.982.247-25');
});
