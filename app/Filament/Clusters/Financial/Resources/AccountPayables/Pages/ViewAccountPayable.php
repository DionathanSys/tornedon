<?php

namespace App\Filament\Clusters\Financial\Resources\AccountPayables\Pages;

use App\Filament\Clusters\Financial\Actions\IgnoreFinancialAction;
use App\Filament\Clusters\Financial\Concerns\RefreshesAccountSummary;
use App\Filament\Clusters\Financial\Resources\AccountPayables\AccountPayableResource;
use App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers\Actions\RegisterInstallmentPaymentAction;
use App\Filament\Clusters\Financial\Resources\Components\FinancialAccountOverview;
use App\Support\Financial\FinancialAccountSummaryData;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Computed;

class ViewAccountPayable extends ViewRecord
{
    use RefreshesAccountSummary;

    protected static string $resource = AccountPayableResource::class;

    public function infolist(Schema $schema): Schema
    {
        return FinancialAccountOverview::configure($schema, $this->financialSummary);
    }

    #[Computed]
    public function financialSummary(): FinancialAccountSummaryData
    {
        return FinancialAccountSummaryData::fromAccount($this->getRecord());
    }

    public function getTitle(): string|Htmlable
    {
        $record = $this->getRecord();

        return new HtmlString(e('Conta a pagar #'.($record->document_number ?: $record->id)).' <span class="text-sm">'.view('filament.financial.account-status', ['status' => $record->status])->render().'</span>');
    }

    public function getSubheading(): ?string
    {
        return $this->getRecord()->counterparty_label;
    }

    public function showManagementTab(string $tab): void
    {
        abort_unless(in_array($tab, ['installments', 'documents'], true), 404);
        $this->activeRelationManager = $tab;
    }

    protected function getHeaderActions(): array
    {
        return [
            RegisterInstallmentPaymentAction::make(),
            EditAction::make()->label('Editar conta')->color('gray'),
            ActionGroup::make([
                Action::make('manage_installments')->label('Gerenciar parcelas')->icon('heroicon-o-queue-list')
                    ->action(fn () => $this->showManagementTab('installments')),
                Action::make('attach_document')->label('Anexar documento')->icon('heroicon-o-paper-clip')
                    ->action(fn () => $this->showManagementTab('documents')),
                IgnoreFinancialAction::make(),
                IgnoreFinancialAction::make(restore: true),
            ])->label('Mais ações')->button()->color('gray'),
        ];
    }
}
