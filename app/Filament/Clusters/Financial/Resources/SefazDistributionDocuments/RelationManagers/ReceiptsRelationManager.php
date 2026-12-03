<?php

namespace App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ReceiptsRelationManager extends RelationManager
{
    protected static string $relationship = 'receipts';

    protected static ?string $title = 'Histórico de NSUs e recebimentos';

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('nsu')->label('NSU')->placeholder('Upload')->searchable(),
            TextColumn::make('schema')->label('Schema'),
            TextColumn::make('status')->label('Resultado'),
            TextColumn::make('xml_hash')->label('SHA-256')->limit(20)->copyable(),
            TextColumn::make('created_at')->label('Recebido em')->dateTime('d/m/Y H:i:s'),
        ])->defaultSort('id', 'desc');
    }
}
