<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FiscalEffectiveRate extends Model
{
    public const PERCENTAGES = [
        'ibs_rate' => 'IBS total', 'ibs_state_rate' => 'IBS estadual', 'ibs_city_rate' => 'IBS municipal',
        'cbs_rate' => 'CBS', 'icms_rate' => 'ICMS', 'iss_rate' => 'ISS',
    ];

    protected $fillable = ['reference_period', 'valid_from', 'valid_until', 'notes', 'ibs_rate', 'ibs_state_rate', 'ibs_city_rate', 'cbs_rate', 'icms_rate', 'iss_rate'];

    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_date:Y-m-d',
            'valid_until' => 'immutable_date:Y-m-d',
            ...array_fill_keys(array_keys(self::PERCENTAGES), 'decimal:4'),
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FiscalRevenueCategory::class, 'fiscal_revenue_category_id');
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(FiscalRegimePeriod::class, 'fiscal_regime_period_id');
    }
}
