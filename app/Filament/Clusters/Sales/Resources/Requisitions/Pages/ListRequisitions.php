<?php

namespace App\Filament\Clusters\Sales\Resources\Requisitions\Pages;

use App\Filament\Clusters\Sales\Actions\ExportCustomerSalesSummaryAction;
use App\Filament\Clusters\Sales\Resources\Requisitions\RequisitionResource;
use Filament\Resources\Pages\ListRecords;

class ListRequisitions extends ListRecords
{
    protected static string $resource = RequisitionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ExportCustomerSalesSummaryAction::make(),
        ];
    }
}
