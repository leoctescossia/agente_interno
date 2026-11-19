<?php

namespace App\Filament\Resources\Templates;

use App\Domain\Flow\Exceptions\FlowCompilationFailed;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\MessageTemplate;
use App\Domain\Panel\TemplateEditor;
use App\Filament\Resources\Templates\Pages\ListTemplates;
use App\Filament\Support\PanelUser;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Templates de mensagem versionados. Editar = nova versão, validada contra as versões publicadas. */
class TemplateResource extends Resource
{
    protected static ?string $model = MessageTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static string|UnitEnum|null $navigationGroup = 'Configuração';

    protected static ?string $modelLabel = 'template';

    protected static ?string $pluralModelLabel = 'templates';

    protected static ?int $navigationSort = 3;

    public static function canCreate(): bool
    {
        return false; // templates nascem com o fluxo (seção `templates` do YAML)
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
            ->modifyQueryUsing(fn (Builder $query) => $query->with('flowDefinition'))
            ->defaultSort('key')
            ->columns([
                TextColumn::make('key')->label('Chave')->searchable()->sortable(),
                TextColumn::make('flowDefinition.name')->label('Fluxo')->placeholder('tenant (todos)'),
                TextColumn::make('mode')->label('Modo')->badge()->color(fn (string $state) => $state === MessageTemplate::MODE_EXACT ? 'gray' : 'info'),
                TextColumn::make('body')->label('Texto')->limit(80)->wrap()->searchable(),
                TextColumn::make('version')->label('Versão')->prefix('v'),
                IconColumn::make('active')->label('Ativa')->boolean(),
                TextColumn::make('updated_by')->label('Por')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Criada')->dateTime('d/m/Y H:i')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('active')->label('Versão ativa')->default(true),
                SelectFilter::make('flow_definition_id')->label('Fluxo')
                    ->options(fn () => FlowDefinition::query()->pluck('name', 'id')->all()),
                SelectFilter::make('mode')->label('Modo')->options([MessageTemplate::MODE_EXACT => 'exato', MessageTemplate::MODE_ADAPTIVE => 'adaptável']),
            ])
            ->recordActions([
                Action::make('newVersion')->label('Editar')->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (MessageTemplate $record) => $record->active && PanelUser::isAdmin())
                    ->modalWidth('3xl')
                    ->fillForm(fn (MessageTemplate $record) => ['mode' => $record->mode, 'body' => $record->body])
                    ->schema(fn (MessageTemplate $record) => [
                        Select::make('mode')->label('Modo')->required()
                            ->options([MessageTemplate::MODE_EXACT => 'exato (enviado sem reformulação)', MessageTemplate::MODE_ADAPTIVE => 'adaptável (o modelo pode reescrever)']),
                        Textarea::make('body')->label('Texto')->required()->rows(8)
                            ->helperText('Variáveis: {{ nome }} ou {{ nome | primeiro_nome }}. Usadas hoje: '.(implode(', ', $record->variables) ?: 'nenhuma')
                                .($record->required_snippets !== [] ? '. Trechos obrigatórios: '.implode(' · ', $record->required_snippets) : '')),
                        Textarea::make('reason')->label('Motivo')->required()->maxLength(200),
                    ])
                    ->action(function (MessageTemplate $record, array $data, TemplateEditor $editor) {
                        try {
                            $new = $editor->saveVersion($record, $data['mode'], $data['body'], $data['reason'], PanelUser::get());
                        } catch (FlowCompilationFailed $e) {
                            Notification::make()->danger()->title('Template não alterado')->body(implode("\n", array_slice($e->errors, 0, 10)))->send();

                            return;
                        }
                        Notification::make()->success()->title($new->id === $record->id ? 'Sem mudanças.' : "{$new->key} v{$new->version} ativa.")->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListTemplates::route('/')];
    }
}
