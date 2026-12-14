<?php

namespace App\Filament\Clusters\Sales\Resources\Requisitions\Pages\Actions;

use App\Models\Requisition;
use App\Notification\NotifyService;
use App\Services\Partner\PartnerService;
use App\Services\Requisition\ChangeRequisitionCustomerService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

final class ChangeRequisitionCustomerAction
{
    public static function make(): Action
    {
        return Action::make('changeRequisitionCustomer')
            ->label('Alterar cliente')
            ->icon(Heroicon::UserCircle)
            ->visible(fn (): bool => auth()->user()?->isActive() && auth()->user()?->isSuperAdmin())
            ->authorize(fn (): bool => auth()->user()?->isActive() && auth()->user()?->isSuperAdmin())
            ->modalHeading('Alterar cliente da requisição')
            ->modalDescription('Ao alterar o cliente, o equipamento vinculado será removido da requisição.')
            ->modalSubmitActionLabel('Alterar cliente')
            ->modalWidth(Width::Large)
            ->schema([
                Select::make('customer_id')
                    ->label('Cliente')
                    ->searchable()
                    ->required()
                    ->getSearchResultsUsing(fn (string $search): array => app(PartnerService::class)
                        ->searchForSelect($search, Filament::getTenant()->id, 'customer'))
                    ->getOptionLabelUsing(fn ($value): ?string => app(ChangeRequisitionCustomerService::class)
                        ->customersForCompany(Filament::getTenant()->id)->whereKey($value)->value('name'))
                    ->rules(fn (): array => app(ChangeRequisitionCustomerService::class)
                        ->customerRules(Filament::getTenant()->id)),
            ])
            ->fillForm(fn (Requisition $record): array => ['customer_id' => $record->customer_id])
            ->action(function (Requisition $record, array $data, $livewire): void {
                abort_unless((int) $record->company_id === (int) Filament::getTenant()?->id, 403);

                app(ChangeRequisitionCustomerService::class)->change($record, (int) $data['customer_id'], auth()->user());

                if ($livewire instanceof EditRecord) {
                    $record->refresh();
                    $livewire->refreshFormData(['customer_id', 'equipment_id']);
                }

                NotifyService::success(message: 'Cliente da requisição alterado com sucesso.');
            });
    }
}
