<?php

namespace App\Models;

use App\Services\Access\RoleRecordScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseReceiptItem extends Model
{
    public static function subtotal(mixed $quantity, mixed $unitPrice): float
    {
        return round((float) $quantity * (float) $unitPrice, 2);
    }

    protected $guarded = ['id'];

    protected $casts = ['quantity' => 'decimal:3', 'unit_price' => 'decimal:4', 'base_quantity' => 'decimal:3'];

    protected static function booted(): void
    {
        static::updating(function (self $item): void {
            if ($item->getOriginal('stock_movement_id') && $item->isDirty([
                'purchase_receipt_id', 'product_id', 'operational_unit', 'quantity', 'unit_price', 'base_quantity', 'base_unit', 'stock_movement_id',
            ])) {
                throw new \LogicException('Itens de ordem de compra confirmada não podem ser alterados.');
            }
        });
        static::deleting(function (self $item): void {
            if ($item->stock_movement_id) {
                throw new \LogicException('Itens recebidos não podem ser excluídos.');
            }
        });
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(PurchaseReceipt::class, 'purchase_receipt_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PurchaseReceiptAllocation::class);
    }

    public function remainingQuantity(?int $exceptDocumentId = null, bool $lock = false): float
    {
        return round((float) $this->base_quantity - (float) $this->allocations()
            ->withoutGlobalScope(RoleRecordScope::class)
            ->when($exceptDocumentId, fn ($query) => $query->where('fiscal_document_id', '!=', $exceptDocumentId))
            ->when($lock, fn ($query) => $query->lockForUpdate())->get()->sum('base_quantity'), 3);
    }
}
