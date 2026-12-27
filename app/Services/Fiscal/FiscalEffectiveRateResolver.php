<?php

namespace App\Services\Fiscal;

use App\Models\Company;
use App\Models\FiscalEffectiveRate;
use DateTimeInterface;

final class FiscalEffectiveRateResolver
{
    public function __construct(private FiscalRegimeResolver $regimes) {}

    public function resolve(Company $company, int $categoryId, DateTimeInterface $date): ?FiscalEffectiveRate
    {
        $period = $this->regimes->resolve($company, $date);
        if (! $period) {
            return null;
        }

        $day = $date->format('Y-m-d');

        return $period->rates()->whereBelongsTo($company)
            ->where('fiscal_revenue_category_id', $categoryId)
            ->whereHas('category', fn ($query) => $query->whereBelongsTo($company)->where('is_active', true))
            ->where('valid_from', '<=', $day)
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $day))
            ->first();
    }
}
