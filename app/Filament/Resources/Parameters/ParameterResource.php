<?php

namespace App\Filament\Resources\Parameters;

use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowParameter;
use App\Domain\Flow\ParameterResolver;
use App\Domain\Panel\PanelFormat;
use App\Domain\Panel\ParameterEditor;
use App\Filament\Resources\Parameters\Pages\ListParameters;
use App\Filament\Support\PanelUser;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use UnitEnum;

/**
 * Parâmetros editáveis (flow_parameters): sobrescrevem o padrão do núcleo e o do fluxo, para o tenant
 * inteiro ou só para um fluxo. Valem a partir do próximo turno.
 */
class ParameterResource extends Resource
{
    protected static ?string $model = FlowParameter::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'Configuração';

    protected static ?string $modelLabel = 'parâmetro';

    protected static ?string $pluralModelLabel = 'parâmetros';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false; // ação "Definir parâmetro"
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
                TextColumn::make('key')->label('Parâmetro')->searchable()->sortable(),
                TextColumn::make('value')->label('Valor')->state(fn (FlowParameter $r) => ParameterEditor::display($r->value))->placeholder('nulo (desligado)'),
                TextColumn::make('flowDefinition.name')->label('Escopo')->placeholder('tenant (todos os fluxos)'),
                TextColumn::make('description')->label('Descrição')->placeholder('—')->wrap(),
                TextColumn::make('updated_by')->label('Por')->placeholder('—'),
                TextColumn::make('updated_at')->label('Atualizado')->since(),
            ])
            ->recordActions([
                self::editAction('edit', 'Editar')
                    ->fillForm(fn (FlowParameter $record) => [
                        'flow_definition_id' => $record->flow_definition_id,
                        'key' => $record->key,
                        'value' => ParameterEditor::display($record->value),
                        'description' => $record->description,
                    ]),
                Action::make('delete')->label('Remover')->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->visible(fn () => PanelUser::isAdmin())
                    ->modalDescription('O parâmetro volta ao padrão do fluxo ou do núcleo.')
                    ->schema([Textarea::make('reason')->label('Motivo')->required()->maxLength(200)])
                    ->action(function (FlowParameter $record, array $data, ParameterEditor $editor) {
                        $editor->delete($record, $data['reason'], PanelUser::get());
                        Notification::make()->success()->title("{$record->key} voltou ao padrão.")->send();
                    }),
            ]);
    }

    public static function editAction(string $name, string $label): Action
    {
        return Action::make($name)->label($label)->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn () => PanelUser::isAdmin())
            ->schema([
                Select::make('flow_definition_id')->label('Escopo')->placeholder('tenant (todos os fluxos)')
                    ->options(fn () => FlowDefinition::query()->pluck('name', 'id')->all())->live(),
                Select::make('key')->label('Parâmetro')->required()->searchable()->live()
                    ->options(fn (Get $get) => collect(app(ParameterEditor::class)->known(self::definition($get('flow_definition_id'))))
                        ->mapWithKeys(fn (array $info, string $key) => [$key => "$key ({$info['tipo']}, {$info['origem']})"])->all()),
                TextInput::make('value')->label('Valor')->maxLength(2000)
                    ->helperText(function (Get $get) {
                        $info = app(ParameterEditor::class)->known(self::definition($get('flow_definition_id')))[(string) $get('key')] ?? null;

                        return $info === null ? 'Vazio = nulo (desligado).' : trim(($info['descricao'] ?? '').' Tipo: '.$info['tipo']
                            .'. Padrão: '.(ParameterEditor::display($info['padrao']) ?: 'nulo').'. Listas: JSON ou separadas por vírgula. Vazio = nulo.');
                    })
                    ->rules([fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($get) {
                        try {
                            app(ParameterEditor::class)->parse((string) $get('key'), is_scalar($value) ? (string) $value : null, self::definition($get('flow_definition_id')));
                        } catch (InvalidArgumentException $e) {
                            $fail($e->getMessage());
                        }
                    }]),
                TextInput::make('description')->label('Descrição')->maxLength(255),
                Textarea::make('reason')->label('Motivo')->required()->maxLength(200),
            ])
            ->action(function (array $data, ParameterEditor $editor) {
                $definition = self::definition($data['flow_definition_id'] ?? null);
                try {
                    $value = $editor->parse($data['key'], $data['value'] ?? null, $definition);
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }
                $editor->save($definition, $data['key'], $value, $data['description'] ?? null, $data['reason'], PanelUser::get());
                Notification::make()->success()->title("{$data['key']} salvo. Vale a partir do próximo turno.")->send();
            });
    }

    public static function effectiveAction(): Action
    {
        return Action::make('effective')->label('Valores efetivos')->icon(Heroicon::OutlinedListBullet)->color('gray')
            ->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
            ->modalContent(function (ParameterResolver $resolver) {
                $blocks = [];
                foreach (FlowDefinition::query()->with('publishedVersion')->get() as $definition) {
                    if ($definition->publishedVersion !== null) {
                        $values = $resolver->snapshot($definition->publishedVersion)->values;
                        ksort($values);
                        $blocks[$definition->publishedVersion->label()] = PanelFormat::json($values);
                    }
                }

                return view('filament.json-blocks', ['blocks' => $blocks ?: ['—' => 'Nenhum fluxo publicado.']]);
            });
    }

    private static function definition(mixed $id): ?FlowDefinition
    {
        return is_string($id) && $id !== '' ? FlowDefinition::query()->with('publishedVersion')->find($id) : null;
    }

    public static function getPages(): array
    {
        return ['index' => ListParameters::route('/')];
    }
}
