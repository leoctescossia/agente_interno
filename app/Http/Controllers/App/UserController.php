<?php

namespace App\Http\Controllers\App;

use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\App\Concerns\PanelContext;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Usuários do painel e perfis (fase F, só admin). Usuários são globais; o acesso a cada tenant fica em tenant_user. */
final class UserController
{
    use PanelContext;

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        $this->ensureAdmin($request);

        return Inertia::render('Users/Index', [
            'users' => User::query()->with('tenants')->orderBy('name')->get()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role->value,
                'canRevealPii' => $u->can_reveal_pii,
                'active' => $u->active,
                'twoFactor' => $u->getAppAuthenticationSecret() !== null,
                'tenants' => $u->tenants->pluck('id')->values(),
                'self' => $u->id === $this->user($request)->id,
            ])->values(),
            'tenantOptions' => Tenant::query()->orderBy('name')->get(['id', 'name', 'slug']),
            'roles' => array_map(fn (Role $r) => ['value' => $r->value, 'label' => $r->getLabel()], Role::cases()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ensureAdmin($request);

        return $this->save($request, null);
    }

    public function update(Request $request, int $user): RedirectResponse
    {
        $this->ensureAdmin($request);

        return $this->save($request, User::query()->findOrFail($user));
    }

    private function save(Request $request, ?User $record): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($record?->id)],
            'role' => ['required', Rule::enum(Role::class)],
            'can_reveal_pii' => ['boolean'],
            'active' => ['boolean'],
            'tenants' => ['array'],
            'tenants.*' => ['uuid', 'exists:tenants,id'],
        ]);
        $self = $record !== null && $record->id === $this->user($request)->id;
        $before = $record === null ? null : ['role' => $record->role->value, 'pii' => $record->can_reveal_pii, 'active' => $record->active, 'tenants' => $record->tenants->pluck('slug')->all()];
        $user = $record ?? new User;
        $user->fill([
            'name' => $data['name'],
            'email' => Str::lower($data['email']),
            'role' => $self ? $record->role : $data['role'],
            'can_reveal_pii' => (bool) ($data['can_reveal_pii'] ?? false),
            'active' => $self ? true : (bool) ($data['active'] ?? true),
        ]);
        $password = null;
        if ($record === null) {
            $user->password = $password = Str::password(20);
        }
        $user->save();
        $user->tenants()->sync($data['tenants'] ?? []);
        $user->load('tenants');
        $this->audit->log(AuditLogger::USER, $user, $before, ['role' => $user->role->value, 'pii' => $user->can_reveal_pii, 'active' => $user->active, 'tenants' => $user->tenants->pluck('slug')->all()]);

        $redirect = back()->with('status', $record === null ? 'Usuário criado.' : 'Usuário atualizado.');

        return $password !== null ? $redirect->with('result', ['password' => $password, 'email' => $user->email]) : $redirect;
    }
}
