<?php

namespace App\Filament\Clusters\Financial\Resources\FiscalDocuments\RelationManagers;

use App\Filament\Clusters\Financial\Resources\FiscalDocuments\RelationManagers\Actions\CreateItemAction;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\RelationManagers\Actions\CreateNfseItemAction;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\RelationManagers\Actions\DeleteItemAction;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\RelationManagers\Actions\EditItemAction;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\RelationManagers\Actions\EditNfseItemAction;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\RelationManagers\Actions\ManageRemittanceAssetAction;
use App\Models\FiscalDocumentItem;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    private function canCreateItem(): bool
    {
        return $this->getOwnerRecord()->canEditItems();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }

    public function table(Table $table): Table
    {
        $isNfse = $this->getOwnerRecord()->isNfse();

        return $table
            ->recordUrl(null)
            ->modifyQueryUsing(fn ($query) => $query->with('fiscalDocument'))
            ->recordTitleAttribute('description')
            ->heading($isNfse ? 'Serviços da NFS-e' : 'Itens da Nota de Entrada')
            ->columns([
                TextColumn::make('item_number')
                    ->label('Nº')
                    ->sortable(),

                // NF-e columns
                TextColumn::make('product.name')
                    ->label('Produto')
                    ->searchable()
                    ->limit(40)
                    ->visible(! $isNfse),

                TextColumn::make('ncm_code')
                    ->label('NCM')
                    ->searchable()
                    ->visible(! $isNfse)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('cfop_code')
                    ->label('CFOP')
                    ->searchable()
                    ->visible(! $isNfse)
                    ->toggleable(isToggledHiddenByDefault: true),

                // NFS-e columns
                TextColumn::make('service.name')
                    ->label('Serviço')
                    ->searchable()
                    ->limit(40)
                    ->visible($isNfse)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('service_code')
                    ->label('Cód. Serviço')
                    ->visible($isNfse),

                // Common columns
                TextColumn::make('description')
                    ->label('Descrição')
                    ->description(fn (FiscalDocumentItem $item) => Str::upper($item->additional_information))
                    ->searchable()
                    ->limit(40)
                    ->toggleable(isToggledHiddenByDefault: ! $isNfse),

                IconColumn::make('has_remittance_asset')
                    ->label('Pronto OS')
                    ->boolean()
                    ->state(fn (FiscalDocumentItem $record): bool => $record->remittanceAsset !== null)
                    ->visible(! $isNfse),

                TextColumn::make('remittanceAsset.equipment.name')
                    ->label('Equipamento')
                    ->visible(! $isNfse)
                    ->searchable()
                    ->limit(30),

                TextColumn::make('remittanceAsset.serial_number')
                    ->label('Serie recebida')
                    ->visible(! $isNfse)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('unit_of_measure')
                    ->label('Un.')
                    ->visible(! $isNfse),

                TextColumn::make('quantity')
                    ->label('Qtde.')
                    ->numeric(4, ',', '.')
                    ->sortable()
                    ->summarize(Sum::make('quantity')->label('TT Qtde.')),

                TextColumn::make('unit_price')
                    ->label('Vlr. Unitário')
                    ->money('BRL')
                    ->sortable(),

                TextColumn::make('total_price')
                    ->label('Total')
                    ->money('BRL')
                    ->sortable()
                    ->summarize(Sum::make('total_price')->label('TT Total')->money('BRL', 100)),

                // NFS-e ISS columns
                TextColumn::make('iss_rate')
                    ->label('ISS %')
                    ->numeric(2, ',', '.')
                    ->suffix('%')
                    ->visible($isNfse),

                TextColumn::make('iss_amount')
                    ->label('ISS Valor')
                    ->money('BRL')
                    ->visible($isNfse),

                IconColumn::make('iss_withheld')
                    ->label('ISS Retido')
                    ->boolean()
                    ->visible($isNfse),

                // NF-e toggleable columns
                TextColumn::make('discount_amount')
                    ->label('Desconto')
                    ->money('BRL')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(! $isNfse)
                    ->summarize(Sum::make('discount_amount')->label('TT Desconto')->money('BRL', 100)),

                TextColumn::make('freight_amount')
                    ->label('Frete')
                    ->money('BRL')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(! $isNfse),

                TextColumn::make('insurance_amount')
                    ->label('Seguro')
                    ->money('BRL')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(! $isNfse),

                TextColumn::make('other_expenses_amount')
                    ->label('Outras Desp.')
                    ->money('BRL')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(! $isNfse),

                TextColumn::make('created_at')
                    ->label('Criado Em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([])
            ->headerActions([])
            ->recordActions([
                // NF-e actions
                EditItemAction::make()
                    ->iconButton()
                // ->visible(fn(FiscalDocumentItem $record): bool => ! $isNfse && $record->canEdit())
                ,
                ManageRemittanceAssetAction::make()
                    ->iconButton()
                    ->visible(fn (FiscalDocumentItem $record): bool => ! $isNfse),
                DeleteItemAction::make()
                    ->iconButton()
                    ->visible(fn (FiscalDocumentItem $record): bool => ! $isNfse && $record->canDelete()),

                // NFS-e actions
                EditNfseItemAction::make()
                    ->iconButton()
                    ->visible(fn (FiscalDocumentItem $record): bool => $isNfse && $record->canEdit()),
                DeleteItemAction::make('deleteNfseItem')
                    ->iconButton()
                    ->visible(fn (FiscalDocumentItem $record): bool => $isNfse && $record->canDelete()),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ])->visible(fn () => $this->canCreateItem()),
                // NF-e create
                CreateItemAction::make()
                    ->visible(fn (): bool => ! $isNfse && $this->canCreateItem()),
                // NFS-e create
                CreateNfseItemAction::make()
                    ->visible(fn (): bool => $isNfse && $this->canCreateItem()),
            ])
            ->emptyStateDescription(
                $isNfse
                    ? 'Adicione serviços à NFS-e para que sejam exibidos aqui.'
                    : 'Adicione itens à nota de entrada para que sejam exibidos aqui.'
            );
    }
}
