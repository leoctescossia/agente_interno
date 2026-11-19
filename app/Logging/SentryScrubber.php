<?php

namespace App\Logging;

use App\Domain\Panel\PiiMasker;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;

/**
 * `before_send` do Sentry (opcional, ligado só com SENTRY_LARAVEL_DSN): nenhum CPF, CNPJ, e-mail ou
 * telefone sai nas mensagens de erro, nos extras nem nos breadcrumbs (§13).
 */
final class SentryScrubber
{
    public static function beforeSend(Event $event, ?EventHint $hint = null): Event
    {
        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(PiiMasker::text($exception->getValue()));
        }
        if (($message = $event->getMessage()) !== null) {
            $event->setMessage(PiiMasker::text($message));
        }
        $event->setExtra(array_map(fn ($v) => is_string($v) ? PiiMasker::text($v) : $v, $event->getExtra()));
        $event->setBreadcrumb(array_map(
            fn (Breadcrumb $b) => $b->getMessage() !== null ? $b->withMessage(PiiMasker::text($b->getMessage())) : $b,
            $event->getBreadcrumbs(),
        ));

        return $event;
    }
}
