<?php

use App\Logging\MaskPii;
use App\Logging\MaskPiiProcessor;
use App\Logging\SentryScrubber;
use Illuminate\Support\Facades\Log;
use Monolog\Level;
use Monolog\LogRecord;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;

it('mascara CPF, e-mail e telefone em mensagem, contexto e extra, preservando ids', function () {
    $record = new LogRecord(new DateTimeImmutable, 'app', Level::Warning, 'cliente 529.982.247-25 escreveu',
        ['texto' => ['email: maria@exemplo.com', 'tel (84) 99999-0000'], 'turn_id' => '01a1f3ec-f9e0-7c87-8e0e-4a9cbaf3ec22', 'latencia_ms' => 12345678901],
        ['conversation_key' => 'conta1:+5584999990000', 'request_id' => 'req_01M7SYSYEPWZ2HYEB02BXFCRVZ']);

    $masked = (new MaskPiiProcessor)($record);

    expect($masked->message)->toBe('cliente ••• escreveu')
        ->and($masked->context['texto'])->toBe(['email: •••', 'tel •••'])
        ->and($masked->context['turn_id'])->toBe('01a1f3ec-f9e0-7c87-8e0e-4a9cbaf3ec22')
        ->and($masked->context['latencia_ms'])->toBe(12345678901)
        ->and($masked->extra['conversation_key'])->not->toContain('84999990000')
        ->and($masked->extra['request_id'])->toBe('req_01M7SYSYEPWZ2HYEB02BXFCRVZ');
});

it('está ligado nos canais de log', function () {
    foreach (['json', 'single', 'daily', 'stderr'] as $channel) {
        expect(config("logging.channels.$channel.tap"))->toContain(MaskPii::class);
    }
    $processors = Log::channel('single')->getLogger()->getProcessors();
    expect(collect($processors)->contains(fn ($p) => $p instanceof MaskPiiProcessor))->toBeTrue();
});

it('Sentry: before_send mascara dados pessoais e nunca envia PII padrão', function () {
    $event = Event::createEvent();
    $event->setExceptions([new ExceptionDataBag(new RuntimeException('x'), null)]);
    $event->getExceptions()[0]->setValue('CPF 529.982.247-25 inválido');
    $event->setMessage('falou com maria@exemplo.com');
    $event->setBreadcrumb([new Breadcrumb('info', 'default', 'log', 'tel 84 99999-0000')]);

    $scrubbed = SentryScrubber::beforeSend($event);

    expect($scrubbed->getExceptions()[0]->getValue())->toBe('CPF ••• inválido')
        ->and($scrubbed->getMessage())->toBe('falou com •••')
        ->and($scrubbed->getBreadcrumbs()[0]->getMessage())->toBe('tel •••')
        ->and(config('sentry.send_default_pii'))->toBeFalse()
        ->and(config('sentry.before_send'))->toBe([SentryScrubber::class, 'beforeSend']);
});
