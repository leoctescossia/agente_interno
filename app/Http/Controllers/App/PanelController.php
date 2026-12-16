<?php

namespace App\Http\Controllers\App;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class PanelController
{
    /** /painel: abre o primeiro tenant acessível. */
    public function index(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenant = $user->accessibleTenants()->first();

        return $tenant !== null
            ? redirect()->route('panel.dashboard', ['tenant' => $tenant->slug])
            : Inertia::render('NoTenant');
    }

    public function dashboard(): Response
    {
        return Inertia::render('Dashboard');
    }
}
