<?php

namespace App\Filament\Clusters\Inventory\Resources\PurchaseReceipts\Pages;

use App\Filament\Clusters\Inventory\Resources\PurchaseReceipts\PurchaseReceiptResource;
use App\Services\PurchaseReceipt\PurchaseReceiptService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditPurchaseReceipt extends EditRecord
{
    protected static string $resource = PurchaseReceiptResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['items'] = $this->getRecord()->items->map(fn ($item) => $item->only(['product_id', 'operational_unit', 'quantity', 'unit_price']))->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(PurchaseReceiptService::class)->save($data, Filament::auth()->user(), Filament::getTenant(), $record);
    }

    protected function getFormActions(): array
    {
        return $this->getRecord()->status === 'draft' ? parent::getFormActions() : [];
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label('Salvar rascunho')->icon('heroicon-o-document-check');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('confirmReceipt')->label('Confirmar ordem de compra')->icon('heroicon-o-check-circle')->color('success')->requiresConfirmation()
                ->modalDescription('As alterações serão salvas e os itens entrarão no estoque imediatamente. Nenhuma conta a pagar será gerada.')
                ->visible(fn () => $this->getRecord()->status === 'draft' && app(PurchaseReceiptService::class)->allows(Filament::auth()->user(), Filament::getTenant(), 'purchase_receipts.approve', $this->getRecord()))
                ->action(function (): void {
                    $data = $this->form->getState();
                    DB::transaction(function () use ($data): void {
                        $receipt = $this->handleRecordUpdate($this->getRecord(), $data);
                        app(PurchaseReceiptService::class)->confirm($receipt, Filament::auth()->user(), Filament::getTenant());
                    });
                    $this->getRecord()->refresh();
                    $this->fillForm();
                    Notification::make()->success()->title('Ordem de compra confirmada. Estoque liberado, aguardando NF.')->send();
                }),
            Action::make('cancelReceipt')->label('Cancelar ordem de compra')->color('danger')->requiresConfirmation()
                ->visible(fn () => in_array($this->getRecord()->status, ['draft', 'pending'], true) && app(PurchaseReceiptService::class)->allows(Filament::auth()->user(), Filament::getTenant(), 'purchase_receipts.cancel', $this->getRecord()))
                ->schema([Textarea::make('reason')->label('Motivo')->required()->maxLength(500)])
                ->action(function (array $data): void {
                    app(PurchaseReceiptService::class)->cancel($this->getRecord(), $data['reason'], Filament::auth()->user(), Filament::getTenant());
                    $this->getRecord()->refresh();
                    $this->fillForm();
                    Notification::make()->success()->title('Ordem de compra cancelada')->send();
                }),
        ];
    }
}
