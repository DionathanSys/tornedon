<?php

namespace App\Filament\Pages;

use App\Enum\Requisition\Status;
use App\Filament\Clusters\Inventory\Resources\Products\ProductResource;
use App\Filament\Concerns\AuthorizesCompanyPermission;
use App\Models\Category;
use App\Models\Product;
use App\Models\RequisitionItem;
use App\Models\StockMovement;
use App\Services\Access\UserAccessService;
use App\Services\Product\ProductPricingService;
use App\Services\Product\ProductSalePriceService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use UnitEnum;

class ProductManagement extends Page implements HasTable
{
    use AuthorizesCompanyPermission;
    use InteractsWithTable;

    protected static ?string $title = 'Gestão de produtos';

    protected static ?string $slug = 'gestao-produtos';

    protected static string|UnitEnum|null $navigationGroup = 'Estoque';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.product-management';

    #[Locked]
    public ?int $selectedProductId = null;

    public string $salesPeriod = '90';

    public string $simulationMethod = 'markup';

    public string $simulationPercent = '0';

    public string $simulationPrice = '';

    protected static function rolePageAllowed(): bool
    {
        $user = Filament::auth()->user();
        $company = Filament::getTenant();

        return $user && $company && app(UserAccessService::class)->allows($user, $company, 'products.view', Filament::getCurrentPanel()?->getId());
    }

