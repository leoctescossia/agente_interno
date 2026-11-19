<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();

        // Horizon::routeSmsNotificationsTo('15556667777');
        // Horizon::routeMailNotificationsTo('example@example.com');
        // Horizon::routeSlackNotificationsTo('slack-webhook-url', '#channel');
    }

    /** Acesso ao Horizon fora do ambiente local. */
    protected function gate(): void
    {
        // Só admins ativos do painel; com 2FA obrigatório, só quem já configurou o app autenticador
        // (o Horizon não passa pela tela de configuração do 2FA do painel).
        Gate::define('viewHorizon', fn ($user = null) => $user instanceof User && $user->active && $user->isAdmin()
            && (! config('ane.panel.require_mfa') || $user->getAppAuthenticationSecret() !== null));
    }
}
