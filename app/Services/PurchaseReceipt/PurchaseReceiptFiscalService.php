<?php

namespace App\Services\PurchaseReceipt;

use App\Enum\FiscalDocument\OperationType;
use App\Models\AcquisitionCostAdjustment;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Models\ProductStock;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptAllocation;
use App\Models\PurchaseReceiptItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Access\CompanyAuthorization;
use App\Services\Access\RoleRecordScope;
use App\Services\Access\UserAccessService;
use App\Services\Audit\AuditRecorder;
use App\Services\FiscalDocument\AcquisitionCostService;
use App\Services\FiscalDocument\AdditionalAcquisitionCostService;
use App\Services\StockMovement\Actions\ApplyMovementToProductStockAction;
use App\Services\StockMovement\Actions\PrepareStockMovementDataAction;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PurchaseReceiptFiscalService
{
    public function summary(FiscalDocument $document, ?array $costData = null): string
    {
        try {
            $costs = app(AcquisitionCostService::class)->preview($document, $costData);
            $lines = [];
            $provisionalState = [];
            $linksByItem = $document->receiptAllocations()->with([
                'receiptItem.stockMovement',
                'receiptItem.allocations' => fn ($query) => $query->withoutGlobalScope(RoleRecordScope::class)->whereNotNull('processed_at'),
            ])->orderBy('id')->get()->groupBy('fiscal_document_item_id');
            foreach ($document->items as $item) {
                $links = $linksByItem->get($item->id, collect());
                if ($links->isEmpty() && ! $item->product?->has_stock_control) {
                    continue;
                }
                $provisional = 0;
                foreach ($links as $link) {
                    if ($link->processed_at) {
                        $provisional += (float) $link->provisional_amount;

                        continue;
                    }
                    $receiptItem = $link->receiptItem;
                    if (! isset($provisionalState[$receiptItem->id])) {
                        $processed = $receiptItem->allocations;
                        $provisionalState[$receiptItem->id] = ['quantity' => $processed->sum('base_quantity'), 'amount' => $processed->sum('provisional_amount')];
                    }
                    $state = &$provisionalState[$receiptItem->id];
                    $state['quantity'] += (float) $link->base_quantity;
                    $cumulative = round((float) $receiptItem->stockMovement->additional_info['acquisition_cost']['total']
                        * $state['quantity'] / (float) $receiptItem->base_quantity, 2);
                    $provisional += round($cumulative - $state['amount'], 2);
                    $state['amount'] = $cumulative;
                    unset($state);
                }
                $lines[] = sprintf('Item %s — %s: nota %s / vinculado %s %s. Custo recebido R$ %s; custo fiscal R$ %s; diferença R$ %s.',
                    $item->item_number, $item->description, $this->baseQuantity($item), $links->sum('base_quantity'), $item->product?->unit?->value,
                    number_format($provisional, 2, ',', '.'), number_format($costs[$item->id]['total'], 2, ',', '.'), number_format($costs[$item->id]['total'] - $provisional, 2, ',', '.'));
            }

            return implode("\n", $lines).' A quantidade de estoque já recebida será preservada. O ajuste separará o custo ainda em estoque da parcela já consumida.';
        } catch (\Throwable $e) {
            return 'Regularize a conciliação antes de confirmar: '.$e->getMessage();
        }
    }

    public function canLink(FiscalDocument $document, User $user, Company $company): bool
    {
        $access = app(CompanyAuthorization::class);

        return (int) $document->company_id === (int) $company->id && ! $document->confirmed && ! $document->canceled
            && $document->isNfe() && $document->operation_type === OperationType::ENTRADA
            && ! $document->isOperationalHistory()
            && app(UserAccessService::class)->allows($user, $company, 'fiscal_documents.update')
            && app(UserAccessService::class)->allows($user, $company, 'purchase_receipts.view')
            && (! $access->requiresRoleAuthorization($user, $company) || $access->allowsRecord($user, $company, 'fiscal_documents.update', $document));
    }

    /** Quantities are always expressed in the product's base unit. Pending links reserve them. */
    public function sync(FiscalDocument $document, array $rows, User $user, Company $company): void
    {
        abort_unless($this->canLink($document, $user, $company), 403);
        $data = Validator::make(['allocations' => $rows], [
            'allocations' => ['present', 'array'],
            'allocations.*.purchase_receipt_item_id' => ['required', 'integer'],
            'allocations.*.fiscal_document_item_id' => ['required', 'integer'],
            'allocations.*.base_quantity' => ['required', 'numeric', 'min:0.001', 'decimal:0,3'],
        ])->validate();
        DB::transaction(function () use ($document, $data, $user, $company): void {
            $document = FiscalDocument::where('company_id', $company->id)->lockForUpdate()->findOrFail($document->id);
            abort_unless($this->canLink($document, $user, $company), 403);
            $existing = $document->receiptAllocations()->withoutGlobalScope(RoleRecordScope::class)->get();
            $this->ensure(! $existing->contains(fn ($link) => $link->processed_at !== null), 'Vínculos já processados não podem ser alterados.');
            $ids = collect($data['allocations'])->pluck('purchase_receipt_item_id')->merge($existing->pluck('purchase_receipt_item_id'))->unique()->sort()->values();
            $receiptIds = PurchaseReceiptItem::withoutGlobalScope(RoleRecordScope::class)->whereIn('id', $ids)->pluck('purchase_receipt_id');
            PurchaseReceipt::withoutGlobalScope(RoleRecordScope::class)->whereIn('id', $receiptIds)->orderBy('id')->lockForUpdate()->get();
            $items = PurchaseReceiptItem::whereHas('receipt', fn ($query) => $query->where('company_id', $company->id))
                ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $document->receiptAllocations()->delete();
            $seen = [];
            foreach ($data['allocations'] as $row) {
                $item = $items->get($row['purchase_receipt_item_id']);
                $fiscalItem = $document->items()->lockForUpdate()->findOrFail($row['fiscal_document_item_id']);
                $this->ensure($item !== null, 'Ordem de compra indisponível nesta empresa ou no seu escopo de acesso.');
                $receipt = $item->receipt;
                $this->ensure((int) $receipt->supplier_id === (int) $document->customer_id && $receipt->confirmed_at && $receipt->status !== 'canceled', 'A ordem de compra deve estar confirmada e pertencer ao mesmo fornecedor.');
                $this->ensure((int) $item->product_id === (int) $fiscalItem->product_id, 'Produtos da ordem de compra e da nota devem corresponder.');
                $this->ensure($item->base_unit === $fiscalItem->product?->unit?->value, 'Unidade base alterada. Regularize as unidades antes de vincular.');
                $key = $item->id.':'.$fiscalItem->id;
                $this->ensure(! isset($seen[$key]), 'Agrupe as quantidades do mesmo item da ordem de compra e item fiscal em uma única linha.');
                $seen[$key] = true;
                $this->ensure((float) $row['base_quantity'] <= $item->remainingQuantity(lock: true) + 0.00001, 'Quantidade superior ao saldo pendente da ordem de compra.');
                $document->receiptAllocations()->create(Arr::only($row, ['purchase_receipt_item_id', 'fiscal_document_item_id', 'base_quantity']));
            }
            foreach ($document->items()->with('product')->lockForUpdate()->get() as $fiscalItem) {
                $linked = (float) $document->receiptAllocations()->where('fiscal_document_item_id', $fiscalItem->id)->sum('base_quantity');
                if ($linked > 0) {
                    $this->ensure($linked <= $this->baseQuantity($fiscalItem) + 0.00001, 'Quantidade vinculada superior à quantidade da nota.');
                }
            }
            app(AuditRecorder::class)->recordModelEvent($document, 'purchase_receipt.links_saved', 'Ordens de compra vinculadas à nota de entrada', actorUserId: $user->id, metadata: ['allocations' => $data['allocations']]);
        });
    }

    public function baseQuantity(FiscalDocumentItem $item): float
    {
        $product = $item->product;
        $this->ensure($product !== null, 'Vincule os produtos da nota antes de conciliar as ordens de compra.');
        if ((float) $item->taxable_quantity > 0 && filled($item->taxable_unit)) {
            $this->ensure($item->taxable_unit === $product->unit->value, 'A unidade tributável deve corresponder à unidade base do estoque.');

            return round((float) $item->taxable_quantity, 3);
        }
        $snapshot = app(PrepareStockMovementDataAction::class)->execute([
            'product_id' => $item->product_id, 'operational_unit' => $item->unit_of_measure ?: $product->unit->value, 'quantity' => $item->quantity,
        ]);

        return (float) $snapshot['base_quantity'];
    }

    /** Called inside fiscal confirmation's transaction, before any new stock entry. */
    public function process(FiscalDocument $document, int $userId): bool
    {
        return DB::transaction(function () use ($document, $userId): bool {
            $document = FiscalDocument::lockForUpdate()->findOrFail($document->id);
            $links = $document->receiptAllocations()->withoutGlobalScope(RoleRecordScope::class)->orderBy('id')->get();
            if ($links->isEmpty()) {
                return false;
            }
            $this->ensure(! $document->canceled && ! $document->isOperationalHistory(), 'Nota cancelada ou histórica não pode processar ordens de compra.');
            $receiptIds = PurchaseReceiptItem::withoutGlobalScope(RoleRecordScope::class)->whereIn('id', $links->pluck('purchase_receipt_item_id'))->pluck('purchase_receipt_id');
            PurchaseReceipt::withoutGlobalScope(RoleRecordScope::class)->whereIn('id', $receiptIds)->orderBy('id')->lockForUpdate()->get();
            $receiptItems = PurchaseReceiptItem::withoutGlobalScope(RoleRecordScope::class)->whereIn('id', $links->pluck('purchase_receipt_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $document->setRelation('items', $document->items()->with('product')->lockForUpdate()->get());
            $costs = app(AcquisitionCostService::class)->preview($document);
            // With receipt links, every stock-controlled fiscal quantity must be explicitly reconciled.
            foreach ($document->items as $fiscalItem) {
                $this->ensure($fiscalItem->product !== null, 'Vincule os produtos da nota antes de confirmar.');
                $itemLinks = $links->where('fiscal_document_item_id', $fiscalItem->id);
                if ($itemLinks->isEmpty() && ! $fiscalItem->product?->has_stock_control) {
                    continue;
                }
                $this->ensure($fiscalItem->product && (int) $fiscalItem->product->company_id === (int) $document->company_id, 'Produto fiscal inválido para esta empresa.');
                $quantity = $this->baseQuantity($fiscalItem);
                $this->ensure($quantity > 0 && abs($itemLinks->sum('base_quantity') - $quantity) < 0.00001, 'Concilie toda a quantidade do item '.$fiscalItem->item_number.' com as ordens de compra antes de confirmar.');
                $allocatedAmount = 0;
                $allocatedQuantity = 0;
                foreach ($itemLinks as $link) {
                    $receiptItem = $receiptItems->get($link->purchase_receipt_item_id);
                    $receipt = PurchaseReceipt::withoutGlobalScope(RoleRecordScope::class)->findOrFail($receiptItem->purchase_receipt_id);
                    $this->ensure((int) $receipt->company_id === (int) $document->company_id && (int) $receipt->supplier_id === (int) $document->customer_id
                        && $receipt->confirmed_at && $receipt->status !== 'canceled'
                        && (int) $receiptItem->product_id === (int) $fiscalItem->product_id && $receiptItem->base_unit === $fiscalItem->product->unit->value, 'A ordem de compra não corresponde mais à empresa, fornecedor, produto ou unidade da nota.');
                    $this->ensure($receiptItem->remainingQuantity(lock: true) >= -0.00001, 'Ordem de compra com quantidade vinculada acima do saldo.');
                    $allocatedQuantity += (float) $link->base_quantity;
                    $fiscalAmount = round(round($costs[$fiscalItem->id]['total'] * $allocatedQuantity / $quantity, 2) - $allocatedAmount, 2);
                    $allocatedAmount += $fiscalAmount;
                    if ($link->processed_at) {
                        continue;
                    }
                    $this->reconcileCost($link, $receiptItem, $fiscalAmount, $document, $userId);
                }
            }
            $this->ensure($links->every(fn ($link) => $document->items->contains('id', $link->fiscal_document_item_id)), 'Vínculo com item fiscal inexistente.');
            foreach ($receiptIds->unique() as $receiptId) {
                $receipt = PurchaseReceipt::withoutGlobalScope(RoleRecordScope::class)->findOrFail($receiptId);
                $items = $receipt->items()->withoutGlobalScope(RoleRecordScope::class)->get();
                $total = $items->sum('base_quantity');
                $processed = PurchaseReceiptAllocation::withoutGlobalScope(RoleRecordScope::class)->whereIn('purchase_receipt_item_id', $items->pluck('id'))->whereNotNull('processed_at')->lockForUpdate()->get()->sum('base_quantity');
                // Derived state: fiscal operators need not edit the warehouse receipt itself.
                $receipt->forceFill(['status' => abs($total - $processed) < 0.00001 ? 'linked' : ($processed > 0 ? 'partial' : 'pending')])->saveQuietly();
            }

            return true;
        });
    }

    private function reconcileCost(PurchaseReceiptAllocation $link, PurchaseReceiptItem $item, float $fiscalAmount, FiscalDocument $document, int $userId): void
    {
        $entry = StockMovement::withoutGlobalScope(RoleRecordScope::class)->where('company_id', $document->company_id)->findOrFail($item->stock_movement_id);
        $stock = ProductStock::withoutGlobalScope(RoleRecordScope::class)->where('company_id', $document->company_id)->lockForUpdate()->findOrFail($entry->product_stock_id);
        $processed = $item->allocations()->withoutGlobalScope(RoleRecordScope::class)->whereNotNull('processed_at')->lockForUpdate()->get();
        $entryAmount = (float) $entry->additional_info['acquisition_cost']['total'];
        $provisional = round(round($entryAmount * ($processed->sum('base_quantity') + (float) $link->base_quantity) / (float) $item->base_quantity, 2)
            - $processed->sum('provisional_amount'), 2);
        $difference = round($fiscalAmount - $provisional, 2);
        $inventoryAmount = 0;
        $adjustment = null;
        if (abs($difference) >= 0.01) {
            [$inventoryAmount, $lastCostDelta] = app(AdditionalAcquisitionCostService::class)->retainedCost($stock, $entry, $difference);
            $adjustment = new StockMovement([
                'company_id' => $document->company_id, 'product_id' => $item->product_id, 'product_stock_id' => $stock->id,
                'type' => 'adjustment', 'quantity' => 0, 'base_quantity' => 0, 'operational_quantity' => 0,
                'base_unit' => $item->base_unit, 'operational_unit' => $item->base_unit, 'conversion_factor_snapshot' => 1,
                'unit_price' => 0, 'source_type' => 'purchase_receipt_item', 'source_id' => $item->id,
                'reason' => 'Conciliação de custo NF '.$document->document_number, 'created_by' => $userId,
                'additional_info' => ['operation' => 'additional_acquisition_cost', 'entry_movement_id' => $entry->id,
                    'fiscal_document_id' => $document->id, 'receipt_allocation_id' => $link->id,
                    'inventory_amount' => $inventoryAmount, 'consumed_amount' => round($difference - $inventoryAmount, 2), 'last_cost_delta' => $lastCostDelta],
            ]);
            $adjustment->saveQuietly();
            app(ApplyMovementToProductStockAction::class)->apply($stock, $adjustment);
            AcquisitionCostAdjustment::create([
                'company_id' => $document->company_id, 'fiscal_document_id' => $document->id, 'product_id' => $item->product_id,
                'entry_movement_id' => $entry->id, 'adjustment_movement_id' => $adjustment->id,
                'request_key' => (string) Str::uuid(), 'amount' => $difference,
                'inventory_amount' => $inventoryAmount, 'consumed_amount' => round($difference - $inventoryAmount, 2),
                'reason' => 'Conciliação de ordem de compra — vínculo #'.$link->id.' — NF '.$document->document_number, 'created_by' => $userId,
            ]);
        }
        $link->forceFill(['provisional_amount' => $provisional, 'fiscal_amount' => $fiscalAmount, 'cost_difference' => $difference,
            'inventory_amount' => $inventoryAmount, 'consumed_amount' => round($difference - $inventoryAmount, 2),
            'adjustment_movement_id' => $adjustment?->id, 'processed_at' => now()])->saveQuietly();
        app(AuditRecorder::class)->recordModelEvent($document, 'purchase_receipt.reconciled', 'Ordem de compra conciliada com a nota fiscal', actorUserId: $userId,
            metadata: ['allocation_id' => $link->id, 'base_quantity' => $link->base_quantity, 'cost_difference' => $difference, 'inventory_amount' => $inventoryAmount]);
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['allocations' => $message]);
        }
    }
}
