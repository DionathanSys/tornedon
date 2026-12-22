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
use App\Services\Product\ProductManagementPricingService;
use App\Services\Product\ProductPricingService;
use App\Services\Product\ProductSalePriceService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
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

    public string $simulationBasis = 'average';

    public string $attention = 'all';

    #[Locked]
    public ?array $pricingReview = null;

    private array $metricsCache = [];

    public const ATTENTION_LABELS = [
        'all' => 'Todos os produtos', 'missing_cost' => 'Sem custo', 'below_target' => 'Abaixo da meta',
        'loss' => 'Preço com prejuízo', 'low_stock' => 'Estoque baixo', 'no_sales' => 'Sem giro em 90 dias',
        'cost_rise' => 'Revisar pelo último custo',
    ];

    protected static function rolePageAllowed(): bool
    {
        $user = Filament::auth()->user();
        $company = Filament::getTenant();

        return $user && $company && app(UserAccessService::class)->allows($user, $company, 'products.view', Filament::getCurrentPanel()?->getId());
    }

    private function productsQuery(): Builder
    {
        $query = Product::query()->where('company_id', Filament::getTenant()?->id)
            ->with([
                'stock' => fn ($query) => $query->where('company_id', Filament::getTenant()?->id),
                'category' => fn ($query) => $query->where('company_id', Filament::getTenant()?->id),
            ]);
        if ($this->canSeeSales()) {
            $query->withExists(['requisitionItems as has_recent_sales' => fn (Builder $items) => $items->whereHas('requisition', fn (Builder $sales) => $sales
                ->where('company_id', Filament::getTenant()?->id)->whereIn('status', [Status::CLOSED->value, Status::INVOICED->value])
                ->whereDate('sale_date', '>=', today()->subDays(89))->whereDate('sale_date', '<=', today()))]);
        }

        return $query;
    }

    public function table(Table $table): Table
    {
        return $table->query($this->productsQuery())
            ->modifyQueryUsing(fn (Builder $query) => $this->attention === 'all' ? $query : $query->whereIntegerInRaw('products.id', $this->indicators['ids'][$this->attention] ?? []))
            ->heading('Catálogo de produtos')->description('Selecione uma linha para consultar o produto no painel lateral.')
            ->columns([
                TextColumn::make('product_code')->label('Código')->searchable()->sortable(),
                TextColumn::make('name')->label('Produto')->searchable(['name', 'barcode', 'manufacturer_code'])->sortable()
                    ->description(fn (Product $record): ?string => $record->category?->name)->wrap(),
                TextColumn::make('stock.quantity_available')->label('Disponível')
                    ->formatStateUsing(fn ($state, Product $record): string => $record->has_stock_control ? $this->decimal((float) $state, 3).' '.$record->unit->value : 'Sem controle')->placeholder('Sem estoque'),
                TextColumn::make('stock.average_cost')->label('Custo médio')->money('BRL', decimalPlaces: 4)->placeholder('Sem custo'),
                TextColumn::make('current_price')->label('Preço de venda')->state(fn (Product $record) => $this->metrics($record)['price'])->money('BRL')->placeholder('Livre / revisar'),
                TextColumn::make('current_margin')->label('Margem (%)')->state(fn (Product $record) => $this->metrics($record)['analysis']['margin'] ?? null)
                    ->numeric(decimalPlaces: 2)->badge()->placeholder('Sem base')
                    ->color(fn (Product $record): string => $this->metrics($record)['loss'] ? 'danger' : ($this->metrics($record)['below_target'] ? 'warning' : 'success')),
                TextColumn::make('pricing_alerts')->label('Atenção')->state(fn (Product $record) => $this->alertLabels($record))->badge()
                    ->color(fn ($state): string => $state === 'Preço com prejuízo' ? 'danger' : ($state === 'Dentro da meta' ? 'success' : 'warning'))->wrap(),
                TextColumn::make('is_active')->label('Situação')->badge()->formatStateUsing(fn (bool $state): string => $state ? 'Ativo' : 'Inativo')->color(fn (bool $state): string => $state ? 'success' : 'gray')->toggleable(isToggledHiddenByDefault: true),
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
        $this->simulationBasis = $product->origin_sale_price?->value === 'calculated_ii' ? 'last' : 'average';
        $this->pricingReview = null;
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

    public function updatedSimulationBasis(): void
    {
        $this->simulationPrice = '';
    }

    private function canSeeSales(): bool
    {
        return $this->allows('reports.view') && $this->allows('requisitions.view');
    }

    public function setAttention(string $attention): void
    {
        abort_unless(array_key_exists($attention, self::ATTENTION_LABELS), 422);
        abort_if($attention === 'no_sales' && ! $this->canSeeSales(), 403);
        $this->attention = $attention;
        $this->resetPage();
    }

    public function getIndicatorsProperty(): array
    {
        $ids = array_fill_keys(array_keys(self::ATTENTION_LABELS), []);
        $counts = array_fill_keys(array_keys(self::ATTENTION_LABELS), 0);
        $salesVisible = $this->canSeeSales();
        foreach ($this->productsQuery()->lazyById(250) as $product) {
            $metrics = app(ProductManagementPricingService::class)->metrics($product);
            $metrics['no_sales'] = $salesVisible && ! $product->has_recent_sales;
            $counts['all']++;
            foreach ($ids as $flag => $unused) {
                if ($flag !== 'all' && ($metrics[$flag] ?? false)) {
                    $ids[$flag][] = $product->id;
                    $counts[$flag]++;
                }
            }
        }

        return ['counts' => $counts, 'ids' => $ids, 'sales_visible' => $salesVisible];
    }

    private function metrics(Product $product): array
    {
        return $this->metricsCache[$product->id] ??= [
            ...app(ProductManagementPricingService::class)->metrics($product),
            'no_sales' => $product->getAttribute('has_recent_sales') !== null && ! $product->has_recent_sales,
        ];
    }

    private function alertLabels(Product $product): array
    {
        $metrics = $this->metrics($product);
        $labels = [];
        foreach (self::ATTENTION_LABELS as $flag => $label) {
            if ($flag !== 'all' && ($metrics[$flag] ?? false)) {
                $labels[] = $label;
            }
        }
        if ($metrics['invalid_pricing']) {
            $labels[] = 'Revisar regra de preço';
        }
        if ($metrics['invalid_target']) {
            $labels[] = 'Revisar meta e despesas';
        }

        return $labels ?: ($metrics['analysis'] ? ['Dentro da meta'] : ['Sem preço para análise']);
    }

    public function applyPricingAction(): Action
    {
        return Action::make('applyPricing')->label('Aplicar precificação')->icon('heroicon-o-check-circle')
            ->visible(fn (): bool => $this->details !== null && $this->details['edit_url'] !== null && ! isset($this->details['simulation']['error']))
            ->modalHeading('Aplicar precificação ao produto')->modalSubmitActionLabel('Salvar precificação')
            ->modalDescription('Escolha como o preço será usado nas próximas vendas. O modo automático acompanha o custo escolhido e as alíquotas vigentes.')
            ->fillForm(function (): array {
                $product = $this->productsQuery()->findOrFail($this->selectedProductId);
                $this->pricingReview = app(ProductManagementPricingService::class)->review($product, $this->simulationInput(), Filament::auth()->user(), Filament::getTenant());

                return ['mode' => null, 'reason' => null];
            })
            ->schema([
                TextEntry::make('current_pricing')->label('Configuração atual')->state(fn (): string => ($this->pricingReview['old_origin'] ?? '').' — '.($this->pricingReview['old_price'] !== null ? $this->money($this->pricingReview['old_price']) : 'Preço livre / não calculável')),
                Select::make('mode')->label('Como salvar o preço')->options(['fixed' => 'Preço fixo: salvar o preço sugerido ou testado', 'automatic' => 'Preço automático: recalcular pelo percentual e custo escolhido'])->native(false)->required()->live(),
                TextEntry::make('new_pricing')->label('Prévia da alteração')->state(function (Get $get): string {
                    if (! $get('mode')) {
                        return 'Escolha preço fixo ou automático para revisar o novo preço.';
                    }
                    $review = $this->pricingReview;
                    $simulation = $review['simulation'];
                    $basis = $review['input']['basis'] === 'last' ? 'último custo' : 'custo médio';
                    $new = $get('mode') === 'fixed' ? $simulation['price'] : $simulation['suggested'];

                    return $review['product_name'].' | '.$this->money($review['old_price']).' → '.$this->money($new)
                        .' | Referência: '.$basis.' de '.$this->money($simulation['cost'], 4)
                        .' | '.($review['input']['method'] === 'margin' ? 'Margem desejada' : 'Acréscimo').': '.$review['input']['percent'].'%'
                        .($get('mode') === 'automatic' && filled($review['input']['price'] ?? null) ? ' — O preço testado manualmente não é salvo no modo automático.' : '');
                }),
                Textarea::make('reason')->label('Motivo da alteração')->required()->maxLength(500),
            ])->action(function (array $data): void {
                abort_unless($this->pricingReview && $this->pricingReview['product_id'] === $this->selectedProductId, 422);
                try {
                    $product = app(ProductManagementPricingService::class)->apply($this->pricingReview, $data, Filament::auth()->user(), Filament::getTenant());
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages([
                        $this->getMountedActionSchema()->getStatePath().'.mode' => collect($exception->errors())->flatten()->all(),
                    ]);
                }
                $this->metricsCache = [];
                unset($this->details, $this->indicators);
                $changed = $product->wasChanged(ProductManagementPricingService::FIELDS);
                $this->selectProduct($product->id);
                Notification::make()->success()->title($changed ? 'Precificação aplicada' : 'Precificação já está atualizada')
                    ->body($changed ? 'O preço foi atualizado e a alteração foi registrada no histórico.' : 'A configuração escolhida já corresponde à precificação atual.')->send();
            });
    }

    private function simulationInput(): array
    {
        return ['method' => $this->simulationMethod, 'percent' => $this->simulationPercent, 'price' => $this->simulationPrice, 'basis' => $this->simulationBasis];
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
            'alerts' => $this->alertLabels($product),
            'history' => $product->inventoryHistory()->where('company_id', $product->company_id)->where('event', 'product.pricing.updated')->latest('occurred_at')->latest('id')->limit(5)->get(),
            'edit_url' => ProductResource::canEdit($product) ? ProductResource::getUrl('edit', ['record' => $product]) : null,
            'movements' => $this->allows('stock_movements.view') ? StockMovement::query()->where('company_id', $product->company_id)->where('product_id', $product->id)->latest('created_at')->latest('id')->limit(6)->get() : null,
            'sales' => $this->canSeeSales() ? $this->salesSummary($product) : null,
            'simulation' => $this->simulation($product),
        ];
    }

    private function simulation(Product $product): array
    {
        try {
            return app(ProductManagementPricingService::class)->simulate($product, $this->simulationInput());
        } catch (ValidationException $exception) {
            return ['error' => 'Informe um percentual e preço válidos. '.collect($exception->errors())->flatten()->implode(' ')];
        }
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
