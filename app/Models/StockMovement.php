<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Enum\StockMovement\Type;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class StockMovement extends Model
{
    protected static function booted(): void
    {
        $protect = function (self $movement): void {
            if (in_array($movement->getRawOriginal('source_type'), ['purchase_receipt', 'purchase_receipt_item'], true)) {
                throw new \LogicException('Movimento de ordem de compra não pode ser alterado ou excluído. Utilize o cancelamento rastreado da ordem de compra.');
            }
            if (isset($movement->getOriginal('additional_info')['acquisition_cost']) && $movement->isDirty([
                'company_id', 'product_id', 'product_stock_id', 'type', 'quantity', 'base_quantity', 'operational_quantity',
                'operational_unit', 'base_unit', 'conversion_factor_snapshot', 'unit_price', 'additional_info', 'source_type', 'source_id',
            ])) {
                throw new \LogicException('Esta entrada possui composição de custos registrada. Utilize um ajuste de custos ou movimento compensatório.');
            }
            if (AcquisitionCostAdjustment::where('entry_movement_id', $movement->id)->exists()) {
                throw new \LogicException('Entrada com complemento de custo vinculado não pode ser alterada ou excluída.');
            }
            if (($movement->additional_info['operation'] ?? null) === 'additional_acquisition_cost'
                || ($movement->getOriginal('additional_info')['operation'] ?? null) === 'additional_acquisition_cost') {
                throw new \LogicException('Complementos de custo de aquisição não podem ser alterados ou excluídos.');
            }
            if ($movement->isAdministrativeCostAdjustment()
                || ($movement->getOriginal('additional_info')['operation'] ?? null) === 'administrative_cost_adjustment') {
                throw new \LogicException('Ajuste administrativo de custos não pode ser alterado/excluído. Registre um novo ajuste de custos.');
            }
            if (FiscalStockEffect::where('stock_movement_id', $movement->id)
                ->where(fn ($query) => $query->whereNotNull('processed_at')->orWhereNotNull('snapshot->legacy_movement_id'))->exists()) {
                throw new \LogicException('Saída vinculada à NF autorizada ou recuperada para reaproveitamento fiscal não pode ser alterada/excluída. Utilize um movimento compensatório rastreado.');
            }
        };
        static::updating($protect);
        static::deleting($protect);
    }

    protected $fillable = [
        'product_stock_id',
        'product_id',
        'company_id',
        'type',
        'operational_unit',
        'operational_quantity',
        'base_unit',
        'base_quantity',
        'conversion_factor_snapshot',
        'quantity',
        'unit_price',
        'total_amount',
        'reason',
        'observations',
        'source_type',
        'source_id',
        'additional_info',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'type' => Type::class,
        'operational_quantity' => 'decimal:3',
        'base_quantity' => 'decimal:3',
        'conversion_factor_snapshot' => 'decimal:8',
        'quantity' => 'decimal:3',
        'unit_price' => MoneyCast::class,
        'total_amount' => MoneyCast::class,
        'additional_info' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function productStock(): BelongsTo
    {
        return $this->belongsTo(ProductStock::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Entidade de origem que gerou esta movimentação (ex: Requisition, Quote, ServiceOrder).
     * Usa morph map registrado em AppServiceProvider para aliases curtos (ex: 'requisition').
     */
    public function source(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'source_type', 'source_id');
    }

    public function resolvedBaseQuantity(): float
    {
        return (float) ($this->base_quantity ?? $this->quantity ?? 0);
    }

    public function isAdministrativeCostAdjustment(): bool
    {
        return $this->type === Type::ADJUSTMENT
            && $this->resolvedBaseQuantity() === 0.0
            && ($this->additional_info['operation'] ?? null) === 'administrative_cost_adjustment';
    }

    public function resolvedOperationalQuantity(): float
    {
        return (float) ($this->operational_quantity ?? $this->quantity ?? 0);
    }
}
