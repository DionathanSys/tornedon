<?php

namespace App\Models;

use App\Enum\Tax\IbsCbsRegime;
use App\Enum\Tax\TaxRegime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FiscalRegimePeriod extends Model
{
    protected $fillable = ['tax_regime', 'ibs_cbs_regime', 'valid_from', 'valid_until', 'notes'];

    protected $casts = [
        'tax_regime' => TaxRegime::class,
        'ibs_cbs_regime' => IbsCbsRegime::class,
        'valid_from' => 'immutable_date:Y-m-d',
        'valid_until' => 'immutable_date:Y-m-d',
    ];

    public function fiscalProfile(): BelongsTo
    {
        return $this->belongsTo(FiscalProfile::class);
    }

    public function rates(): HasMany
    {
        return $this->hasMany(FiscalEffectiveRate::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
