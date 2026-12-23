<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReceiptAllocation extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['processed_at' => 'datetime', 'base_quantity' => 'decimal:3'];

    public function receiptItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseReceiptItem::class, 'purchase_receipt_item_id');
    }

    public function fiscalDocument(): BelongsTo
    {
        return $this->belongsTo(FiscalDocument::class);
    }

    public function fiscalDocumentItem(): BelongsTo
    {
        return $this->belongsTo(FiscalDocumentItem::class);
    }
}
