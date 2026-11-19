<?php

namespace App\Filament\Resources\Knowledge;

use App\Domain\Knowledge\KnowledgeBase;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Panel\AuditLogger;
use App\Filament\Resources\Knowledge\Pages\ListKnowledge;
use App\Filament\Resources\Knowledge\Pages\ViewKnowledge;
use App\Filament\Resources\Knowledge\RelationManagers\VersionsRelationManager;
use App\Filament\Support\PanelUser;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use UnitEnum;

/** Base de conhecimento (§10): cadastro, versão (indexa), aprovação e aposentadoria. */
class KnowledgeResource extends Resource
{
    protected static ?string $model = KnowledgeDocument::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Configuração';

    protected static ?string $modelLabel = 'documento';

    protected static ?string $pluralModelLabel = 'base de conhecimento';

    protected static ?string $navigationLabel = 'Conhecimento';

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?int $navigationSort = 4;

    public static function canCreate(): bool
    {
        return false; // ação "Novo documento" (passa pelo KnowledgeBase)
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
            ->modifyQueryUsing(fn ($query) => $query->withCount('versions'))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('title')->label('Título')->searchable(),
                TextColumn::make('category')->label('Categoria')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('versions_count')->label('Versões'),
                TextColumn::make('updated_at')->label('Atualizado')->since(),
            ])
            ->filters([
                SelectFilter::make('category')->label('Categoria')
                    ->options(fn () => KnowledgeDocument::query()->distinct()->orderBy('category')->pluck('category', 'category')->all()),
            ])
            ->recordActions([ViewAction::make()]);
    }

    /** Novo documento ou nova versão de um existente. */
    public static function versionAction(string $name, string $label, ?KnowledgeDocument $document = null): Action
    {
        return Action::make($name)->label($label)->icon(Heroicon::OutlinedDocumentPlus)
            ->visible(fn () => PanelUser::isAdmin())
            ->modalWidth('5xl')
            ->modalDescription('O texto é dividido em trechos e indexado (embeddings). Só passa a ser consultado depois de aprovado.')
            ->fillForm(fn () => $document === null ? [] : [
                'title' => $document->title,
                'category' => $document->category,
                'content' => $document->versions()->orderByDesc('version')->value('content'),
            ])
            ->schema([
                TextInput::make('title')->label('Título')->required()->maxLength(200),
                TextInput::make('category')->label('Categoria')->required()->maxLength(60)
                    ->regex('/^[a-z0-9_]+(:[a-z0-9_]+)?$/')->helperText('Ex.: faq, playbook:objecoes'),
                Textarea::make('content')->label('Conteúdo (Markdown)')->required()->rows(20)
                    ->maxLength((int) config('ane.knowledge.max_document_chars')),
            ])
            ->action(function (array $data, KnowledgeBase $base, AuditLogger $audit) use ($document) {
                try {
                    $version = $base->addVersion($data['title'], $data['category'], $data['content'], AuditLogger::actor(), $document);
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }
                $audit->log(AuditLogger::KNOWLEDGE, $version, null, ['acao' => 'nova_versao', 'documento' => $data['title'], 'versao' => $version->version]);
                Notification::make()->success()->title("Versão {$version->version} cadastrada ({$version->status}).")->body('Aprove depois que a indexação terminar.')->send();
            });
    }

    public static function getRelations(): array
    {
        return [VersionsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListKnowledge::route('/'),
            'view' => ViewKnowledge::route('/{record}'),
        ];
    }
}
