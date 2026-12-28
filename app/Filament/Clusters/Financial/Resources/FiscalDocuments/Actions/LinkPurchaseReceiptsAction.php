<?php

namespace App\Filament\Clusters\Financial\Resources\FiscalDocuments\Actions;

use App\Models\FiscalDocument;
use App\Models\PurchaseReceiptItem;
use App\Services\PurchaseReceipt\PurchaseReceiptFiscalService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;

class LinkPurchaseReceiptsAction
{
    public static function make(): Action
    {
        return Action::make('linkPurchaseReceipts')->label('Vincular ordens de compra')->icon('heroicon-o-link')->modalWidth('5xl')
            ->visible(fn (FiscalDocument $record) => app(PurchaseReceiptFiscalService::class)->canLink($record, Filament::auth()->user(), Filament::getTenant()))
            ->modalDescription('Selecione os itens das ordens de compra cobertos por esta nota. Informe quantidades na unidade BASE do produto. Vínculos pendentes reservam o saldo; remova a linha para liberá-lo. Ao confirmar a nota, todos os itens de estoque devem estar integralmente conciliados. A diferença de custo será apresentada na confirmação.')
            ->fillForm(fn (FiscalDocument $record) => ['allocations' => $record->receiptAllocations()->get()->map(fn ($link) => $link->only(['purchase_receipt_item_id', 'fiscal_document_item_id', 'base_quantity']))->all()])
            ->schema(fn (FiscalDocument $record) => [
                Repeater::make('allocations')->label('Itens das ordens de compra')->defaultItems(0)->columns(3)->schema([
                    Select::make('fiscal_document_item_id')->label('Item da nota')->required()->searchable()->native(false)
                        ->options(fn () => $record->items()->with('product')->get()->mapWithKeys(fn ($item) => [$item->id => '#'.$item->item_number.' — '.$item->description.' ('.$item->quantity.' '.$item->unit_of_measure.')'])),
                    Select::make('purchase_receipt_item_id')->label('Item da ordem de compra')->required()->searchable()->native(false)
                        ->options(fn () => PurchaseReceiptItem::whereHas('receipt', fn ($query) => $query->where('company_id', $record->company_id)
                            ->where('supplier_id', $record->customer_id)->whereNotNull('confirmed_at')->where('status', '!=', 'canceled'))
                            ->with(['receipt', 'product'])->get()->filter(fn ($item) => $item->remainingQuantity($record->id) > 0)
                            ->mapWithKeys(fn ($item) => [$item->id => 'OC '.$item->receipt->order_number.' / '.$item->receipt->received_at->format('d/m/Y').' — '.$item->product?->name.' | Saldo: '.$item->remainingQuantity($record->id).' '.$item->base_unit])),
                    TextInput::make('base_quantity')->label('Quantidade (unidade base)')->numeric()->minValue(0.001)->step(0.001)->required(),
                ]),
            ])
            ->action(function (FiscalDocument $record, array $data): void {
                app(PurchaseReceiptFiscalService::class)->sync($record, $data['allocations'] ?? [], Filament::auth()->user(), Filament::getTenant());
                Notification::make()->success()->title('Vínculos salvos. Confirme a nota para concluir a conciliação.')->send();
            });
    }
}
