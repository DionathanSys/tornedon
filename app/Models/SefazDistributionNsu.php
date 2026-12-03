<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SefazDistributionNsu extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['query_requested_at' => 'datetime', 'queried_at' => 'datetime'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(SefazDistributionDocument::class, 'sefaz_distribution_document_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(SefazDistributionReceipt::class);
    }
}
