<?php

namespace App\Filament\Resources\Users;

use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\Models\Tenant;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Support\PanelUser;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use UnitEnum;

/** Usuários do painel e perfis (só admin). Usuários são globais: o acesso a cada tenant fica em tenant_user. */
class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Administração';

    protected static ?string $modelLabel = 'usuário';

    protected static ?string $pluralModelLabel = 'usuários';

    public static function canAccess(): bool
    {
        return PanelUser::isAdmin();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('tenants'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nome')->searchable(),
                TextColumn::make('email')->label('E-mail')->searchable(),
                TextColumn::make('role')->label('Perfil')->badge(),
                IconColumn::make('can_reveal_pii')->label('Revela PII')->boolean(),
                IconColumn::make('mfa')->label('2FA')->boolean()->state(fn (User $r) => $r->getAppAuthenticationSecret() !== null),
                TextColumn::make('tenants.slug')->label('Tenants')->badge()->placeholder(fn (User $r) => $r->isAdmin() ? 'todos' : 'nenhum'),
                IconColumn::make('active')->label('Ativo')->boolean(),
            ])
            ->recordActions([self::formAction('edit', 'Editar')]);
    }

    public static function formAction(string $name, string $label): Action
    {
        $creating = $name === 'create';

        return Action::make($name)->label($label)->icon($creating ? Heroicon::OutlinedUserPlus : Heroicon::OutlinedPencilSquare)
            ->fillForm(fn (?User $record) => $record === null ? ['role' => Role::Leitura->value, 'active' => true] : [
                'name' => $record->name, 'email' => $record->email, 'role' => $record->role->value,
                'can_reveal_pii' => $record->can_reveal_pii, 'active' => $record->active,
                'tenants' => $record->tenants->pluck('id')->all(),
            ])
            ->schema(fn (?User $record) => [
                TextInput::make('name')->label('Nome')->required()->maxLength(120),
                TextInput::make('email')->label('E-mail')->email()->required()->maxLength(190)
                    ->unique(User::class, 'email', ignorable: $record),
                Select::make('role')->label('Perfil')->options(Role::class)->required(),
                Toggle::make('can_reveal_pii')->label('Pode revelar dados pessoais (com motivo e auditoria)'),
                CheckboxList::make('tenants')->label('Tenants (admin enxerga todos)')
                    ->options(fn () => Tenant::query()->orderBy('name')->pluck('name', 'id')->all()),
                Toggle::make('active')->label('Ativo')
                    ->disabled(fn () => $record !== null && $record->id === PanelUser::get()->id),
            ])
            ->action(function (array $data, ?User $record, AuditLogger $audit) {
                $before = $record === null ? null : ['role' => $record->role->value, 'pii' => $record->can_reveal_pii, 'active' => $record->active, 'tenants' => $record->tenants->pluck('slug')->all()];
                $password = null;
                $user = $record ?? new User;
                $user->fill([
                    'name' => $data['name'],
                    'email' => Str::lower($data['email']),
                    'role' => $data['role'],
                    'can_reveal_pii' => (bool) ($data['can_reveal_pii'] ?? false),
                    'active' => $record !== null && $record->id === PanelUser::get()->id ? true : (bool) ($data['active'] ?? true),
                ]);
                if ($record === null) {
                    $user->password = $password = Str::password(20);
                }
                $user->save();
                $user->tenants()->sync($data['tenants'] ?? []);
                $user->load('tenants');

                $audit->log(AuditLogger::USER, $user, $before, ['role' => $user->role->value, 'pii' => $user->can_reveal_pii, 'active' => $user->active, 'tenants' => $user->tenants->pluck('slug')->all()]);

                $notification = Notification::make()->success()->title($record === null ? 'Usuário criado' : 'Usuário atualizado');
                if ($password !== null) {
                    $notification->persistent()->body("Senha inicial (mostrada só agora): $password");
                }
                $notification->send();
            });
    }

    public static function getPages(): array
    {
        return ['index' => ListUsers::route('/')];
    }
}
