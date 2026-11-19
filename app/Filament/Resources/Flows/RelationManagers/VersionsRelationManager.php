<?php

namespace App\Filament\Resources\Flows\RelationManagers;

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Flow\Exceptions\FlowCompilationFailed;
use App\Domain\Flow\FlowPublisher;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\LineDiff;
use App\Filament\Support\PanelUser;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Versões do fluxo: YAML, diff com a publicada, publicar e rollback (publicar uma versão anterior). */
class VersionsRelationManager extends RelationManager
{
    protected static string $relationship = 'versions';

    protected static ?string $title = 'Versões';

    public function isReadOnly(): bool
    {
        return false;
    }

    private function definition(): FlowDefinition
    {
        $owner = $this->getOwnerRecord();
        assert($owner instanceof FlowDefinition);

        return $owner;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('number', 'desc')
            ->columns([
                TextColumn::make('number')->label('Versão')->prefix('v'),
                TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                    FlowVersion::STATUS_PUBLISHED => 'success',
                    FlowVersion::STATUS_DRAFT => 'warning',
                    default => 'gray',
                }),
                TextColumn::make('conversas')->label('Conversas')->state(fn (FlowVersion $r) => Conversation::query()->where('flow_version_id', $r->id)->count()),
                TextColumn::make('created_at')->label('Criada')->dateTime('d/m/Y H:i'),
                TextColumn::make('published_at')->label('Publicada em')->dateTime('d/m/Y H:i')->placeholder('—'),
                TextColumn::make('published_by')->label('Por')->placeholder('—'),
                TextColumn::make('checksum')->limit(10)->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('yaml')->label('YAML')->icon(Heroicon::OutlinedDocumentText)->color('gray')
                    ->modalWidth('7xl')->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
                    ->modalContent(fn (FlowVersion $record) => view('filament.json-blocks', ['blocks' => [$record->label() => $record->source_yaml]])),
                Action::make('diff')->label('Diff')->icon(Heroicon::OutlinedArrowsRightLeft)->color('gray')
                    ->visible(fn (FlowVersion $record) => $this->definition()->published_version_id !== null && $record->id !== $this->definition()->published_version_id)
                    ->modalHeading(fn (FlowVersion $record) => 'Publicada → v'.$record->number)
                    ->modalWidth('7xl')->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
                    ->modalContent(fn (FlowVersion $record) => view('filament.diff', [
                        'diff' => LineDiff::unified((string) $this->definition()->publishedVersion?->source_yaml, $record->source_yaml),
                    ])),
                Action::make('publish')
                    ->label(fn (FlowVersion $record) => $this->isRollback($record) ? 'Rollback' : 'Publicar')
                    ->icon(fn (FlowVersion $record) => $this->isRollback($record) ? Heroicon::OutlinedArrowUturnLeft : Heroicon::OutlinedRocketLaunch)
                    ->color(fn (FlowVersion $record) => $this->isRollback($record) ? 'warning' : 'success')
                    ->visible(fn (FlowVersion $record) => PanelUser::isAdmin() && $record->status !== FlowVersion::STATUS_PUBLISHED)
                    ->requiresConfirmation()
                    ->modalDescription('Conversas NOVAS passam a usar esta versão. As em andamento continuam na versão em que começaram (use "Migrar conversas").')
                    ->schema([Textarea::make('reason')->label('Motivo')->required()->maxLength(200)])
                    ->action(function (FlowVersion $record, array $data, FlowPublisher $publisher, AuditLogger $audit) {
                        $previous = $this->definition()->publishedVersion?->label();
                        try {
                            $publisher->publish($record, AuditLogger::actor());
                        } catch (FlowCompilationFailed $e) {
                            Notification::make()->danger()->title('Publicação recusada')->body(implode("\n", array_slice($e->errors, 0, 10)))->send();

                            return;
                        }
                        $audit->log(AuditLogger::PUBLISH_FLOW, $record, ['published' => $previous], ['published' => $record->label()], $data['reason']);
                        $this->getOwnerRecord()->refresh();
                        Notification::make()->success()->title("{$record->label()} publicada.")->send();
                    }),
            ]);
    }

    private function isRollback(FlowVersion $record): bool
    {
        $published = $this->definition()->publishedVersion;

        return $published !== null && $record->number < $published->number;
    }
}
