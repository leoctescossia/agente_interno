<?php

namespace App\Providers;

use App\Domain\Conversation\Turn\NoReplyTurnHandler;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Descartado ao fim de cada request e de cada job: o tenant nunca vaza para a próxima execução.
        $this->app->scoped(TenantContext::class);

        // Fase 1: sem interpretação/resposta. Substituído pelo pipeline real nas Fases 3–4.
        $this->app->bind(TurnHandler::class, NoReplyTurnHandler::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
    }
}
