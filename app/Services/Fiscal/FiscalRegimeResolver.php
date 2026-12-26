<?php

namespace App\Services\Fiscal;

use App\Models\Company;
use App\Models\FiscalRegimePeriod;
use DateTimeInterface;

final class FiscalRegimeResolver
{
    // Nunca inferir uma vigência histórica a partir do perfil atual.
    public function resolve(Company $company, DateTimeInterface $date): ?FiscalRegimePeriod
    {
        $day = $date->format('Y-m-d');

        return FiscalRegimePeriod::whereBelongsTo($company)
            ->where('valid_from', '<=', $day)
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $day))
            ->first();
    }
}
