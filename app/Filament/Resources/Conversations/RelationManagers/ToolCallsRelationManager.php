<?php

namespace App\Filament\Resources\Conversations\RelationManagers;

use App\Domain\Knowledge\Tools\ToolCall;
use App\Domain\Panel\PanelFormat;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Chamadas de ferramentas (busca na base de conhecimento etc.). */
class ToolCallsRelationManager extends RelationManager
{
    protected static string $relationship = 'toolCalls';

    protected static ?string $title = 'Ferramentas';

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
                TextColumn::make('tool')->label('Ferramenta')->badge(),
                TextColumn::make('status')->badge(),
                IconColumn::make('cache_hit')->label('Cache')->boolean(),
                TextColumn::make('latency_ms')->label('Latência')->suffix(' ms')->numeric(),
                TextColumn::make('error')->label('Erro')->limit(60)->placeholder('—'),
            ])
            ->recordActions([
                Action::make('details')->label('Entrada e saída')->icon(Heroicon::OutlinedEye)->color('gray')
                    ->modalWidth('7xl')->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
                    ->modalContent(fn (ToolCall $record) => view('filament.json-blocks', ['blocks' => [
                        'Entrada' => PanelFormat::json($record->input),
                        'Saída' => PanelFormat::json($record->output),
                    ]])),
            ]);
    }
}
