<?php

namespace App\Filament\Resources\Conversations;

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Memory\Models\ConversationStateRecord;
use App\Domain\Panel\PanelFormat;
use App\Filament\Resources\Conversations\Pages\ListConversations;
use App\Filament\Resources\Conversations\Pages\ViewConversation;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Conversas do tenant: lista com filtros e detalhe (linha do tempo, estado, turnos, mídia, LLM, ferramentas, entregas).
 * Conversas nascem só pela API; o painel não cria nem apaga.
 */
class ConversationResource extends Resource
{
    protected static ?string $model = Conversation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|UnitEnum|null $navigationGroup = 'Atendimento';

    protected static ?string $modelLabel = 'conversa';

    protected static ?string $pluralModelLabel = 'conversas';

    protected static ?string $recordTitleAttribute = 'conversation_key';

    protected static ?int $navigationSort = 1;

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

    /** @return array<string, string> */
    public static function statusOptions(): array
    {
        $options = [];
        foreach (ConversationStatus::cases() as $case) {
            $options[$case->value] = $case->value;
        }

        return $options;
    }

    public static function statusColor(ConversationStatus $status): string
    {
        return match ($status) {
            ConversationStatus::EmAndamento => 'info',
            ConversationStatus::AguardandoCliente => 'gray',
            ConversationStatus::Humano => 'warning',
            ConversationStatus::Encerrada => 'success',
            ConversationStatus::Erro => 'danger',
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('stateRecord'))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('conversation_key')->label('Conversa')->searchable()->copyable(),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (ConversationStatus $state) => $state->value)
                    ->color(fn (ConversationStatus $state) => self::statusColor($state)),
                TextColumn::make('stateRecord.etapa')->label('Etapa')->placeholder('—'),
                IconColumn::make('shadow')->label('Sombra')->boolean()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('cost_total_micros')->label('Custo')->sortable()
                    ->formatStateUsing(fn (?int $state) => PanelFormat::cost($state)),
                TextColumn::make('last_inbound_at')->label('Última mensagem')->dateTime('d/m/Y H:i')->sortable()->since()
                    ->dateTimeTooltip('d/m/Y H:i:s'),
                TextColumn::make('created_at')->label('Início')->dateTime('d/m/Y H:i')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(self::statusOptions())->multiple(),
                SelectFilter::make('etapa')
                    ->options(fn () => ConversationStateRecord::query()->whereNotNull('etapa')->distinct()->orderBy('etapa')->pluck('etapa', 'etapa')->all())
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('stateRecord', fn (Builder $q) => $q->where('etapa', $data['value']))
                        : $query),
                Filter::make('periodo')
                    ->schema([
                        DatePicker::make('de')->label('Última mensagem de'),
                        DatePicker::make('ate')->label('até'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['de'] ?? null, fn (Builder $q, $d) => $q->where('last_inbound_at', '>=', $d))
                        ->when($data['ate'] ?? null, fn (Builder $q, $d) => $q->where('last_inbound_at', '<', now()->parse($d)->addDay()))),
                Filter::make('custo')
                    ->schema([TextInput::make('min_usd')->label('Custo mínimo (US$)')->numeric()->minValue(0)])
                    ->query(fn (Builder $query, array $data) => filled($data['min_usd'] ?? null)
                        ? $query->where('cost_total_micros', '>=', (int) round((float) $data['min_usd'] * 1_000_000))
                        : $query),
                Filter::make('com_erro')->label('Com erro')->toggle()
                    ->query(fn (Builder $query) => $query->where(fn (Builder $q) => $q
                        ->where('status', ConversationStatus::Erro)
                        ->orWhereHas('turns', fn (Builder $t) => $t->whereNotNull('error')->where('dry_run', false)))),
                TernaryFilter::make('shadow')->label('Modo sombra'),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\TurnsRelationManager::class,
            RelationManagers\StateEventsRelationManager::class,
            RelationManagers\MediaAnalysesRelationManager::class,
            RelationManagers\LlmCallsRelationManager::class,
            RelationManagers\ToolCallsRelationManager::class,
            RelationManagers\DeliveriesRelationManager::class,
            RelationManagers\HandoffsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListConversations::route('/'),
            'view' => ViewConversation::route('/{record}'),
        ];
    }
}
