<?php

namespace App\Filament\Resources\Conversations\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Transferências para humano e retomadas. */
class HandoffsRelationManager extends RelationManager
{
    protected static string $relationship = 'handoffs';

    protected static ?string $title = 'Handoffs';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('started_at', 'desc')
            ->columns([
                TextColumn::make('started_at')->label('Início')->dateTime('d/m/Y H:i:s'),
                TextColumn::make('reason')->label('Motivo')->placeholder('—'),
                TextColumn::make('source')->label('Origem')->badge(),
                TextColumn::make('agent')->label('Atendente')->placeholder('—'),
                TextColumn::make('resumed_at')->label('Retomada')->dateTime('d/m/Y H:i:s')->placeholder('em atendimento'),
                TextColumn::make('resumed_source')->label('Retomada por')->placeholder('—'),
                TextColumn::make('resume_reason')->label('Motivo da retomada')->placeholder('—'),
            ]);
    }
}
