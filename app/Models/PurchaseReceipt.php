<?php

namespace App\Models;

use App\Enums\AttachmentType;
use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseReceipt extends Model
{
    use HasAttachments;

    protected $guarded = ['id'];

    protected $casts = ['received_at' => 'date', 'confirmed_at' => 'datetime', 'canceled_at' => 'datetime'];

    public function allowedAttachmentTypes(): array
    {
        return [AttachmentType::GENERIC->value];
    }

    protected static function booted(): void
    {
        static::updating(function (self $receipt): void {
            if ($receipt->isDirty(['company_id', 'created_by'])
                || ($receipt->getOriginal('confirmed_at') && $receipt->isDirty(['supplier_id', 'order_number', 'received_at', 'notes']))) {
                throw new \LogicException('A ordem de compra confirmada é imutável. Utilize o cancelamento ou a devolução fiscal.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Utilize o cancelamento para preservar o histórico da ordem de compra.'));
    }

    public const STATUSES = [
        'draft' => 'Rascunho',
        'pending' => 'Aguardando NF',
        'partial' => 'Parcialmente vinculada',
        'linked' => 'Vinculada à NF',
        'canceled' => 'Cancelada',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'supplier_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReceiptItem::class);
    }
}
