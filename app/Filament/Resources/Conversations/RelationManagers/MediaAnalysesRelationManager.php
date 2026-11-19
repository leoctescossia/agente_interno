<?php

namespace App\Filament\Resources\Conversations\RelationManagers;

use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\PanelFormat;
use App\Domain\Panel\PiiMasker;
use App\Filament\Support\PanelUser;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Análises de mídia: classificação, qualidade, problemas e campos extraídos (mascarados). */
class MediaAnalysesRelationManager extends RelationManager
{
    protected static string $relationship = 'mediaAnalyses';

    protected static ?string $title = 'Mídia';

    /** @var list<string> análises cujos campos foram revelados nesta página (auditado) */
    public array $revealed = [];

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
                TextColumn::make('page')->label('Pág.'),
                TextColumn::make('status')->badge(),
                TextColumn::make('classification')->label('Tipo')->placeholder('—')
                    ->description(fn (MediaAnalysis $r) => trim(($r->document_subtype ?? '').' '.($r->side ?? ''))),
                TextColumn::make('classification_confidence')->label('Confiança')->numeric(2)->placeholder('—'),
                TextColumn::make('problems')->label('Problemas')->badge()->color('warning')->placeholder('—'),
                TextColumn::make('cost_micros')->label('Custo')->formatStateUsing(fn (?int $state) => PanelFormat::cost($state)),
                TextColumn::make('applied_at')->label('Aplicada')->dateTime('d/m/Y H:i:s')->placeholder('pendente'),
            ])
            ->recordActions([
                Action::make('details')->label('Detalhes')->icon(Heroicon::OutlinedEye)->color('gray')
                    ->modalWidth('7xl')->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
                    ->modalContent(fn (MediaAnalysis $record) => view('filament.json-blocks', ['blocks' => self::blocks($record, reveal: in_array($record->id, $this->revealed, true))])),
                Action::make('reveal')->label('Revelar campos')->icon(Heroicon::OutlinedLockOpen)->color('gray')
                    ->visible(fn (MediaAnalysis $record) => PanelUser::get()->can_reveal_pii && $record->fields !== null && ! in_array($record->id, $this->revealed, true))
                    ->schema([Textarea::make('reason')->label('Motivo')->required()->maxLength(500)])
                    ->modalSubmitActionLabel('Revelar')
                    ->action(function (MediaAnalysis $record, array $data, AuditLogger $audit) {
                        $audit->log(AuditLogger::REVEAL_PII, $record, null, null, $data['reason']);
                        $this->revealed[] = $record->id;
                        Notification::make()->info()->title('Campos revelados: abra "Detalhes".')->send();
                    }),
            ]);
    }

    /** @return array<string, string> */
    private static function blocks(MediaAnalysis $analysis, bool $reveal): array
    {
        return [
            'Campos extraídos'.($reveal ? '' : ' (mascarados)') => PanelFormat::json($reveal ? $analysis->fields : PiiMasker::fields($analysis->fields ?? [])),
            'Validações' => PanelFormat::json($analysis->validations),
            'Qualidade' => PanelFormat::json($analysis->quality),
            'Sinais do modelo' => PanelFormat::json($analysis->signals),
            'Etapas do pipeline' => PanelFormat::json($analysis->stages),
        ];
    }
}
