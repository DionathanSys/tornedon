<?php

namespace App\Filament\Support\Actions;

use App\Filament\Schemas\FiscalRevenueFields;
use App\Services\Fiscal\FiscalRevenueAssignmentService;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;

final class AssignFiscalRevenueCategoryAction
{
    public static function make(string $type): BulkAction
    {
        return BulkAction::make('assignFiscalRevenueCategory')->label('Alterar enquadramento fiscal')
            ->visible(fn () => app(FiscalRevenueAssignmentService::class)->canManage(Filament::auth()->user(), Filament::getTenant()))
            ->schema([FiscalRevenueFields::categorySelect($type)->helperText('Em branco remove a exceção e volta a usar o padrão da empresa.')])
            ->requiresConfirmation()->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data) use ($type) {
                $count = app(FiscalRevenueAssignmentService::class)->assignBulk(Filament::getTenant(), Filament::auth()->user(),
                    $type, $records->modelKeys(), filled($data['fiscal_revenue_category_id'] ?? null) ? (int) $data['fiscal_revenue_category_id'] : null);
                Notification::make()->title("Enquadramento atualizado em {$count} itens.")->success()->send();
            });
    }
}
