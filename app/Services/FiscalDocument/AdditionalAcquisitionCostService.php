<?php

namespace App\Services\FiscalDocument;

use App\Models\AcquisitionCostAdjustment;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\PurchaseReceiptItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Access\CompanyAuthorization;
use App\Services\Access\RoleRecordScope;
use App\Services\Access\UserAccessService;
use App\Services\Product\ProductInventoryService;
use App\Services\StockMovement\Actions\ApplyMovementToProductStockAction;
use App\Services\StockMovement\Actions\CalculateStockMovementStateAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AdditionalAcquisitionCostService
{
    public function entries(FiscalDocument $document): Builder
    {
        return StockMovement::withoutGlobalScope(RoleRecordScope::class)->where('company_id', $document->company_id)->where('type', 'entry')
            ->where(fn ($query) => $query->where(fn ($query) => $query->where('source_type', 'fiscal_document')->where('source_id', $document->id))
                ->orWhereIn('id', PurchaseReceiptItem::withoutGlobalScope(RoleRecordScope::class)
                    ->whereIn('id', $document->receiptAllocations()->withoutGlobalScope(RoleRecordScope::class)->whereNotNull('processed_at')->select('purchase_receipt_item_id'))
                    ->select('stock_movement_id')));
    }

    public function canAdd(User $user, Company $company, FiscalDocument $document): bool
    {
        return (int) $document->company_id === (int) $company->id && $document->confirmed && ! $document->canceled && ! $document->isOperationalHistory()
            && app(ProductInventoryService::class)->canAdjustCosts($user, $company)
            && app(UserAccessService::class)->allows($user, $company, 'fiscal_documents.update')
            && (! app(CompanyAuthorization::class)->isManaged($user, $company)
                || app(CompanyAuthorization::class)->allowsRecord($user, $company, 'fiscal_documents.update', $document));
    }

    public function add(FiscalDocument $document, array $data, User $user, Company $company): AcquisitionCostAdjustment
    {
        abort_unless($this->canAdd($user, $company, $document), 403);
        $data = Validator::make($data, [
            'entry_movement_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'max:500'],
            'request_key' => ['required', 'uuid'],
        ])->validate();

        return DB::transaction(function () use ($document, $data, $user, $company): AcquisitionCostAdjustment {
            $document = FiscalDocument::where('company_id', $company->id)->lockForUpdate()->findOrFail($document->id);
            abort_unless($this->canAdd($user, $company, $document), 403);
            $entry = $this->entries($document)->findOrFail($data['entry_movement_id']);
            $product = Product::where('company_id', $company->id)->findOrFail($entry->product_id);
            app(ProductInventoryService::class)->authorize($product, $user, $company, 'products.update');
            $existing = AcquisitionCostAdjustment::where('company_id', $company->id)->where('request_key', $data['request_key'])->first();
            if ($existing) {
                if ((int) $existing->entry_movement_id !== (int) $entry->id || (int) $existing->fiscal_document_id !== (int) $document->id
                    || abs((float) $existing->amount - round((float) $data['amount'], 2)) > 0.001 || $existing->reason !== $data['reason']) {
                    throw ValidationException::withMessages(['request_key' => 'Esta solicitação já foi utilizada com outros dados.']);
                }

                return $existing;
            }
            $stock = ProductStock::where('company_id', $company->id)->lockForUpdate()->findOrFail($entry->product_stock_id);
            $amount = round((float) $data['amount'], 2);
            [$inventoryAmount, $lastCostDelta] = $this->retainedCost($stock, $entry, $amount);
            $before = $stock->only(['average_cost', 'last_cost']);
            $movement = new StockMovement([
                'company_id' => $company->id, 'product_id' => $product->id, 'product_stock_id' => $stock->id,
                'type' => 'adjustment', 'quantity' => 0, 'base_quantity' => 0, 'operational_quantity' => 0,
                'base_unit' => $product->unit->value, 'operational_unit' => $product->unit->value,
                'conversion_factor_snapshot' => 1, 'unit_price' => 0, 'source_type' => 'fiscal_document', 'source_id' => $document->id,
                'reason' => $data['reason'], 'created_by' => $user->id,
                'additional_info' => ['operation' => 'additional_acquisition_cost', 'entry_movement_id' => $entry->id,
                    'inventory_amount' => $inventoryAmount, 'consumed_amount' => round($amount - $inventoryAmount, 2),
                    'last_cost_delta' => $lastCostDelta],
            ]);
            $movement->saveQuietly();
            app(ApplyMovementToProductStockAction::class)->apply($stock, $movement);
            $adjustment = AcquisitionCostAdjustment::create([
                'company_id' => $company->id, 'fiscal_document_id' => $document->id, 'product_id' => $product->id,
                'entry_movement_id' => $entry->id, 'adjustment_movement_id' => $movement->id,
                'request_key' => $data['request_key'], 'amount' => $amount, 'inventory_amount' => $inventoryAmount,
                'consumed_amount' => round($amount - $inventoryAmount, 2), 'reason' => $data['reason'], 'created_by' => $user->id,
            ]);
            app(ProductInventoryService::class)->record($product, 'product.acquisition_cost.added', 'Custo complementar de aquisição', $before,
                $stock->only(['average_cost', 'last_cost']), $user, ['adjustment_id' => $adjustment->id, 'amount' => $amount, 'inventory_amount' => $inventoryAmount, 'consumed_amount' => $adjustment->consumed_amount]);

            return $adjustment;
        });
    }

    /** Simula o complemento na entrada original para medir a parcela ainda retida pela média móvel. */
    public function retainedCost(ProductStock $stock, StockMovement $entry, float $amount): array
    {
        $calculator = app(CalculateStockMovementStateAction::class);
        $actual = $stock->additional_info['movement_opening_snapshot'] ?? $calculator->emptyState();
        $costDelta = 0.0;
        $lastCostDelta = 0.0;
        $found = false;
        $movements = StockMovement::withoutGlobalScope(RoleRecordScope::class)->where('company_id', $stock->company_id)
            ->where('product_stock_id', $stock->id)->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($movements as $movement) {
            $previousQuantity = $actual['quantity_total'];
            $actual = $calculator->calculate($actual, $movement);
            if ($movement->id === $entry->id) {
                $found = true;
                $lastCostDelta = $amount / $movement->resolvedBaseQuantity();
                $costDelta = $previousQuantity <= 0 || $actual['quantity_total'] <= 0
                    ? $lastCostDelta : $amount / $actual['quantity_total'];
            } elseif ($found && $movement->isAdministrativeCostAdjustment()) {
                $costDelta = $lastCostDelta = 0;
            } elseif ($found && ($movement->type->isInbound() || ($movement->type->value === 'adjustment' && $movement->resolvedBaseQuantity() > 0))
                && ((float) $movement->unit_price > 0 || isset($movement->additional_info['acquisition_cost']))) {
                $costDelta = $previousQuantity <= 0 || $actual['quantity_total'] <= 0 ? 0 : $costDelta * $previousQuantity / $actual['quantity_total'];
                $lastCostDelta = 0;
            }
        }
        if (! $found || abs((float) $stock->quantity_total - $actual['quantity_total']) > 0.001
            || abs((float) $stock->average_cost - $actual['average_cost']) > 0.001) {
            throw ValidationException::withMessages(['amount' => 'Reconcilie o histórico de estoque antes de adicionar custos a esta entrada.']);
        }
        $retained = round(max(0, $actual['quantity_total']) * $costDelta, 2);

        return [$amount >= 0 ? min($amount, max(0, $retained)) : max($amount, min(0, $retained)), round($lastCostDelta, 4)];
    }
}
