<?php

use Illuminate\Support\Facades\Storage;

it('aponta falhas de configuração de produção', function () {
    config(['app.debug' => true, 'app.url' => 'http://ane.test', 'ane.panel.require_mfa' => false]);

    $this->artisan('ane:check-production')
        ->expectsOutputToContain('Falhas:')
        ->assertFailed();
});

it('passa com a configuração de produção completa', function () {
    app()->detectEnvironment(fn () => 'production');
    config([
        'app.debug' => false, 'app.url' => 'https://ane.exemplo.com', 'session.secure' => true, 'session.encrypt' => true,
        'ane.api_keys.pepper' => str_repeat('p', 32), 'ane.panel.require_mfa' => true, 'ane.llm.openai.api_key' => 'sk-teste',
    ]);

    $this->artisan('ane:check-production')->expectsOutputToContain('Falhas: 0')->assertSuccessful();
});

it('detecta disco de mídia que devolve conteúdo diferente do gravado', function () {
    $disk = Mockery::mock(Storage::disk('media'))->makePartial();
    $disk->shouldReceive('get')->andReturn('outro conteúdo');
    Storage::set('media', $disk);
    app()->detectEnvironment(fn () => 'production');
    config(['app.debug' => false, 'app.url' => 'https://ane.exemplo.com', 'session.secure' => true,
        'ane.api_keys.pepper' => str_repeat('p', 32), 'ane.llm.openai.api_key' => 'sk-teste']);

    $this->artisan('ane:check-production')->expectsOutputToContain('o conteúdo lido difere do gravado')->assertFailed();
});
