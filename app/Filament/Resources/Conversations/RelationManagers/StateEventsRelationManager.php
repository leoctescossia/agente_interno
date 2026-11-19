<?php

namespace App\Filament\Resources\Conversations\RelationManagers;

use App\Domain\Memory\Models\StateEvent;
use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\PanelFormat;
use App\Domain\Panel\PiiMasker;
use App\Filament\Support\PanelUser;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Auditoria do estado (state_events): valores mascarados; revelar uma linha exige permissão e motivo. */
class StateEventsRelationManager extends RelationManager
{
    protected static string $relationship = 'stateEvents';

    protected static ?string $title = 'Alterações do estado';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Quando')->dateTime('d/m/Y H:i:s'),
                TextColumn::make('path')->label('Campo')->searchable(),
                TextColumn::make('before')->label('Antes')->state(fn (StateEvent $r) => self::mask($r->path, $r->before)),
                TextColumn::make('after')->label('Depois')->state(fn (StateEvent $r) => self::mask($r->path, $r->after)),
                IconColumn::make('accepted')->label('Aceita')->boolean(),
                TextColumn::make('origin')->label('Origem')->badge(),
                TextColumn::make('reason')->label('Motivo')->wrap(),
                TextColumn::make('actor')->label('Quem')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('origin')->label('Origem')->options(array_combine(
                    $o = ['interpretacao', 'documento', 'motor', 'painel', 'importacao', 'migracao'], $o,
                )),
            ])
            ->recordActions([
                Action::make('reveal')->label('Revelar')->icon(Heroicon::OutlinedEye)->color('gray')
                    ->visible(fn () => PanelUser::get()->can_reveal_pii)
                    ->schema([Textarea::make('reason')->label('Motivo')->required()->maxLength(500)])
                    ->modalSubmitActionLabel('Revelar')
                    ->action(function (StateEvent $record, array $data, AuditLogger $audit) {
                        $audit->log(AuditLogger::REVEAL_PII, $record, null, null, $data['reason']);
                        Notification::make()->info()->persistent()
                            ->title($record->path)
                            ->body('Antes: '.PanelFormat::json($record->before)."\nDepois: ".PanelFormat::json($record->after))
                            ->send();
                    }),
            ]);
    }

    /** Campos de dados e registros pessoais do núcleo saem mascarados; etapa, tentativas etc. não são dados pessoais. */
    private static function mask(string $path, mixed $envelope): string
    {
        if ($envelope === null) {
            return '—';
        }
        if (! preg_match('/^(dados\.|core\.(documentos|cliente|contato))/', $path)) {
            return mb_strimwidth(PanelFormat::json($envelope), 0, 120, '…');
        }
        $value = is_array($envelope) && array_key_exists('valor', $envelope) ? $envelope['valor'] : $envelope;

        return PiiMasker::value($value);
    }
}