    private function productsQuery(): Builder
    {
        return Product::query()->where('company_id', Filament::getTenant()?->id)
            ->with([
                'stock' => fn ($query) => $query->where('company_id', Filament::getTenant()?->id),
                'category' => fn ($query) => $query->where('company_id', Filament::getTenant()?->id),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table->query(fn () => $this->productsQuery())
            ->heading('Catálogo de produtos')->description('Selecione uma linha para consultar o produto no painel lateral.')
            ->columns([
                TextColumn::make('product_code')->label('Código')->searchable()->sortable(),
                TextColumn::make('name')->label('Produto')->searchable(['name', 'barcode', 'manufacturer_code'])->sortable()
                    ->description(fn (Product $record): ?string => $record->category?->name)->wrap(),
                TextColumn::make('stock.quantity_available')->label('Disponível')
                    ->formatStateUsing(fn ($state, Product $record): string => $record->has_stock_control ? $this->decimal((float) $state, 3).' '.$record->unit->value : 'Sem controle')->placeholder('Sem estoque'),
                TextColumn::make('stock.average_cost')->label('Custo médio')->money('BRL', decimalPlaces: 4)->placeholder('Sem custo'),
                TextColumn::make('is_active')->label('Situação')->badge()->formatStateUsing(fn (bool $state): string => $state ? 'Ativo' : 'Inativo')->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Ativo')->native(false),
                SelectFilter::make('category_id')->label('Categoria')->options(fn () => Category::where('company_id', Filament::getTenant()?->id)->orderBy('name')->pluck('name', 'id'))->searchable()->native(false),
                TernaryFilter::make('has_stock_control')->label('Controla estoque')->native(false),
                TernaryFilter::make('missing_cost')->label('Sem custo médio')->queries(
                    true: fn (Builder $query) => $query->whereDoesntHave('stock', fn (Builder $stock) => $stock->where('company_id', Filament::getTenant()?->id)->where('average_cost', '>', 0)),
                    false: fn (Builder $query) => $query->whereHas('stock', fn (Builder $stock) => $stock->where('company_id', Filament::getTenant()?->id)->where('average_cost', '>', 0)),
                    blank: fn (Builder $query) => $query,
                ),
            ])
            ->recordUrl(null)->recordAction('selectProduct')
            ->recordClasses(fn (Product $record): string => $this->selectedProductId === $record->id ? 'pm-selected-row' : '')
            ->recordActions([
                Action::make('selectProduct')->label('Detalhes')->icon('heroicon-o-chevron-right')
                    ->action(fn (Product $record) => $this->selectProduct($record->id)),
            ])
            ->defaultSort('name')->paginationPageOptions([15, 30, 50])->defaultPaginationPageOption(15)
            ->emptyStateHeading('Nenhum produto encontrado')->emptyStateDescription('Altere a busca ou os filtros para encontrar outros produtos.');
    }

    public function selectProduct(int $id): void
    {
        abort_unless(static::canAccess(), 403);
        $product = $this->productsQuery()->findOrFail($id);
        $this->selectedProductId = $product->id;
        $this->simulationMethod = $product->pricing_method ?? 'markup';
        $this->simulationPercent = (string) ($product->profit_margin ?? 0);
        $this->simulationPrice = '';
        unset($this->details);
        $this->dispatch('product-management-selected');
    }

    public function clearSelection(): void
    {
        $this->selectedProductId = null;
        $this->simulationPrice = '';
        unset($this->details);
        $this->dispatch('product-management-cleared');
    }

    public function updatedSimulationMethod(): void
    {
        $this->simulationPrice = '';
    }

    public function updatedSimulationPercent(): void
    {
        $this->simulationPrice = '';
    }

    public function allows(string $permission): bool
    {
        return app(UserAccessService::class)->allows(Filament::auth()->user(), Filament::getTenant(), $permission);
    }

    public function getDetailsProperty(): ?array
    {
        if (! $this->selectedProductId) {
            return null;
        }
        $product = $this->productsQuery()->find($this->selectedProductId);
        if (! $product) {
            return null;
        }
        $pricing = app(ProductPricingService::class);
        $settings = $pricing->settings($product);
        $price = app(ProductSalePriceService::class)->resolve($product, $product->stock);
        $cost = $product->stock?->average_cost;
        $analysis = $cost !== null && (float) $cost > 0 && $price !== null ? $pricing->analyze($price, (float) $cost, $settings) : null;
        $stock = $product->stock;
        $stockStatus = ! $product->has_stock_control ? 'Sem controle' : (! $stock ? 'Sem estoque cadastrado' : ((float) $stock->quantity_available < 0 ? 'Estoque negativo' : ((float) $stock->quantity_available <= (float) $stock->quantity_minimum ? 'Abaixo do mínimo' : 'Estoque normal')));

        return [
            'product' => $product, 'price' => $price, 'analysis' => $analysis, 'settings' => $settings,
            'stock_status' => $stockStatus,
            'edit_url' => ProductResource::canEdit($product) ? ProductResource::getUrl('edit', ['record' => $product]) : null,
            'movements' => $this->allows('stock_movements.view') ? StockMovement::query()->where('company_id', $product->company_id)->where('product_id', $product->id)->latest('created_at')->latest('id')->limit(6)->get() : null,
            'sales' => $this->allows('reports.view') && $this->allows('requisitions.view') ? $this->salesSummary($product) : null,
            'simulation' => $this->simulation($product, $settings),
        ];
    }

    private function simulation(Product $product, array $settings): array
    {
        $cost = (float) $product->stock?->average_cost;
        if ($cost <= 0) {
            return ['error' => 'Registre o custo médio para simular a rentabilidade.'];
        }
        $validator = Validator::make([
            'method' => $this->simulationMethod, 'percent' => $this->simulationPercent, 'price' => $this->simulationPrice,
        ], [
            'method' => ['required', Rule::in(['markup', 'margin'])],
            'percent' => ['required', 'numeric', 'between:0,100'],
            'price' => ['nullable', 'numeric', 'min:0'],
        ]);
        if ($validator->fails()) {
            return ['error' => 'Informe um percentual de 0 a 100 e um preço válido.'];
        }
        $pricing = app(ProductPricingService::class);
        try {
            $suggested = max((float) $product->min_sale_price, $pricing->suggest($cost, (float) $this->simulationPercent, $this->simulationMethod, $settings));
        } catch (ValidationException $exception) {
            return ['error' => collect($exception->errors())->flatten()->implode(' ')];
        }

        return [
            'suggested' => $suggested,
            'below_minimum' => $this->simulationPrice !== '' && (float) $this->simulationPrice < (float) $product->min_sale_price,
            ...$pricing->analyze($this->simulationPrice === '' ? $suggested : (float) $this->simulationPrice, $cost, $settings),
        ];
    }

    private function salesSummary(Product $product): array
    {
        $days = in_array($this->salesPeriod, ['30', '90', '365'], true) ? (int) $this->salesPeriod : 90;
        $query = RequisitionItem::query()->where('product_id', $product->id)
            ->whereHas('requisition', fn (Builder $sales) => $sales->where('company_id', $product->company_id)
                ->whereIn('status', [Status::CLOSED->value, Status::INVOICED->value])
                ->whereDate('sale_date', '>=', today()->subDays($days - 1))->whereDate('sale_date', '<=', today()));
        $groups = [];
        $sales = [];
        $total = $cost = $expenses = 0;
        $missingCost = $missingRules = 0;
        foreach ((clone $query)->cursor() as $item) {
            $unit = (string) $item->unit_of_measure;
            $groups[$unit] = ($groups[$unit] ?? 0) + (float) $item->quantity;
            $sales[$item->requisition_id] = true;
            $amount = (float) $item->total_amount - (float) $item->invoice_discount_amount;
            $total += $amount;
            $cost += (float) $item->quantity * (float) $item->unit_cost;
            $missingCost += (float) $item->unit_cost <= 0 ? 1 : 0;
            $missingRules += $item->pricing_snapshot === null ? 1 : 0;
            $settings = $item->pricing_snapshot['settings'] ?? [];
            if ((float) $item->commission_percentage > 0) {
                $settings['commission_percent'] = (float) $item->commission_percentage;
            }
            $expenses += app(ProductPricingService::class)->analyze($amount, 0, $settings)['expenses'];
        }

        return [
            'days' => $days, 'count' => count($sales), 'quantities' => $groups, 'total' => round($total, 2),
            'cost' => round($cost, 2), 'contribution' => round($total - $cost - $expenses, 2),
            'margin' => $total > 0 ? round(($total - $cost - $expenses) / $total * 100, 2) : null,
            'missing_cost' => $missingCost, 'missing_rules' => $missingRules,
        ];
    }

    public function money(?float $value, int $decimals = 2): string
    {
        return $value === null ? '—' : 'R$ '.number_format($value, $decimals, ',', '.');
    }

    public function decimal(float $value, int $decimals = 2): string
    {
        return number_format($value, $decimals, ',', '.');
    }
}
