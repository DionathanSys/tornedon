<?php

namespace App\Filament\Clusters\Inventory\Resources\Products\Tables;

use App\Enum\Product\Unit;
use App\Enum\Requisition\Status;
use App\Filament\Filters\FiscalPendingFilter;
use App\Models\Product;
use App\Services\Product\ProductPricingService;
use App\Services\Product\ProductSalePriceService;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class ProductsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('stock'))
            ->columns([
                TextColumn::make('fiscalRevenueCategory.name')->label('Enquadramento fiscal')
                    ->placeholder('Padrão da empresa')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('ibs_cbs_classification_code')->label('cClassTrib específico')
                    ->placeholder('Regra fiscal')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('product_code')
                    ->label('Código')
                    ->searchable()
                    ->sortable()
                    ->placeholder('-')
                    ->icon(Heroicon::Hashtag),
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $searchTerm = "%{$search}%";

                        return $query->where(function (Builder $query) use ($searchTerm) {
                            $query
                                ->where('name', 'like', $searchTerm)
                                ->orWhere('barcode', 'like', $searchTerm)
                                ->orWhere('manufacturer_code', 'like', $searchTerm)
                                ->orWhereRaw('CAST(external_reference_codes AS CHAR) LIKE ?', [$searchTerm]);
                        });
                    })
                    ->sortable()
                    ->limit(50),
                TextColumn::make('category.name')
                    ->label('Categoria')
                    ->searchable()
                    ->sortable()
                    ->placeholder('-')
                    ->badge()
                    ->color('info')
                    ->toggleable(),
                TextColumn::make('unit')
                    ->label('Unidade')
                    ->badge()
                    ->sortable(),
                TextColumn::make('has_stock_control')
                    ->label('Controla Estoque?')
                    ->formatStateUsing(fn ($state) => $state ? 'Sim' : 'Não')
                    ->badge()
                    ->sortable(),
                ToggleColumn::make('is_invoiceable')
                    ->label('Permite Venda')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('stock.quantity_available')->label('Disponível')->numeric(decimalPlaces: 3)->sortable()->toggleable(),
                TextColumn::make('stock.average_cost')->label('Custo médio')->money('BRL', decimalPlaces: 4)->sortable()->toggleable(),
                TextColumn::make('stock.last_cost')->label('Último custo')->money('BRL', decimalPlaces: 4)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('inventory_investment')->label('Valor em estoque')->state(fn (Product $record): ?float => $record->stock ? (float) $record->stock->quantity_total * (float) $record->stock->average_cost : null)->money('BRL')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('management_price')->label('Preço de venda')->state(fn (Product $record) => self::price($record))->money('BRL')->placeholder('Livre / revisar regra')->toggleable(),
                TextColumn::make('management_contribution')->label('Contribuição estimada/un.')
                    ->state(function (Product $record): ?float {
                        $price = self::price($record);
                        if ($price === null || (float) $record->stock?->average_cost <= 0) {
                            return null;
                        }

                        return app(ProductPricingService::class)->analyze($price, (float) $record->stock->average_cost, app(ProductPricingService::class)->settings($record))['contribution'];
                    })->money('BRL')->placeholder('Sem base')->toggleable(),
                TextColumn::make('management_margin')->label('Margem estimada (%)')
                    ->state(function (Product $record): ?float {
                        $price = self::price($record);

                        return $price !== null && (float) $record->stock?->average_cost > 0
                            ? app(ProductPricingService::class)->analyze($price, (float) $record->stock->average_cost, app(ProductPricingService::class)->settings($record))['margin'] : null;
                    })->numeric(decimalPlaces: 2)->badge()->color(fn ($state, Product $record): string => $state < 0 ? 'danger' : ($record->pricing_method === 'margin' && $state + 0.02 < (float) $record->profit_margin ? 'warning' : 'success'))
                    ->placeholder('Sem base')->toggleable(),
                TextColumn::make('created_at')
                    ->label('Criado em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Atualizado em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                FiscalPendingFilter::make('product'),
                Filter::make('no_recent_sales')->label('Sem vendas nos últimos 90 dias')
                    ->query(fn (Builder $query) => $query->whereDoesntHave('requisitionItems', fn (Builder $items) => $items->whereHas('requisition', fn (Builder $sales) => $sales->where('sale_date', '>=', today()->subDays(90))->whereIn('status', [Status::CLOSED->value, Status::INVOICED->value])))),
                TernaryFilter::make('missing_cost')->label('Sem custo médio')->queries(
                    true: fn (Builder $query) => $query->whereDoesntHave('stock', fn (Builder $stock) => $stock->where('average_cost', '>', 0)),
                    false: fn (Builder $query) => $query->whereHas('stock', fn (Builder $stock) => $stock->where('average_cost', '>', 0)),
                    blank: fn (Builder $query) => $query,
                ),
                TernaryFilter::make('is_active')
                    ->label('Ativo')
                    ->boolean()
                    ->trueLabel('Apenas ativos')
                    ->falseLabel('Apenas inativos')
                    ->native(false)
                    ->default(true),
                SelectFilter::make('category_id')
                    ->label('Categoria')
                    ->relationship(
                        name: 'category',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query
                            ->where('company_id', Filament::getTenant()->id)
                            ->orderBy('name')
                    )
                    ->searchable()
                    ->preload()
                    ->multiple()
                    ->native(false),
                SelectFilter::make('unit')
                    ->label('Unidade')
                    ->options(Unit::toSelectArray())
                    ->multiple()
                    ->native(false),
                SelectFilter::make('has_stock_control')
                    ->label('Controla estoque?')
                    ->options([
                        1 => 'Sim',
                        0 => 'Não',
                    ])
                    ->multiple()
                    ->native(false),
                SelectFilter::make('is_custom_manufacturing')
                    ->label('Fabricação própria?')
                    ->options([
                        1 => 'Sim',
                        0 => 'Não',
                    ])
                    ->multiple()
                    ->native(false),
                TrashedFilter::make(),
                TernaryFilter::make('fiscal_revenue_category_id')->label('Enquadramento específico')->nullable()
                    ->trueLabel('Com exceção')->falseLabel('Usa padrão da empresa'),
            ])
            ->recordActions([
                EditAction::make()
                    ->iconButton(),
            ])
            ->toolbarActions([
                \App\Filament\Support\Actions\AssignFiscalRevenueCategoryAction::make('product'),
                CreateAction::make()
                    ->label('Produto')
                    ->icon(Heroicon::Plus)
                    ->size(Size::Small),
            ])
            ->defaultSort('created_at', 'desc');
    }

    private static function price(Product $product): ?float
    {
        try {
            return app(ProductSalePriceService::class)->resolve($product, $product->stock);
        } catch (ValidationException) {
            return null;
        }
    }
}
