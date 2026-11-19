<?php

namespace App\Filament\Resources\Flows;

use App\Domain\Flow\Models\FlowDefinition;
use App\Filament\Resources\Flows\Pages\ListFlows;
use App\Filament\Resources\Flows\Pages\ViewFlow;
use App\Filament\Resources\Flows\RelationManagers\VersionsRelationManager;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Fluxos do tenant: versões, editor YAML validado, publicação, rollback e migração de conversas (§6, §15). */
class FlowResource extends Resource
{
    protected static ?string $model = FlowDefinition::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsPointingOut;

    protected static string|UnitEnum|null $navigationGroup = 'Configuração';

    protected static ?string $modelLabel = 'fluxo';

    protected static ?string $pluralModelLabel = 'fluxos';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 1;

    public static function canCreate(): bool
    {
        return false; // fluxos nascem pela importação (ação "Importar fluxo")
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
            ->modifyQueryUsing(fn ($query) => $query->with('publishedVersion')->withCount('versions'))
            ->columns([
                TextColumn::make('name')->label('Fluxo')->searchable(),
                TextColumn::make('publishedVersion.number')->label('Publicada')->prefix('v')->placeholder('nenhuma'),
                TextColumn::make('publishedVersion.published_at')->label('Publicada em')->dateTime('d/m/Y H:i')->placeholder('—'),
                TextColumn::make('versions_count')->label('Versões'),
                TextColumn::make('updated_at')->label('Atualizado')->since(),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getRelations(): array
    {
        return [VersionsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFlows::route('/'),
            'view' => ViewFlow::route('/{record}'),
        ];
    }
}
