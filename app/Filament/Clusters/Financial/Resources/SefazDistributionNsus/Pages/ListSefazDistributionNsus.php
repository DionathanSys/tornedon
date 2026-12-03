<?php

namespace App\Filament\Clusters\Financial\Resources\SefazDistributionNsus\Pages;

use App\Filament\Clusters\Financial\Resources\SefazDistributionNsus\SefazDistributionNsuResource;
use App\Models\SefazDistributionDocument;
use App\Services\Fiscal\Sefaz\SefazNsuQueryService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListSefazDistributionNsus extends ListRecords
{
    protected static string $resource = SefazDistributionNsuResource::class;

    protected function getHeaderActions(): array
    {
        return [Action::make('queryNsu')->label('Buscar NSU específico')->icon('heroicon-o-magnifying-glass')
            ->authorize(fn (): bool => Gate::allows('update', new SefazDistributionDocument(['company_id' => Filament::getTenant()->id])))
            ->schema([TextInput::make('nsu')->label('NSU')->required()->regex('/^[0-9]{1,15}$/D')->maxLength(15)])
            ->action(function (array $data): void {
                app(SefazNsuQueryService::class)->request(Filament::getTenant(), $data['nsu'], auth()->user());
                Notification::make()->title('Busca do NSU solicitada')->success()->send();
            })];
    }
}
