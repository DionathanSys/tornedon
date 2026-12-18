<?php

namespace App\Filament\Pages;

use App\Enum\Requisition\Status;
use App\Filament\Clusters\Financial\FinancialReportsCluster;
use App\Filament\Concerns\AuthorizesCompanyPermission;
use App\Models\Category;
use App\Models\FiscalDocument;
use App\Models\Product;
use App\Models\Requisition;
use App\Services\Product\ProductPricingService;
use BackedEnum;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductProfitReport extends Page implements Forms\Contracts\HasForms
{
    use AuthorizesCompanyPermission;
    use Forms\Concerns\InteractsWithForms;

    protected static function rolePagePermission(): string
    {
        return 'reports.view';
    }

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?string $cluster = FinancialReportsCluster::class;

    protected static ?string $navigationLabel = 'Lucro por Produto';

    protected static ?string $title = 'Relatório de Lucro por Produto';

    protected static ?string $slug = 'relatorio-lucro-produtos';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.product-profit-report';

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill($this->defaultFilters());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make('Filtros')
                    ->columns([
                        'default' => 1,
                        'md' => 4,
                    ])
                    ->schema([
                        DatePicker::make('date_from')
                            ->label('Data inicial')
                            ->native(false)
                            ->displayFormat('d/m/Y'),
                        DatePicker::make('date_to')
                            ->label('Data final')
                            ->native(false)
                            ->displayFormat('d/m/Y')->afterOrEqual('date_from'),
                        Select::make('category_id')->label('Categoria')->options(fn () => Category::where('company_id', Filament::getTenant()?->id)->orderBy('name')->pluck('name', 'id'))->searchable()->native(false),
                        Select::make('product_id')
                            ->label('Produto')
                            ->options(fn (): array => $this->productOptions())
                            ->searchable()
                            ->preload()
                            ->native(false),
                        Select::make('statuses')
                            ->label('Status da requisição')
                            ->options(Status::toSelectArray())
                            ->multiple()
                            ->native(false),
                    ]),
            ])
            ->statePath('data');
    }

    public function applyFilters(): void
    {
        $this->form->getState();
    }

    public function resetFilters(): void
    {
        $this->form->fill($this->defaultFilters());
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function getRowsProperty(): Collection
    {
        $expenses = $this->expenseRows();
        $rows = $this->rawRows()->map(function (object $row) use ($expenses): array {
            $soldAmount = round(((float) $row->sold_amount) / 100, 2);
            $grossAmount = round(((float) $row->gross_amount) / 100, 2);
            $discountAmount = round(((float) $row->discount_amount) / 100, 2);
            $costAmount = round(((float) $row->cost_amount) / 100, 2);
            $profitAmount = round($soldAmount - $costAmount, 2);
            $marginPercent = $soldAmount > 0 ? round(($profitAmount / $soldAmount) * 100, 2) : 0.0;
            $expense = $expenses[$row->product_id.'|'.$row->unit_of_measure] ?? ['tax' => 0, 'fee' => 0, 'commission' => 0, 'other' => 0, 'missing' => 0];
            $expenseAmount = round($expense['tax'] + $expense['fee'] + $expense['commission'] + $expense['other'], 2);
            $contribution = round($profitAmount - $expenseAmount, 2);

            return [
                'product_id' => (int) $row->product_id,
                'product_code' => (string) ($row->product_code ?? ''),
                'product_name' => (string) $row->product_name,
                'unit_of_measure' => (string) $row->unit_of_measure,
                'sales_count' => (int) $row->sales_count,
                'quantity' => round((float) $row->quantity, 3),
                'gross_amount' => $grossAmount,
                'discount_amount' => $discountAmount,
                'invoice_discount_amount' => round((float) $row->invoice_discount_amount / 100, 2),
                'sale_discount_amount' => round($discountAmount - (float) $row->invoice_discount_amount / 100, 2),
                'sold_amount' => $soldAmount,
                'cost_amount' => $costAmount,
                'profit_amount' => $profitAmount,
                'margin_percent' => $marginPercent,
                'missing_cost_items' => (int) $row->missing_cost_items,
                'tax_amount' => $expense['tax'], 'fee_amount' => $expense['fee'], 'commission_amount' => $expense['commission'], 'other_expense_amount' => $expense['other'],
                'expense_amount' => $expenseAmount, 'contribution_amount' => $contribution,
                'contribution_margin' => $soldAmount > 0 ? round($contribution / $soldAmount * 100, 2) : 0,
                'missing_pricing_items' => $expense['missing'],
            ];
        })->sortByDesc('contribution_amount')->values();
        $total = (float) $rows->sum('sold_amount');
        $cumulative = 0;
        $classes = [];
        foreach ($rows->groupBy('product_id')->map(fn (Collection $items): float => (float) $items->sum('sold_amount'))->sortDesc() as $productId => $amount) {
            $classes[$productId] = $total <= 0 ? 'C' : ($cumulative / $total < 0.8 ? 'A' : ($cumulative / $total < 0.95 ? 'B' : 'C'));
            $cumulative += $amount;
        }

        return $rows->map(fn (array $row): array => [...$row, 'abc' => $classes[$row['product_id']]]);
    }

    public function getSummaryProperty(): array
    {
        $rows = $this->rows;
        $soldAmount = round((float) $rows->sum('sold_amount'), 2);
        $costAmount = round((float) $rows->sum('cost_amount'), 2);
        $profitAmount = round($soldAmount - $costAmount, 2);

        return [
            'products_count' => $rows->unique('product_id')->count(),
            'sales_count' => Filament::getTenant() ? $this->reportQuery()->distinct()->count('requisitions.id') : 0,
            'quantity' => round((float) $rows->sum('quantity'), 3),
            'gross_amount' => round((float) $rows->sum('gross_amount'), 2),
            'discount_amount' => round((float) $rows->sum('discount_amount'), 2),
            'invoice_discount_amount' => round((float) $rows->sum('invoice_discount_amount'), 2),
            'sale_discount_amount' => round((float) $rows->sum('sale_discount_amount'), 2),
            'sold_amount' => $soldAmount,
            'cost_amount' => $costAmount,
            'profit_amount' => $profitAmount,
            'margin_percent' => $soldAmount > 0 ? round(($profitAmount / $soldAmount) * 100, 2) : 0.0,
            'missing_cost_items' => (int) $rows->sum('missing_cost_items'),
            'expense_amount' => round($rows->sum('expense_amount'), 2),
            'contribution_amount' => round($rows->sum('contribution_amount'), 2),
            'contribution_margin' => $soldAmount > 0 ? round($rows->sum('contribution_amount') / $soldAmount * 100, 2) : 0,
            'missing_pricing_items' => (int) $rows->sum('missing_pricing_items'),
            'late_consumed_amount' => round($this->additionalCosts->sum('consumed_amount'), 2),
        ];
    }

    public function exportPdf(): StreamedResponse
    {
        $this->form->getState();
        $rows = $this->rows;
        $summary = $this->summary;

        $pdfBinary = Pdf::loadView('pdf.product-profit-report', [
            'report' => [
                'title' => 'Relatório de Lucro por Produto',
                'companyName' => Filament::getTenant()?->name ?? config('app.name'),
                'generatedAt' => now()->format('d/m/Y H:i'),
                'generatedBy' => auth()->user()?->name ?? 'Sistema',
                'filters' => $this->resolvedFiltersForDisplay(),
                'rows' => $rows,
                'summary' => $summary,
                'additionalCosts' => $this->additionalCosts,
            ],
        ])->setPaper('a4', 'landscape')->output();

        $fileName = 'lucro-por-produto-'.now()->format('Y-m-d_H-i-s').'.pdf';

        return response()->streamDownload(function () use ($pdfBinary): void {
            echo $pdfBinary;
        }, $fileName, ['Content-Type' => 'application/pdf']);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportCsv')->label('Exportar planilha (CSV)')->icon('heroicon-o-table-cells')->action(fn () => $this->exportCsv()),
            Action::make('exportPdf')
                ->label('Exportar PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->action(fn (): StreamedResponse => $this->exportPdf()),
        ];
    }

    private function defaultFilters(): array
    {
        return [
            'date_from' => now()->startOfMonth()->toDateString(),
            'date_to' => now()->toDateString(),
            'product_id' => null,
            'category_id' => null,
            'statuses' => [Status::CLOSED->value, Status::INVOICED->value],
        ];
    }

    private function productOptions(): array
    {
        $tenantId = Filament::getTenant()?->id;

        if (! $tenantId) {
            return [];
        }

        return Product::query()
            ->where('company_id', $tenantId)
            ->orderBy('name')
            ->get(['id', 'product_code', 'name'])
            ->mapWithKeys(fn (Product $product): array => [
                $product->id => trim(($product->product_code ? '['.$product->product_code.'] ' : '').$product->name),
            ])
            ->all();
    }

    /**
     * @return Collection<int, object>
     */
    private function rawRows(): Collection
    {
        $tenantId = Filament::getTenant()?->id;

        if (! $tenantId) {
            return collect();
        }

        return $this->reportQuery()
            ->groupBy('requisition_items.product_id', 'products.product_code', 'products.name', 'requisition_items.unit_of_measure')
            ->orderByDesc(DB::raw('SUM(requisition_items.total_amount - requisition_items.invoice_discount_amount) - SUM(requisition_items.quantity * COALESCE(requisition_items.unit_cost, 0))'))
            ->get([
                'requisition_items.product_id',
                'products.product_code',
                'products.name as product_name',
                'requisition_items.unit_of_measure',
                DB::raw('COUNT(DISTINCT requisitions.id) as sales_count'),
                DB::raw('COALESCE(SUM(requisition_items.quantity), 0) as quantity'),
                DB::raw('COALESCE(SUM(requisition_items.gross_amount), 0) as gross_amount'),
                DB::raw('COALESCE(SUM(requisition_items.discount_amount + requisition_items.invoice_discount_amount), 0) as discount_amount'),
                DB::raw('COALESCE(SUM(requisition_items.invoice_discount_amount), 0) as invoice_discount_amount'),
                DB::raw('COALESCE(SUM(requisition_items.total_amount - requisition_items.invoice_discount_amount), 0) as sold_amount'),
                DB::raw('COALESCE(SUM(requisition_items.quantity * COALESCE(requisition_items.unit_cost, 0)), 0) as cost_amount'),
                DB::raw('SUM(CASE WHEN requisition_items.unit_cost IS NULL OR requisition_items.unit_cost <= 0 THEN 1 ELSE 0 END) as missing_cost_items'),
            ]);
    }

    private function reportQuery(): Builder
    {
        $tenantId = Filament::getTenant()?->id;
        $filters = $this->data ?? [];
        $statuses = array_values(array_filter((array) ($filters['statuses'] ?? [])));

        return DB::table('requisition_items')
            ->join('requisitions', 'requisitions.id', '=', 'requisition_items.requisition_id')
            ->join('products', 'products.id', '=', 'requisition_items.product_id')
            ->where('requisitions.company_id', $tenantId)
            ->where('products.company_id', $tenantId)
            ->whereIn('requisitions.id', Requisition::query()->where('company_id', $tenantId)->select('id'))
            ->whereIn('products.id', Product::withTrashed()->where('company_id', $tenantId)->select('id'))
            ->when(filled($filters['category_id'] ?? null), fn ($query) => $query->where('products.category_id', (int) $filters['category_id']))
            ->when($statuses !== [], fn ($query) => $query->whereIn('requisitions.status', $statuses))
            ->when($statuses === [], fn ($query) => $query->where('requisitions.status', '!=', Status::CANCELLED->value))
            ->when(filled($filters['date_from'] ?? null), fn ($query) => $query->whereDate('requisitions.sale_date', '>=', $filters['date_from']))
            ->when(filled($filters['date_to'] ?? null), fn ($query) => $query->whereDate('requisitions.sale_date', '<=', $filters['date_to']))
            ->when(filled($filters['product_id'] ?? null), fn ($query) => $query->where('requisition_items.product_id', (int) $filters['product_id']));
    }

    private function expenseRows(): array
    {
        if (! Filament::getTenant()) {
            return [];
        }
        $result = [];
        $pricing = app(ProductPricingService::class);
        foreach ($this->reportQuery()->select('requisition_items.*', 'requisitions.sale_date as report_sale_date')->orderBy('requisition_items.id')->cursor() as $row) {
            $key = $row->product_id.'|'.$row->unit_of_measure;
            $result[$key] ??= ['tax' => 0, 'fee' => 0, 'commission' => 0, 'other' => 0, 'missing' => 0];
            $snapshot = json_decode($row->pricing_snapshot ?? 'null', true);
            $settings = $snapshot['settings'] ?? [];
            if ($snapshot === null) {
                $result[$key]['missing']++;
            }
            if ((float) $row->commission_percentage > 0) {
                $settings['commission_percent'] = (float) $row->commission_percentage;
            }
            $analysis = $pricing->analyze(((float) $row->total_amount - (float) $row->invoice_discount_amount) / 100, 0, $settings);
            foreach (['tax', 'fee', 'commission', 'other'] as $field) {
                $result[$key][$field] += $analysis[$field];
                $monthKey = 'month|'.substr($row->report_sale_date, 0, 7);
                $result[$monthKey] ??= ['tax' => 0, 'fee' => 0, 'commission' => 0, 'other' => 0, 'missing' => 0];
                $result[$monthKey][$field] += $analysis[$field];
            }
        }

        return $result;
    }

    public function exportCsv(): StreamedResponse
    {
        $this->form->getState();
        $rows = $this->rows;
        $additionalCosts = $this->additionalCosts;

        return response()->streamDownload(function () use ($rows, $additionalCosts): void {
            $stream = fopen('php://output', 'w');
            fwrite($stream, "\xEF\xBB\xBF");
            $text = fn (string $value): string => preg_match('/^\s*[=+@\-\t\r\n]/u', $value) ? "'".$value : $value;
            fputcsv($stream, ['Código', 'Produto', 'Unidade', 'Quantidade', 'Vendido', 'Custo', 'Lucro bruto', 'Impostos estimados', 'Taxas estimadas', 'Comissões estimadas', 'Outras despesas estimadas', 'Contribuição estimada', 'Margem de contribuição (%)', 'Itens sem regra histórica', 'ABC faturamento'], ';');
            foreach ($rows as $row) {
                fputcsv($stream, [
                    $text($row['product_code']), $text($row['product_name']), $text($row['unit_of_measure']),
                    ...array_map(fn ($key) => number_format($row[$key], $key === 'quantity' ? 3 : 2, ',', ''), ['quantity', 'sold_amount', 'cost_amount', 'profit_amount', 'tax_amount', 'fee_amount', 'commission_amount', 'other_expense_amount', 'contribution_amount', 'contribution_margin']),
                    $row['missing_pricing_items'], $row['abc'],
                ], ';');
            }
            fputcsv($stream, [], ';');
            fputcsv($stream, ['Custos complementares reconhecidos no período, por data de lançamento'], ';');
            fputcsv($stream, ['Data', 'Produto', 'Referência', 'Total', 'Retido no estoque', 'Já consumido'], ';');
            foreach ($additionalCosts as $cost) {
                fputcsv($stream, [$cost->created_at, $text($cost->product_name), $text($cost->reason),
                    number_format($cost->amount, 2, ',', ''), number_format($cost->inventory_amount, 2, ',', ''), number_format($cost->consumed_amount, 2, ',', '')], ';');
            }
            fclose($stream);
        }, 'rentabilidade-produtos-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function getAdditionalCostsProperty(): Collection
    {
        if (! Filament::getTenant()) {
            return collect();
        }
        $filters = $this->data ?? [];

        return DB::table('acquisition_cost_adjustments as adjustments')->join('products', 'products.id', '=', 'adjustments.product_id')
            ->where('adjustments.company_id', Filament::getTenant()->id)
            ->whereIn('products.id', Product::withTrashed()->where('company_id', Filament::getTenant()->id)->select('id'))
            ->whereIn('adjustments.fiscal_document_id', FiscalDocument::where('company_id', Filament::getTenant()->id)->select('id'))
            ->when(filled($filters['date_from'] ?? null), fn ($query) => $query->whereDate('adjustments.created_at', '>=', $filters['date_from']))
            ->when(filled($filters['date_to'] ?? null), fn ($query) => $query->whereDate('adjustments.created_at', '<=', $filters['date_to']))
            ->when(filled($filters['product_id'] ?? null), fn ($query) => $query->where('adjustments.product_id', $filters['product_id']))
            ->when(filled($filters['category_id'] ?? null), fn ($query) => $query->where('products.category_id', $filters['category_id']))
            ->orderBy('adjustments.created_at')->get(['adjustments.*', 'products.name as product_name'])
            ->map(function (object $row): object {
                foreach (['amount', 'inventory_amount', 'consumed_amount'] as $field) {
                    $row->$field = (float) $row->$field / 100;
                }

                return $row;
            });
    }

    public function getTrendProperty(): Collection
    {
        if (! Filament::getTenant()) {
            return collect();
        }
        $expenses = $this->expenseRows();

        return $this->reportQuery()->selectRaw('SUBSTR(requisitions.sale_date, 1, 7) as month, SUM(requisition_items.total_amount - requisition_items.invoice_discount_amount) as sold, SUM(requisition_items.quantity * COALESCE(requisition_items.unit_cost, 0)) as cost')
            ->groupByRaw('SUBSTR(requisitions.sale_date, 1, 7)')->orderBy('month')->get()->map(function ($row) use ($expenses) {
                $row->sold = (float) $row->sold / 100;
                $row->cost = (float) $row->cost / 100;
                $row->expenses = array_sum($expenses['month|'.$row->month] ?? []);
                $row->contribution = $row->sold - $row->cost - $row->expenses;

                return $row;
            });
    }

    private function resolvedFiltersForDisplay(): array
    {
        $filters = $this->data ?? [];
        $statuses = array_values(array_filter((array) ($filters['statuses'] ?? [])));
        $productId = $filters['product_id'] ?? null;

        return [
            'Período' => ($this->formatDate($filters['date_from'] ?? null) ?? 'Início').' até '.($this->formatDate($filters['date_to'] ?? null) ?? 'Hoje'),
            'Produto' => filled($productId) ? ($this->productOptions()[(int) $productId] ?? 'Produto #'.$productId) : 'Todos',
            'Categoria' => filled($filters['category_id'] ?? null) ? (Category::where('company_id', Filament::getTenant()?->id)->find($filters['category_id'])?->name ?? 'Não encontrada') : 'Todas',
            'Status' => $statuses === []
                ? 'Todos, exceto canceladas'
                : collect($statuses)->map(fn (string $status): string => Status::tryFrom($status)?->description() ?? $status)->implode(', '),
        ];
    }

    private function formatDate(?string $date): ?string
    {
        if (! $date) {
            return null;
        }

        return Carbon::parse($date)->format('d/m/Y');
    }

    public function money(float $amount): string
    {
        return 'R$ '.number_format($amount, 2, ',', '.');
    }

    public function decimal(float $amount, int $decimals = 2): string
    {
        return number_format($amount, $decimals, ',', '.');
    }
}
