<?php

namespace App\Filament\Clusters\Financial\Resources\FiscalDocuments\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ReceiptAllocationsRelationManager extends RelationManager
{
    protected static string $relationship = 'receiptAllocations';

    protected static ?string $title = 'Ordens de compra conciliadas';

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('receiptItem.receipt.order_number')->label('Nº da ordem de compra'),
            TextColumn::make('fiscalDocumentItem.description')->label('Item da nota'),
            TextColumn::make('base_quantity')->label('Quantidade base')->numeric(decimalPlaces: 3),
            TextColumn::make('receiptItem.base_unit')->label('Unidade'),
            TextColumn::make('provisional_amount')->label('Custo recebido')->money('BRL'),
            TextColumn::make('fiscal_amount')->label('Custo fiscal')->money('BRL'),
            TextColumn::make('cost_difference')->label('Diferença')->money('BRL'),
            TextColumn::make('inventory_amount')->label('Ajuste no estoque')->money('BRL'),
            TextColumn::make('consumed_amount')->label('Parcela já consumida')->money('BRL'),
            TextColumn::make('processed_at')->label('Conciliado em')->dateTime('d/m/Y H:i')->placeholder('Aguardando confirmação'),
        ])->headerActions([])->recordActions([])->toolbarActions([]);
    }
}
