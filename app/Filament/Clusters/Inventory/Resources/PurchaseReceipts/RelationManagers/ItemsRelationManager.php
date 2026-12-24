<?php

namespace App\Filament\Clusters\Inventory\Resources\PurchaseReceipts\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Quantidades e notas vinculadas';

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('product.name')->label('Produto'),
            TextColumn::make('quantity')->label('Recebido')->numeric(decimalPlaces: 3),
            TextColumn::make('operational_unit')->label('Unidade'),
            TextColumn::make('unit_price')->label('Custo unitário')->numeric(decimalPlaces: 4, locale: 'pt_BR')->prefix('R$ '),
            TextColumn::make('subtotal')->label('Subtotal')->state(fn ($record) => $record::subtotal($record->quantity, $record->unit_price))->money('BRL'),
            TextColumn::make('base_quantity')->label('Quantidade base')->numeric(decimalPlaces: 3),
            TextColumn::make('base_unit')->label('Unidade base'),
            TextColumn::make('remaining')->label('Pendente de vínculo (base)')->state(fn ($record) => $record->remainingQuantity())->numeric(decimalPlaces: 3),
            TextColumn::make('allocations.fiscalDocument.document_number')->label('Notas vinculadas')->listWithLineBreaks(),
            TextColumn::make('cost_difference')->label('Diferença de custo')->state(fn ($record) => $record->allocations()->sum('cost_difference'))->money('BRL'),
        ])->headerActions([])->recordActions([])->toolbarActions([]);
    }
}
