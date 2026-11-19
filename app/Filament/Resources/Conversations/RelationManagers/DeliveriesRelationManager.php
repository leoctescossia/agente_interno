<?php

namespace App\Filament\Resources\Conversations\RelationManagers;

use App\Filament\Resources\Deliveries\DeliveryResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;

/** Entregas (outbox) da conversa; mesma tabela da tela de Entregas, com reentrega. */
class DeliveriesRelationManager extends RelationManager
{
    protected static string $relationship = 'deliveries';

    protected static ?string $title = 'Entregas';

    public function isReadOnly(): bool
    {
        return false; // a reentrega é uma ação de linha
    }

    public function table(Table $table): Table
    {
        return DeliveryResource::table($table)->defaultSort('delivery_seq', 'desc');
    }
}
