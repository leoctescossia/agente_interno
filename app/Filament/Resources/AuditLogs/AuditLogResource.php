<?php

namespace App\Filament\Resources\AuditLogs;

use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\PanelFormat;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Support\PanelUser;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Auditoria das ações humanas no painel (somente leitura). Mostra as do tenant atual e as globais
 * (usuários). Antes/depois podem conter dados pessoais: visíveis só para quem pode revelá-los.
 */
class AuditLogResource extends Resource
{
    protected static ?string $model = AuditLog::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Administração';

    protected static ?string $modelLabel = 'registro de auditoria';

    protected static ?string $pluralModelLabel = 'auditoria';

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

    public static function getEloquentQuery(): Builder
    {
        $tenant = Filament::getTenant();

        return parent::getEloquentQuery()->where(fn (Builder $q) => $q->where('tenant_id', $tenant?->getKey())->orWhereNull('tenant_id'));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Quando')->dateTime('d/m/Y H:i:s')->sortable(),
                TextColumn::make('actor')->label('Quem')->searchable(),
                TextColumn::make('action')->label('Ação')->badge(),
                TextColumn::make('subject_type')->label('Objeto')->description(fn (AuditLog $r) => $r->subject_id),
                TextColumn::make('reason')->label('Motivo')->wrap()->placeholder('—'),
                TextColumn::make('ip')->label('IP')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('action')->label('Ação')
                    ->options(fn () => AuditLog::query()->distinct()->orderBy('action')->pluck('action', 'action')->all()),
            ])
            ->recordActions([
                Action::make('details')->label('Antes/depois')->icon(Heroicon::OutlinedEye)->color('gray')
                    ->visible(fn () => PanelUser::canRevealPii())
                    ->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
                    ->modalContent(fn (AuditLog $record) => view('filament.json-blocks', ['blocks' => [
                        'Antes' => PanelFormat::json($record->before),
                        'Depois' => PanelFormat::json($record->after),
                    ]])),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListAuditLogs::route('/')];
    }
}
