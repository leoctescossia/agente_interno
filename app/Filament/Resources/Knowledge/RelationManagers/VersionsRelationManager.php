<?php

namespace App\Filament\Resources\Knowledge\RelationManagers;

use App\Domain\Knowledge\KnowledgeBase;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Panel\AuditLogger;
use App\Filament\Support\PanelUser;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use InvalidArgumentException;

/** Versões do documento: conteúdo, indexação, aprovar e aposentar. */
class VersionsRelationManager extends RelationManager
{
    protected static string $relationship = 'versions';

    protected static ?string $title = 'Versões';

    public function isReadOnly(): bool
    {
        return false;
    }

    private function document(): KnowledgeDocument
    {
        $owner = $this->getOwnerRecord();
        assert($owner instanceof KnowledgeDocument);

        return $owner;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('version', 'desc')
            ->poll(fn () => $this->document()->versions()->where('status', KnowledgeDocumentVersion::INDEXING)->exists() ? '3s' : null)
            ->columns([
                TextColumn::make('version')->label('Versão')->prefix('v'),
                TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                    KnowledgeDocumentVersion::APPROVED => 'success',
                    KnowledgeDocumentVersion::INDEXED => 'info',
                    KnowledgeDocumentVersion::INDEXING => 'warning',
                    KnowledgeDocumentVersion::FAILED => 'danger',
                    default => 'gray',
                }),
                TextColumn::make('chunk_count')->label('Trechos'),
                TextColumn::make('embedding_model')->label('Embeddings')->placeholder('—'),
                TextColumn::make('created_by')->label('Cadastrada por')->placeholder('—'),
                TextColumn::make('approved_by')->label('Aprovada por')->placeholder('—'),
                TextColumn::make('approved_at')->label('Aprovada em')->dateTime('d/m/Y H:i')->placeholder('—'),
                TextColumn::make('error')->label('Erro')->limit(50)->placeholder('—'),
            ])
            ->recordActions([
                Action::make('content')->label('Conteúdo')->icon(Heroicon::OutlinedDocumentText)->color('gray')
                    ->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
                    ->modalContent(fn (KnowledgeDocumentVersion $record) => view('filament.json-blocks', ['blocks' => ['v'.$record->version => $record->content]])),
                Action::make('approve')->label('Aprovar')->icon(Heroicon::OutlinedCheckBadge)->color('success')
                    ->visible(fn (KnowledgeDocumentVersion $record) => PanelUser::isAdmin() && $record->status === KnowledgeDocumentVersion::INDEXED)
                    ->requiresConfirmation()->modalDescription('A versão passa a ser consultada nas respostas; a aprovada anterior deste documento é aposentada.')
                    ->action(function (KnowledgeDocumentVersion $record, KnowledgeBase $base, AuditLogger $audit) {
                        try {
                            $base->approve($record, AuditLogger::actor());
                        } catch (InvalidArgumentException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();

                            return;
                        }
                        $audit->log(AuditLogger::KNOWLEDGE, $record, null, ['acao' => 'aprovar', 'versao' => $record->version]);
                        Notification::make()->success()->title("v{$record->version} aprovada.")->send();
                    }),
                Action::make('retire')->label('Aposentar')->icon(Heroicon::OutlinedArchiveBox)->color('danger')
                    ->visible(fn (KnowledgeDocumentVersion $record) => PanelUser::isAdmin() && $record->status === KnowledgeDocumentVersion::APPROVED)
                    ->requiresConfirmation()->modalDescription('A versão deixa de ser consultada.')
                    ->action(function (KnowledgeDocumentVersion $record, KnowledgeBase $base, AuditLogger $audit) {
                        $base->retire($record);
                        $audit->log(AuditLogger::KNOWLEDGE, $record, null, ['acao' => 'aposentar', 'versao' => $record->version]);
                        Notification::make()->success()->title("v{$record->version} aposentada.")->send();
                    }),
            ]);
    }
}
