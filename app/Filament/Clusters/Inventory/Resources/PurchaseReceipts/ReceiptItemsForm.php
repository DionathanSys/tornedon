<?php

namespace App\Filament\Clusters\Inventory\Resources\PurchaseReceipts;

use App\Enum\Product\OriginSalePrice;
use App\Enum\Product\Unit;
use App\Filament\Components\NcmCodeInput;
use App\Models\Category;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Services\Access\UserAccessService;
use App\Services\Product\ProductService;
use App\Services\Product\ProductUnitConversionService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceiptItemsForm
{
    public static function section(): Section
    {
        return Section::make('Itens da ordem de compra')->icon('heroicon-o-cube')->columnSpanFull()->compact()
            ->visible(fn (?PurchaseReceipt $record) => ! $record || $record->status === 'draft')
            ->schema([
                Repeater::make('items')->hiddenLabel()->minItems(1)->defaultItems(1)->reorderable(false)
                    ->addActionLabel('Adicionar item')->addAction(fn (Action $action) => $action->icon('heroicon-m-plus')->outlined())
                    ->deleteAction(fn (Action $action) => $action->tooltip('Remover item'))
                    ->columns(['md' => 6, 'xl' => 12])->schema([
                        self::productSelect()->columnSpan(['md' => 4, 'xl' => 4]),
                        Select::make('operational_unit')->label('Unidade')->native(false)->required()->live()->columnSpan(['md' => 2])
                            ->options(function (Get $get): array {
                                $product = self::product($get('product_id'));
                                $units = $product ? app(ProductUnitConversionService::class)->getAvailableUnits($product) : [];

                                return array_combine($units, $units);
                            }),
                        TextInput::make('quantity')->label('Quantidade')->numeric()->minValue(0.001)->step(0.001)->required()
                            ->columnSpan(['md' => 2])->live(onBlur: true)->helperText(fn (Get $get) => self::conversion($get)),
                        TextInput::make('unit_price')->label('Custo unitário')->prefix('R$')->numeric()->minValue(0)->step(0.0001)
                            ->columnSpan(['md' => 2])->required()->live(onBlur: true),
                        TextEntry::make('subtotal')->label('Subtotal')->columnSpan(['md' => 2])->money('BRL', locale: 'pt_BR')
                            ->state(fn (Get $get) => PurchaseReceiptItem::subtotal($get('quantity'), $get('unit_price'))),
                    ]),
            ]);
    }

    public static function summary(): Section
    {
        return Section::make('Resumo da ordem de compra')->compact()->columnSpanFull()->columns(['md' => 4])->schema([
            TextEntry::make('item_count')->label('Itens')->state(fn (Get $get) => collect($get('items'))->whereNotNull('product_id')->count()),
            TextEntry::make('receipt_total')->label('Valor da ordem')->money('BRL', locale: 'pt_BR')->color('primary')->size('lg')
                ->state(fn (Get $get) => collect($get('items'))->sum(fn ($row) => PurchaseReceiptItem::subtotal($row['quantity'] ?? null, $row['unit_price'] ?? null))),
            TextEntry::make('next_step')->label('Próxima etapa')->columnSpan(['md' => 2])->state(fn (?PurchaseReceipt $record) => match ($record?->status) {
                'pending', 'partial' => 'Estoque liberado. Em Notas de Entrada, abra a NF e escolha Vincular ordens de compra.',
                'linked' => 'Confira as notas vinculadas abaixo.',
                'canceled' => 'Cancelada: '.$record->cancellation_reason,
                default => 'Salve o rascunho e confirme para liberar o estoque. A conta a pagar será gerada na etapa da nota fiscal.',
            }),
        ]);
    }

    private static function product(mixed $id): ?Product
    {
        return is_numeric($id) ? Product::where('company_id', Filament::getTenant()->id)->find($id) : null;
    }

    private static function conversion(Get $get): ?string
    {
        $unit = $get('operational_unit');
        $product = self::product($get('product_id'));
        $service = app(ProductUnitConversionService::class);
        if (! $product || ! $unit || $unit === $product->unit->value || ! $service->isAllowedUnit($product, $unit)) {
            return null;
        }
        $result = $service->convertToBase($product, $unit, (float) $get('quantity'));

        return $result->displayRule.' · Entrada: '.number_format($result->baseQuantity, 3, ',', '.').' '.$result->baseUnit;
    }

    private static function productSelect(): Select
    {
        return Select::make('product_id')->label('Produto')->placeholder('Buscar por nome ou código')->searchable()->native(false)->required()->live()
            ->getSearchResultsUsing(fn (string $search) => Product::where('company_id', Filament::getTenant()->id)
                ->where('has_stock_control', true)->where('is_active', true)
                ->where(fn ($query) => $query->where('name', 'like', "%{$search}%")->orWhere('product_code', 'like', "%{$search}%")->orWhere('manufacturer_code', 'like', "%{$search}%"))
                ->orderBy('name')->limit(50)->get()->mapWithKeys(fn (Product $product) => [$product->id => self::label($product)])->all())
            ->getOptionLabelUsing(fn ($value) => self::label(self::product($value)))
            ->afterStateUpdated(fn ($state, Set $set) => $set('operational_unit', self::product($state)?->unit?->value))
            ->createOptionAction(fn (Action $action) => $action->link()->label('Novo produto')->color('primary')->modalHeading('Novo produto de estoque')
                ->modalSubmitActionLabel('Criar e selecionar')->visible(fn () => self::canCreate()))
            ->createOptionForm(fn (Schema $schema) => $schema->columns(2)->components([
                TextInput::make('name')->label('Nome do produto')->required()->maxLength(255)->columnSpanFull(),
                TextInput::make('product_code')->label('Código interno')->placeholder('Gerado automaticamente')->maxLength(50),
                Select::make('unit')->label('Unidade base')->options(Unit::toSelectArray())->default(Unit::UN->value)->searchable()->required(),
                Select::make('category_id')->label('Categoria')->searchable()->options(fn () => Category::where('company_id', Filament::getTenant()->id)->where('is_active', true)->orderBy('name')->pluck('name', 'id')),
                TextInput::make('manufacturer_code')->label('Código do fornecedor')->maxLength(100),
                NcmCodeInput::make()->label('NCM (opcional)')->stripCharacters('.')->regex('/^(?!00000000)[0-9]{8}$/D')
                    ->helperText('Se ficar em branco, o NCM poderá ser preenchido ao vincular o produto ao XML no DF-e.')->columnSpanFull(),
            ]))->createOptionUsing(fn (array $data) => self::createProduct($data));
    }

    private static function label(?Product $product): ?string
    {
        return $product ? "[{$product->product_code}] {$product->name}" : null;
    }

    private static function canCreate(): bool
    {
        return app(UserAccessService::class)->allows(Filament::auth()->user(), Filament::getTenant(), 'products.create');
    }

    private static function createProduct(array $data): int
    {
        abort_unless(self::canCreate(), 403);
        $companyId = Filament::getTenant()->id;
        if (filled($data['category_id'] ?? null)) {
            Category::where('company_id', $companyId)->where('is_active', true)->findOrFail($data['category_id']);
        }

        return DB::transaction(function () use ($data, $companyId): int {
            $service = app(ProductService::class);
            $product = $service->create([
                'company_id' => $companyId, 'name' => $data['name'], 'unit' => $data['unit'],
                'product_code' => $data['product_code'] ?? null, 'category_id' => $data['category_id'] ?? null,
                'manufacturer_code' => $data['manufacturer_code'] ?? null, 'origin_sale_price' => OriginSalePrice::FREE->value,
                'is_active' => true, 'has_stock_control' => true, 'tax' => ['ncm_code' => $data['ncm_code'] ?? null],
            ], Filament::auth()->id());
            if (! $product || ! $product->stock || ! $product->tax) {
                throw ValidationException::withMessages($service->getErrors() ?: ['name' => 'Não foi possível criar o produto com estoque e cadastro fiscal. Confira as permissões.']);
            }

            return $product->id;
        });
    }
}
