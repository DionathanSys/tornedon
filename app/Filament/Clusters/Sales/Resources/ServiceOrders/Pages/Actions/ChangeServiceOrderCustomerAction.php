<?php

namespace App\Filament\Clusters\Sales\Resources\ServiceOrders\Pages\Actions;

use App\Models\ServiceOrder;
use App\Notification\NotifyService;
use App\Services\Partner\PartnerService;
use App\Services\ServiceOrder\ChangeServiceOrderCustomerService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

final class ChangeServiceOrderCustomerAction
{
    public static function make(): Action
    {
        return Action::make('changeServiceOrderCustomer')
            ->label('Alterar cliente')
            ->icon(Heroicon::UserCircle)
            ->visible(fn (): bool => auth()->user()?->isActive() && auth()->user()?->isSuperAdmin())
            ->authorize(fn (): bool => auth()->user()?->isActive() && auth()->user()?->isSuperAdmin())
            ->modalHeading('Alterar cliente da ordem de serviço')
            ->modalDescription('Ao alterar o cliente, o equipamento vinculado será removido da ordem de serviço.')
            ->modalSubmitActionLabel('Alterar cliente')
            ->modalWidth(Width::Large)
            ->schema([
                Select::make('customer_id')
                    ->label('Cliente')
                    ->searchable()
                    ->required()
                    ->getSearchResultsUsing(fn (string $search): array => app(PartnerService::class)
                        ->searchForSelect($search, Filament::getTenant()->id, 'customer'))
                    ->getOptionLabelUsing(fn ($value): ?string => app(ChangeServiceOrderCustomerService::class)
                        ->customersForCompany(Filament::getTenant()->id)->whereKey($value)->value('name'))
                    ->rules(fn (): array => app(ChangeServiceOrderCustomerService::class)
                        ->customerRules(Filament::getTenant()->id)),
            ])
            ->fillForm(fn (ServiceOrder $record): array => ['customer_id' => $record->customer_id])
            ->action(function (ServiceOrder $record, array $data, $livewire): void {
                abort_unless((int) $record->company_id === (int) Filament::getTenant()?->id, 403);

                app(ChangeServiceOrderCustomerService::class)->change($record, (int) $data['customer_id'], auth()->user());

                if ($livewire instanceof EditRecord) {
                    $record->refresh();
                    $livewire->refreshFormData(['customer_id', 'equipment_id', 'entry_mileage']);
                }

                NotifyService::success(message: 'Cliente da ordem de serviço alterado com sucesso.');
            });
    }
}
