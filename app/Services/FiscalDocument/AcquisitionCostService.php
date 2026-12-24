<?php

namespace App\Services\FiscalDocument;

use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Services\Product\ProductUnitConversionService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AcquisitionCostService
{
    public function validate(array $data): array
    {
        return Validator::make($data, [
            'freight' => ['nullable', 'numeric', 'min:0'],
            'insurance' => ['nullable', 'numeric', 'min:0'],
            'expenses' => ['nullable', 'numeric', 'min:0'],
            'allocation' => ['required', Rule::in(['value', 'weight', 'manual'])],
            'items' => ['nullable', 'array'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.extra' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_addition' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_credit' => ['nullable', 'numeric', 'min:0'],
        ])->validate();
    }

    /** Valores monetários em reais; rateio em centavos com fechamento exato. */
    public function preview(FiscalDocument $document, ?array $data = null): array
    {
        $data = $this->validate($data ?? $document->acquisition_costs ?? ['allocation' => 'value']);
        $document->loadMissing('items.product.stock');
        $overrides = collect($data['items'] ?? [])->keyBy('id');
        if ($overrides->keys()->diff($document->items->modelKeys())->isNotEmpty()) {
            throw ValidationException::withMessages(['acquisition_costs' => 'Há um item que não pertence a esta entrada.']);
        }
        $totalExtra = (int) round(((float) ($data['freight'] ?? 0) + (float) ($data['insurance'] ?? 0) + (float) ($data['expenses'] ?? 0)) * 100);
        $weights = [];
        $baseQuantities = [];
        foreach ($document->items as $item) {
            if ($item->product && (int) $item->product->company_id !== (int) $document->company_id) {
                throw ValidationException::withMessages(['acquisition_costs' => 'Produto de outra empresa vinculado à entrada.']);
            }
            $quantity = (float) ($item->quantity ?: $item->taxable_quantity);
            if ($quantity <= 0) {
                throw ValidationException::withMessages(['acquisition_costs' => 'A quantidade dos itens deve ser positiva.']);
            }
            $baseQuantities[$item->id] = $this->baseQuantity($item);
            $weight = ($data['allocation'] === 'weight')
                ? (float) $item->product?->gross_weight * $baseQuantities[$item->id]
                : max(0, (float) $item->total_price - (float) $item->discount_amount);
            if ($totalExtra > 0 && $data['allocation'] === 'weight' && $weight <= 0) {
                throw ValidationException::withMessages(['acquisition_costs' => 'Cadastre peso bruto positivo em todos os produtos para ratear por peso.']);
            }
            $weights[$item->id] = $weight;
        }
        $allocations = $this->allocate($totalExtra, $weights, $data['allocation'], $overrides->all());
        $rows = [];
        foreach ($document->items as $item) {
            $override = $overrides->get($item->id, []);
            $gross = (float) $item->total_price;
            $discount = (float) $item->discount_amount;
            $documentCosts = (float) $item->freight_amount + (float) $item->insurance_amount + (float) $item->other_expenses_amount;
            $taxAddition = (float) ($override['tax_addition'] ?? 0);
            $taxCredit = (float) ($override['tax_credit'] ?? 0);
            $extra = ($allocations[$item->id] ?? 0) / 100;
            $total = round($gross - $discount + $documentCosts + $extra + $taxAddition - $taxCredit, 2);
            if ($total < 0) {
                throw ValidationException::withMessages(['acquisition_costs' => 'Descontos e créditos não podem tornar o custo do item negativo.']);
            }
            $baseQuantity = $baseQuantities[$item->id];
            $rows[$item->id] = [
                'item_id' => $item->id, 'product_id' => $item->product_id, 'name' => $item->description,
                'gross' => $gross, 'discount' => $discount, 'document_costs' => $documentCosts,
                'extra' => $extra, 'tax_addition' => $taxAddition, 'tax_credit' => $taxCredit, 'total' => $total,
                'unit_cost' => round($total / (float) ($item->quantity ?: $item->taxable_quantity), 4),
                'base_unit_cost' => $baseQuantity > 0 ? round($total / $baseQuantity, 4) : null,
                'base_unit' => $item->product?->unit?->value,
                'average_cost_after' => $this->averageAfter($item, $total, $baseQuantity),
            ];
        }

        return $rows;
    }

    private function baseQuantity(FiscalDocumentItem $item): float
    {
        if ((float) $item->taxable_quantity > 0) {
            return (float) $item->taxable_quantity;
        }
        $unit = (string) ($item->unit_of_measure ?: $item->product?->unit?->value);
        $conversion = app(ProductUnitConversionService::class);

        return $item->product && $conversion->isAllowedUnit($item->product, $unit)
            ? $conversion->convertToBase($item->product, $unit, (float) $item->quantity)->baseQuantity : 0;
    }

    private function averageAfter(FiscalDocumentItem $item, float $total, float $quantity): ?float
    {
        if ($quantity <= 0 || ! $item->product?->stock) {
            return null;
        }
        $stock = $item->product->stock;
        $previous = max(0, (float) $stock->quantity_total);

        return round(($previous * (float) $stock->average_cost + $total) / ($previous + $quantity), 4);
    }

    private function allocate(int $total, array $weights, string $method, array $overrides): array
    {
        if ($method === 'manual') {
            $allocations = [];
            foreach ($weights as $id => $weight) {
                $allocations[$id] = (int) round((float) ($overrides[$id]['extra'] ?? 0) * 100);
            }
            if (array_sum($allocations) !== $total) {
                throw ValidationException::withMessages(['acquisition_costs' => 'O rateio manual deve fechar o total de frete, seguro e despesas adicionais.']);
            }

            return $allocations;
        }
        if ($total === 0) {
            return array_fill_keys(array_keys($weights), 0);
        }
        $totalWeight = array_sum($weights);
        if ($totalWeight <= 0) {
            throw ValidationException::withMessages(['acquisition_costs' => 'Não há base positiva para ratear. Utilize o rateio manual.']);
        }
        $allocations = [];
        $fractions = [];
        foreach ($weights as $id => $weight) {
            $exact = $total * $weight / $totalWeight;
            $allocations[$id] = (int) floor($exact);
            $fractions[$id] = $exact - floor($exact);
        }
        arsort($fractions);
        $remainder = $total - array_sum($allocations);
        foreach (array_keys($fractions) as $id) {
            if ($remainder-- <= 0) {
                break;
            }
            $allocations[$id]++;
        }

        return $allocations;
    }
}
