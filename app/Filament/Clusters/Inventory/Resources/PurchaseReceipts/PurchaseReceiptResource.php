<?php

namespace App\Filament\Clusters\Inventory\Resources\PurchaseReceipts;

use App\Filament\RelationManagers\AttachmentsRelationManager;
use App\Models\CompanyPartner;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Services\Product\ProductUnitConversionService;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class PurchaseReceiptResource extends Resource
{
    protected static ?string $model = PurchaseReceipt::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static string|UnitEnum|null $navigationGroup = 'Estoque';

    protected static ?string $modelLabel = 'Recebimento de compra';

    protected static ?string $pluralModelLabel = 'Recebimentos de compras';

    protected static ?int $navigationSort = 5;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('company_id', Filament::getTenant()->id);
    }

    public static function supplierOptions(): array
    {
        return CompanyPartner::where('company_id', Filament::getTenant()->id)->where('is_active', true)
            ->with('partner')->get()->filter(fn ($link) => in_array('supplier', $link->type ?? [], true))
            ->mapWithKeys(fn ($link) => [$link->partner_id => $link->partner?->name])->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Recebimento por ordem de compra')
                ->description('Salve o rascunho e confirme o recebimento para liberar o estoque. A conta a pagar será gerada somente na etapa da nota fiscal.')
                ->disabled(fn (?PurchaseReceipt $record) => $record && $record->status !== 'draft')
                ->columns(3)->columnSpanFull()->schema([
                    Select::make('supplier_id')->label('Fornecedor')->options(fn () => self::supplierOptions())->searchable()->native(false)->required(),
                    TextInput::make('order_number')->label('Número da ordem de compra')->required()->maxLength(100),
                    DatePicker::make('received_at')->label('Data do recebimento')->default(today())->required(),
                    Textarea::make('notes')->label('Observações')->maxLength(5000)->columnSpanFull(),
                    Repeater::make('items')->label('Produtos recebidos')->minItems(1)->defaultItems(1)->columns(4)->columnSpanFull()->schema([
                        Select::make('product_id')->label('Produto')->options(fn () => Product::where('company_id', Filament::getTenant()->id)
                            ->where('has_stock_control', true)->where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                            ->searchable()->native(false)->required()->live()
                            ->afterStateUpdated(function ($state, Set $set): void {
                                $product = Product::where('company_id', Filament::getTenant()->id)->find($state);
                                $set('operational_unit', $product?->unit?->value);
                            }),
                        Select::make('operational_unit')->label('Unidade')->native(false)->required()
                            ->options(function (Get $get): array {
                                $product = Product::where('company_id', Filament::getTenant()->id)->find($get('product_id'));
                                $units = $product ? app(ProductUnitConversionService::class)->getAvailableUnits($product) : [];

                                return array_combine($units, $units);
                            }),
                        TextInput::make('quantity')->label('Quantidade recebida')->numeric()->minValue(0.001)->step(0.001)->required(),
                        TextInput::make('unit_price')->label('Custo unitário (R$)')->numeric()->minValue(0)->step(0.0001)->required(),
                    ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('received_at', 'desc')->columns([
            TextColumn::make('order_number')->label('Ordem de compra')->searchable()->sortable(),
            TextColumn::make('supplier.name')->label('Fornecedor')->searchable()->sortable(),
            TextColumn::make('received_at')->label('Recebido em')->date('d/m/Y')->sortable(),
            TextColumn::make('status')->label('Situação')->badge()->formatStateUsing(fn ($state) => PurchaseReceipt::STATUSES[$state] ?? $state),
            TextColumn::make('confirmed_at')->label('Confirmado em')->dateTime('d/m/Y H:i')->toggleable(),
        ])->filters([
            SelectFilter::make('status')->label('Situação')->options(PurchaseReceipt::STATUSES),
            SelectFilter::make('supplier_id')->label('Fornecedor')->options(fn () => self::supplierOptions())->searchable(),
            Filter::make('period')->label('Período')->schema([
                DatePicker::make('from')->label('De'), DatePicker::make('until')->label('Até'),
            ])->query(fn (Builder $query, array $data) => $query
                ->when($data['from'] ?? null, fn ($query, $date) => $query->whereDate('received_at', '>=', $date))
                ->when($data['until'] ?? null, fn ($query, $date) => $query->whereDate('received_at', '<=', $date))),
        ])->recordActions([EditAction::make()->label('Abrir')]);
    }

    public static function getRelations(): array
    {
        return [RelationManagers\ItemsRelationManager::class, AttachmentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPurchaseReceipts::route('/'),
            'create' => Pages\CreatePurchaseReceipt::route('/create'),
            'edit' => Pages\EditPurchaseReceipt::route('/{record}/edit'),
        ];
    }
}
