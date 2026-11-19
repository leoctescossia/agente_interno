<?php

namespace App\Filament\Support;

use App\Models\User;

/** Usuário autenticado do painel e atalhos de permissão (perfis em App\Domain\Panel\Role). */
final class PanelUser
{
    public static function get(): User
    {
        $user = auth()->user();
        assert($user instanceof User);

        return $user;
    }

    public static function isAdmin(): bool
    {
        return auth()->user() instanceof User && auth()->user()->isAdmin();
    }

    public static function canOperate(): bool
    {
        return auth()->user() instanceof User && auth()->user()->canOperate();
    }

    public static function canRevealPii(): bool
    {
        return auth()->user() instanceof User && auth()->user()->can_reveal_pii;
    }
}
