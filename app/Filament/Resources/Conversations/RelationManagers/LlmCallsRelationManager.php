<?php

namespace App\Filament\Resources\Conversations\RelationManagers;

use App\Domain\Panel\PanelFormat;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Chamadas ao modelo: slot, modelo, tokens (inclusive cache), custo, latência e versões de prompt. */
class LlmCallsRelationManager extends RelationManager
{
    protected static string $relationship = 'llmCalls';

    protected static ?string $title = 'Chamadas ao modelo';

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
                TextColumn::make('slot')->badge(),
                TextColumn::make('purpose')->label('Finalidade'),
                TextColumn::make('model')->label('Modelo'),
                TextColumn::make('input_tokens')->label('Entrada')->numeric(),
                TextColumn::make('cached_tokens')->label('Cache')->numeric(),
                TextColumn::make('output_tokens')->label('Saída')->numeric(),
                TextColumn::make('cost_micros')->label('Custo')->formatStateUsing(fn (?int $state) => PanelFormat::cost($state))->placeholder('sem preço'),
                TextColumn::make('latency_ms')->label('Latência')->suffix(' ms')->numeric(),
                TextColumn::make('status')->badge()->color(fn (string $state) => $state === 'ok' ? 'success' : 'danger'),
                TextColumn::make('prompt_versions')->label('Prompts')->badge()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('error')->label('Erro')->limit(60)->tooltip(fn ($state) => $state)->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('slot')->options(array_combine($s = ['interpreter', 'responder', 'media', 'knowledge'], $s)),
            ]);
    }
}
