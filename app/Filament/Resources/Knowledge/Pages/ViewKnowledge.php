<?php

namespace App\Filament\Resources\Knowledge\Pages;

use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Filament\Resources\Knowledge\KnowledgeResource;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/** @property KnowledgeDocument $record */
class ViewKnowledge extends ViewRecord
{
    protected static string $resource = KnowledgeResource::class;

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->schema([
                TextEntry::make('title')->label('Título'),
                TextEntry::make('category')->label('Categoria')->badge(),
                TextEntry::make('status')->badge(),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [KnowledgeResource::versionAction('newVersion', 'Nova versão', $this->record)];
    }
}
