<?php

namespace App\Services\Invoice;

use App\Models\Invoice;
use App\Models\RequisitionItem;
use App\Models\ServiceOrderItem;
use Illuminate\Support\Facades\Validator;

class InvoiceProfitReportService
{
    public function build(Invoice $invoice, mixed $productRate = 0, mixed $serviceRate = 0): array
    {
        $rates = Validator::make(['product_rate' => $productRate, 'service_rate' => $serviceRate], [
            'product_rate' => 'required|numeric|between:0,100',
            'service_rate' => 'required|numeric|between:0,100',
        ])->validate();

        $sources = [];
        if ($confirmation = $invoice->confirmedComposition()) {
            foreach ($confirmation->sources()->where('company_id', $invoice->company_id)->get() as $source) {
                $sources[] = ['type' => $source->source_type, 'id' => $source->source_id, 'snapshot' => $source->snapshot];
            }
        } else {
            foreach (['requisitions' => 'requisition', 'serviceOrders' => 'service_order'] as $relation => $type) {
                foreach ($invoice->{$relation}()->where('company_id', $invoice->company_id)->get() as $source) {
                    $sources[] = ['type' => $type, 'id' => $source->id, 'snapshot' => app(InvoiceCompositionService::class)->describe($source, $type)];
                }
            }
        }

        $rows = [];
        $usesLegacyCosts = false;
        foreach ($sources as $source) {
            if (! in_array($source['type'], ['requisition', 'service_order'], true)) {
                continue; // Production orders are already billed through requisitions.
            }
            $service = $source['type'] === 'service_order';
            $snapshot = $source['snapshot'];
            // Older confirmations did not capture costs. Only use the original source's items.
            $legacyCosts = [];
            if (collect($snapshot['items'])->contains(fn (array $item): bool => ! array_key_exists('unit_cost', $item))) {
                $usesLegacyCosts = true;
                $model = $service ? ServiceOrderItem::class : RequisitionItem::class;
                $relation = $service ? 'serviceOrder' : 'requisition';
                $foreignKey = $service ? 'service_order_id' : 'requisition_id';
                $legacyCosts = $model::query()->where($foreignKey, $source['id'])
                    ->whereHas($relation, fn ($query) => $query->where('company_id', $invoice->company_id))
                    ->get()->mapWithKeys(fn ($item): array => [$item->id => $item->unit_cost === null ? null : (int) round($item->unit_cost * 100)])->all();
            }
            foreach ($snapshot['items'] as $item) {
                $cost = array_key_exists('unit_cost', $item) ? $item['unit_cost'] : ($legacyCosts[$item['source_item_id']] ?? null);
                $rows[] = $this->row(
                    $service ? 'Serviço' : 'Produto',
                    ($service ? 'OS #' : 'Requisição #').$snapshot['number'],
                    $item['description'],
                    (float) $item['quantity'],
                    (int) ($item['invoiced_net_amount'] ?? ($item['total_amount'] - ($item['invoice_discount_amount'] ?? 0))),
                    $cost,
                    (float) $rates[$service ? 'service_rate' : 'product_rate'],
                );
            }
            if ($service && ($snapshot['travel_amount'] ?? 0) != 0) {
                $rows[] = $this->row('Serviço', 'OS #'.$snapshot['number'], 'Deslocamento', 1, (int) $snapshot['travel_amount'], null, (float) $rates['service_rate']);
            }
        }

        $summarize = function (array $items): array {
            $totals = [];
            foreach (['revenue', 'cost', 'tax', 'profit'] as $key) {
                $totals[$key] = array_sum(array_column($items, $key));
            }
            $totals['margin'] = $totals['revenue'] > 0 ? round($totals['profit'] / $totals['revenue'] * 100, 2) : 0;
            $totals['missing_cost'] = count(array_filter($items, fn (array $row): bool => $row['missing_cost']));

            return $totals;
        };

        return [
            'number' => $invoice->invoice_number,
            'customer' => $invoice->confirmedComposition()?->commercial_data['customer_name'] ?? $invoice->customer?->name ?? '-',
            'status' => $invoice->statusLabel(),
            'generated_at' => now()->format('d/m/Y H:i'),
            'rates' => $rates,
            'rows' => $rows,
            'uses_legacy_costs' => $usesLegacyCosts,
            'products' => $summarize(array_values(array_filter($rows, fn (array $row): bool => $row['type'] === 'Produto'))),
            'services' => $summarize(array_values(array_filter($rows, fn (array $row): bool => $row['type'] === 'Serviço'))),
            'totals' => $summarize($rows),
        ];
    }

    private function row(string $type, string $source, string $description, float $quantity, int $revenue, ?int $unitCost, float $rate): array
    {
        $cost = (int) round($quantity * ($unitCost ?? 0));
        $tax = (int) round($revenue * $rate / 100);

        return [
            'type' => $type, 'source' => $source, 'description' => $description, 'quantity' => $quantity,
            'revenue' => $revenue, 'unit_cost' => $unitCost, 'cost' => $cost, 'rate' => $rate,
            'tax' => $tax, 'profit' => $revenue - $cost - $tax, 'missing_cost' => $type === 'Produto' && ($unitCost === null || $unitCost <= 0),
        ];
    }
}
