<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FiscalRevenueCategory extends Model
{
    protected $fillable = ['code', 'name', 'item_type', 'activity_type', 'activity_scope', 'simples_annex', 'simples_activity_code', 'description', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function rates(): HasMany
    {
        return $this->hasMany(FiscalEffectiveRate::class);
    }
}
