<?php

namespace App\Filament\Clusters\Financial\Resources\BankAccountConnections\Pages;

use App\Filament\Clusters\Financial\Resources\BankAccountConnections\BankAccountConnectionResource;
use Filament\Resources\Pages\ListRecords;

class ListBankAccountConnections extends ListRecords
{
    protected static string $resource = BankAccountConnectionResource::class;
}
