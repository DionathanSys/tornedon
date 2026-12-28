<?php

namespace App\Services\PurchaseReceipt;

use App\Models\Company;
use App\Models\CompanyPartner;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\PurchaseReceipt;
use App\Models\User;
use App\Services\Access\CompanyAuthorization;
use App\Services\Access\UserAccessService;
use App\Services\Audit\AuditRecorder;
use App\Services\Product\ProductUnitConversionService;
use App\Services\StockMovement\StockMovementService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PurchaseReceiptService
{
    public function authorize(User $user, Company $company, string $permission, ?PurchaseReceipt $receipt = null): void
    {
        abort_unless($this->allows($user, $company, $permission, $receipt), 403);
    }

    public function allows(User $user, Company $company, string $permission, ?PurchaseReceipt $receipt = null): bool
    {
        $access = app(CompanyAuthorization::class);

        return $user->isActive() && $company->is_active
            && app(UserAccessService::class)->allows($user, $company, $permission)
            && (! $receipt || ((int) $receipt->company_id === (int) $company->id
                && (! $access->requiresRoleAuthorization($user, $company) || $access->allowsRecord($user, $company, $permission, $receipt))));
    }

    public function save(array $data, User $user, Company $company, ?PurchaseReceipt $receipt = null): PurchaseReceipt
    {
        $this->authorize($user, $company, $receipt ? 'purchase_receipts.update' : 'purchase_receipts.create', $receipt);
        $data = Validator::make($data, [
            'supplier_id' => ['required', 'integer'],
            'order_number' => ['required', 'string', 'max:100'],
            'received_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.operational_unit' => ['required', 'string', 'max:6'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'decimal:0,3'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
        ])->validate();

        return DB::transaction(function () use ($data, $user, $company, $receipt): PurchaseReceipt {
            if ($receipt) {
                $receipt = PurchaseReceipt::where('company_id', $company->id)->lockForUpdate()->findOrFail($receipt->id);
                $this->authorize($user, $company, 'purchase_receipts.update', $receipt);
                $this->ensure($receipt->status === 'draft', 'Somente rascunhos podem ser editados.');
            }
            $supplier = CompanyPartner::where('company_id', $company->id)->where('partner_id', $data['supplier_id'])->where('is_active', true)->first();
            $this->ensure($supplier && in_array('supplier', $supplier->type ?? [], true), 'Selecione um fornecedor ativo desta empresa.');
            foreach ($data['items'] as $item) {
                $product = Product::where('company_id', $company->id)->findOrFail($item['product_id']);
                $this->ensure($product->has_stock_control && $product->is_active, 'Selecione produtos ativos com controle de estoque.');
                app(ProductUnitConversionService::class)->convertToBase($product, $item['operational_unit'], (float) $item['quantity']);
            }
            $attributes = array_diff_key($data, ['items' => true]);
            if ($receipt) {
                $receipt->update($attributes);
                $receipt->items()->delete();
            } else {
                $receipt = PurchaseReceipt::create([...$attributes, 'company_id' => $company->id, 'created_by' => $user->id, 'status' => 'draft']);
            }
            $receipt->items()->createMany(array_values(array_map(
                fn (array $item): array => Arr::only($item, ['product_id', 'operational_unit', 'quantity', 'unit_price']),
                $data['items'],
            )));
            $this->audit($receipt, 'saved', 'Ordem de compra salva', $user);

            return $receipt->fresh('items');
        });
    }

    public function confirm(PurchaseReceipt $receipt, User $user, Company $company): void
    {
        $this->authorize($user, $company, 'purchase_receipts.approve', $receipt);
        $this->authorize($user, $company, 'stock_movements.create');
        DB::transaction(function () use ($receipt, $user, $company): void {
            $receipt = PurchaseReceipt::where('company_id', $company->id)->lockForUpdate()->findOrFail($receipt->id);
            $this->authorize($user, $company, 'purchase_receipts.approve', $receipt);
            if ($receipt->confirmed_at && $receipt->status !== 'canceled') {
                return;
            }
            $this->ensure($receipt->status === 'draft' && $receipt->items()->exists(), 'Ordem de compra sem itens ou já cancelada.');
            foreach ($receipt->items()->orderBy('product_id')->lockForUpdate()->get() as $item) {
                $product = Product::where('company_id', $company->id)->findOrFail($item->product_id);
                $this->ensure($product->has_stock_control && $product->is_active, 'Produto sem controle de estoque ou inativo.');
                $stock = ProductStock::where('company_id', $company->id)->where('product_id', $product->id)->firstOrFail();
                $service = app(StockMovementService::class);
                $total = $item::subtotal($item->quantity, $item->unit_price);
                $movement = $service->create([
                    'company_id' => $company->id, 'product_id' => $product->id, 'product_stock_id' => $stock->id,
                    'type' => 'entry', 'operational_unit' => $item->operational_unit, 'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price, 'source_type' => 'purchase_receipt_item', 'source_id' => $item->id,
                    'reason' => 'Recebimento OC '.$receipt->order_number.' — aguardando NF',
                    'additional_info' => ['acquisition_cost' => ['gross' => $total, 'total' => $total], 'purchase_receipt_id' => $receipt->id],
                ], $user->id);
                $this->ensure($movement !== null && ! $service->hasError(), $service->getMessageUser() ?: 'Falha ao registrar entrada.');
                $item->update(['stock_movement_id' => $movement->id, 'base_quantity' => $movement->resolvedBaseQuantity(), 'base_unit' => $movement->base_unit]);
            }
            $receipt->update(['status' => 'pending', 'confirmed_at' => now(), 'confirmed_by' => $user->id]);
            $this->audit($receipt, 'confirmed', 'Ordem de compra confirmada com entrada no estoque e sem financeiro', $user);
        });
    }

    public function cancel(PurchaseReceipt $receipt, string $reason, User $user, Company $company): void
    {
        $this->authorize($user, $company, 'purchase_receipts.cancel', $receipt);
        $reason = Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:500']])->validate()['reason'];
        DB::transaction(function () use ($receipt, $reason, $user, $company): void {
            $receipt = PurchaseReceipt::where('company_id', $company->id)->lockForUpdate()->findOrFail($receipt->id);
            $this->authorize($user, $company, 'purchase_receipts.cancel', $receipt);
            if ($receipt->status === 'canceled') {
                return;
            }
            foreach ($receipt->items()->orderBy('product_id')->lockForUpdate()->get() as $item) {
                $this->ensure($item->allocations()->withoutGlobalScopes()->lockForUpdate()->get()->isEmpty(), 'Remova os vínculos fiscais pendentes. Ordens de compra faturadas exigem devolução pela nota.');
                if (! $item->stock_movement_id) {
                    continue;
                }
                $this->authorize($user, $company, 'stock_movements.create');
                $stock = ProductStock::where('company_id', $company->id)->where('product_id', $item->product_id)->lockForUpdate()->firstOrFail();
                $this->ensure((float) $stock->quantity_available >= (float) $item->base_quantity, 'Saldo disponível insuficiente para cancelar a ordem de compra.');
                $service = app(StockMovementService::class);
                $movement = $service->create([
                    'company_id' => $company->id, 'product_id' => $item->product_id, 'product_stock_id' => $stock->id,
                    'type' => 'exit', 'quantity' => $item->base_quantity, 'operational_unit' => $item->base_unit, 'unit_price' => 0,
                    'source_type' => 'purchase_receipt', 'source_id' => $receipt->id, 'reason' => 'Cancelamento OC '.$receipt->order_number.': '.$reason,
                    'additional_info' => ['reversal_of_id' => $item->stock_movement_id],
                ], $user->id);
                $this->ensure($movement !== null && ! $service->hasError(), $service->getMessageUser() ?: 'Falha ao cancelar entrada.');
                $item->update(['reversal_movement_id' => $movement->id]);
            }
            $receipt->update(['status' => 'canceled', 'canceled_at' => now(), 'canceled_by' => $user->id, 'cancellation_reason' => $reason]);
            $this->audit($receipt, 'canceled', 'Ordem de compra cancelada com movimento compensatório', $user);
        });
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['receipt' => $message]);
        }
    }

    private function audit(PurchaseReceipt $receipt, string $event, string $summary, User $user): void
    {
        app(AuditRecorder::class)->recordModelEvent($receipt, 'purchase_receipt.'.$event, $summary, actorUserId: $user->id);
    }
}
