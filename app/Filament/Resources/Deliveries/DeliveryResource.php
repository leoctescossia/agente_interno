<?php

namespace App\Filament\Resources\Deliveries;

use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Delivery\Models\DeliveryAttempt;
use App\Domain\Delivery\Redeliverer;
use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\PanelFormat;
use App\Filament\Resources\Conversations\ConversationResource;
use App\Filament\Resources\Deliveries\Pages\ListDeliveries;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use UnitEnum;

/** Entregas por callback: dead-letter e reentrega manual (§5, §15). */
class DeliveryResource extends Resource
{
    protected static ?string $model = Delivery::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static string|UnitEnum|null $navigationGroup = 'Operação';

    protected static ?string $modelLabel = 'entrega';

    protected static ?string $pluralModelLabel = 'entregas';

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

    public static function getNavigationBadge(): ?string
    {
        $dead = Delivery::query()->where('status', DeliveryStatus::Dead)->count();

        return $dead > 0 ? (string) $dead : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('conversation'))
            ->columns([
                TextColumn::make('created_at')->label('Criada')->dateTime('d/m/Y H:i:s')->sortable(),
                TextColumn::make('conversation.conversation_key')->label('Conversa')
                    ->url(fn (Delivery $r) => ConversationResource::getUrl('view', ['record' => $r->conversation_id])),
                TextColumn::make('delivery_seq')->label('Seq'),
                TextColumn::make('event')->label('Evento'),
                TextColumn::make('status')->badge()->formatStateUsing(fn (DeliveryStatus $state) => $state->value)
                    ->color(fn (DeliveryStatus $state) => match ($state) {
                        DeliveryStatus::Delivered => 'success',
                        DeliveryStatus::Dead => 'danger',
                        DeliveryStatus::Failed, DeliveryStatus::Pending => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('attempts')->label('Tentativas'),
                TextColumn::make('last_http_status')->label('HTTP')->placeholder('—'),
                TextColumn::make('last_error')->label('Último erro')->limit(50)->tooltip(fn ($state) => $state)->placeholder('—'),
                TextColumn::make('next_attempt_at')->label('Próxima tentativa')->dateTime('d/m/Y H:i:s')->placeholder('—'),
                TextColumn::make('delivered_at')->label('Entregue')->dateTime('d/m/Y H:i:s')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->multiple()->options(array_combine(
                    $v = array_map(fn (DeliveryStatus $s) => $s->value, DeliveryStatus::cases()), $v,
                )),
                SelectFilter::make('event')->label('Evento')->options([
                    Delivery::EVENT_RESPONSE_READY => Delivery::EVENT_RESPONSE_READY,
                    Delivery::EVENT_STATUS_CHANGED => Delivery::EVENT_STATUS_CHANGED,
                ]),
            ])
            ->recordActions([
                Action::make('details')->label('Detalhes')->icon(Heroicon::OutlinedEye)->color('gray')
                    ->modalWidth('7xl')->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
                    ->modalContent(fn (Delivery $record) => view('filament.json-blocks', ['blocks' => [
                        'Payload' => PanelFormat::json($record->payload),
                        'Tentativas' => PanelFormat::json($record->attemptsLog()->orderBy('created_at')->get()
                            ->map(fn (DeliveryAttempt $a) => ['em' => $a->created_at->format('d/m/Y H:i:s'), 'http' => $a->http_status, 'latencia_ms' => $a->latency_ms, 'erro' => $a->error, 'resposta' => $a->response_excerpt])
                            ->all()),
                    ]])),
                Action::make('redeliver')->label('Reenviar')->icon(Heroicon::OutlinedArrowPath)->color('warning')
                    ->visible(fn (Delivery $record) => in_array($record->status, Redeliverer::REDELIVERABLE, true)
                        && auth()->user() instanceof User && auth()->user()->canOperate())
                    ->schema([Textarea::make('reason')->label('Motivo')->required()->maxLength(200)])
                    ->action(function (Delivery $record, array $data, Redeliverer $redeliverer, AuditLogger $audit) {
                        try {
                            $before = $record->status->value;
                            $redeliverer->redeliver($record);
                        } catch (InvalidArgumentException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();

                            return;
                        }
                        $audit->log(AuditLogger::REDELIVER, $record, ['status' => $before], ['status' => 'pending'], $data['reason']);
                        Notification::make()->success()->title('Entrega reenfileirada.')->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListDeliveries::route('/')];
    }
}
