<?php

namespace App\Filament\Clusters\Inventory\Resources\Products;

use App\Filament\Clusters\Inventory\InventoryCluster;
use App\Filament\Clusters\Inventory\Resources\Products\Pages\CreateProduct;
use App\Filament\Clusters\Inventory\Resources\Products\Pages\EditProduct;
use App\Filament\Clusters\Inventory\Resources\Products\Pages\ListProducts;
use App\Filament\Clusters\Inventory\Resources\Products\Resources\ProductTaxes\Pages\ManageProductTax;
use App\Filament\Clusters\Inventory\Resources\Products\Schemas\ProductForm;
use App\Filament\Clusters\Inventory\Resources\Products\Tables\ProductsTable;
use App\Models\Product;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::Cube;

    // protected static ?string $cluster = InventoryCluster::class;

    protected static string|UnitEnum|null $navigationGroup = 'Estoque';

    protected static ?string $modelLabel = 'Produto';

    protected static ?string $pluralModelLabel = 'Produtos';

    protected static ?int $navigationSort = 1;

    public static function getGloballySearchableAttributes(): array
    {
        return ['product_code', 'name', 'description'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ['Código' => $record->product_code];
    }

    public static function form(Schema $schema): Schema
    {
        return ProductForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProductsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'edit' => EditProduct::route('/{record}/edit'),
            'tax' => ManageProductTax::route('/{record}/tax'),
        ];
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\StockMovementsRelationManager::class,
            RelationManagers\ReservationsRelationManager::class,
            RelationManagers\InventoryHistoryRelationManager::class,
        ];
    }
}
