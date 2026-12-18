<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Models\Concerns\HasInvoiceDiscount;
use App\Models\Concerns\ProtectsInvoicedItem;
use App\Services\Product\ProductPricingService;
use App\Services\Product\ProductUnitConversionService;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RequisitionItem extends Model
{
    use HasInvoiceDiscount;
    use ProtectsInvoicedItem;

    protected static function booted(): void
    {
        static::saving(function (self $item): void {
            if (($item->stock_consumed ?? false) === false) {
                $item->stock_consumed_at = null;
            }
            if (! $item->exists || $item->isDirty('product_id')) {
                $requisition = $item->requisition()->firstOrFail();
                $product = Product::where('company_id', $requisition->company_id)->find($item->product_id);
                $item->pricing_snapshot = $product ? [
                    'version' => 1,
                    'estimated' => true,
                    'captured_at' => now()->toIso8601String(),
                    'settings' => app(ProductPricingService::class)->settings($product, $requisition->sale_date?->toDateString()),
                ] : null;
            } elseif ($item->isDirty('pricing_snapshot')) {
                // Configurações atuais nunca reescrevem a regra de uma venda anterior.
                $item->pricing_snapshot = $item->getOriginal('pricing_snapshot');
            }
        });
    }

    protected $fillable = [
        'requisition_id',
        'product_id',
        'unit_of_measure',
        'quantity',
        'quantity_in_base_unit',
        'conversion_factor_snapshot',
        'unit_price',
        'unit_cost',
        'discount_percentage',
        'discount_amount',
        'invoice_discount_amount',
        'invoice_discount_share_percentage',
        'stock_consumed',
        'stock_consumed_at',
        'stock_control_snapshot',
        'commission_percentage',
        'observations',
        'additional_info',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'quantity_in_base_unit' => 'decimal:8',
        'conversion_factor_snapshot' => 'decimal:8',
        'unit_price' => MoneyCast::class,
        'gross_amount' => MoneyCast::class,
        'total_amount' => MoneyCast::class,
        'unit_cost' => MoneyCast::class,
        'discount_percentage' => 'decimal:2',
        'discount_amount' => MoneyCast::class,
        'invoice_discount_amount' => MoneyCast::class,
        'invoice_discount_share_percentage' => 'decimal:6',
        'stock_consumed' => 'boolean',
        'stock_control_snapshot' => 'boolean',
        'stock_consumed_at' => 'datetime',
        'commission_percentage' => 'decimal:2',
        'additional_info' => 'array',
        'pricing_snapshot' => 'array',
    ];

    public function requisition(): BelongsTo
    {
        return $this->belongsTo(Requisition::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productStock(): BelongsTo
    {
        return $this->belongsTo(ProductStock::class, 'product_id', 'product_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    protected function grossAmount(): Attribute
    {
        return Attribute::make(
            get: fn ($value, array $attributes): float => round(
                array_key_exists('gross_amount', $attributes)
                    ? ((float) $attributes['gross_amount']) / 100
                    : ((float) ($this->quantity ?? 0) * (float) ($this->unit_price ?? 0)),
                2
            ),
        );
    }

    public function resolvedBaseQuantity(): float
    {
        if ($this->quantity_in_base_unit !== null) {
            return (float) $this->quantity_in_base_unit;
        }

        $product = $this->relationLoaded('product') ? $this->product : $this->product()->first();

        if ($product) {
            return app(ProductUnitConversionService::class)
                ->convertToBase($product, (string) ($this->unit_of_measure ?? $product->unit?->value), (float) ($this->quantity ?? 0))
                ->baseQuantity;
        }

        return (float) ($this->quantity ?? 0);
    }
}
