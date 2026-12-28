<?php

namespace App\Filament\Filters;

use App\Services\Fiscal\FiscalCompanyPreparationService;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder;

final class FiscalPendingFilter
{
    public static function make(string $type): Filter
    {
        return Filter::make('fiscal_pending')
            ->visible(fn () => Filament::getCurrentPanel()->getId() === 'admin'
                && app(FiscalCompanyPreparationService::class)->canInspect(Filament::getTenant(), Filament::auth()->user()))
            ->schema([DatePicker::make('date')->label('Enquadramento pendente em')->minDate('2027-01-01')])
            ->indicateUsing(fn (array $data) => filled($data['date'] ?? null)
                ? ['date' => 'Enquadramento pendente em '.implode('/', array_reverse(explode('-', $data['date'])))] : [])
            ->query(function (Builder $query, array $data) use ($type) {
                if (blank($data['date'] ?? null)) {
                    return $query;
                }

                $ids = app(FiscalCompanyPreparationService::class)->pendingIds(
                    Filament::getTenant(), Filament::auth()->user(), $data['date'], $type,
                );

                return $query->whereKey($ids);
            });
    }
}
