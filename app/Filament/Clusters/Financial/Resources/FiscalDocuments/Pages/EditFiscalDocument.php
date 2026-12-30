<?php

namespace App\Filament\Clusters\Financial\Resources\FiscalDocuments\Pages;

use App\Enum\FiscalDocument\BuyerPresenceIndicator;
use App\Enum\FiscalDocument\DocumentModel;
use App\Enum\FiscalDocument\FreightModality;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\Actions\AddAcquisitionCostAction;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\Actions\ConfirmEntryAction;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\Actions\CreateServiceOrderFromEntryAction;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\Actions\GeneratePurchaseReturnAction;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\Actions\LinkPurchaseReceiptsAction;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\FiscalDocumentResource;
use App\Filament\Clusters\Sales\Resources\FiscalDocuments\FiscalDocumentResource as SalesFiscalDocumentResource;
use App\Models\FiscalDocument;
use App\Notification\NotifyService as notify;
use App\Services\FiscalDocument\FiscalDocumentService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class EditFiscalDocument extends EditRecord
{
    protected static string $resource = FiscalDocumentResource::class;

    protected function onValidationError(ValidationException $exception): void
    {
        parent::onValidationError($exception);

        if ($this->getMountedAction()?->getName() !== 'confirmEntry') {
            return;
        }

        Log::warning('ConfirmEntryAction: Validação bloqueou a confirmação', [
            'fiscal_document_id' => $this->getRecord()->getKey(),
            'company_id' => $this->getRecord()->company_id,
            'user_id' => Auth::id(),
            'fields' => array_keys($exception->errors()),
        ]);

        notify::error(
            title: 'Revise os campos da entrada',
            message: collect($exception->errors())->flatten()->unique()->take(3)->implode(' '),
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                ConfirmEntryAction::make(),
                LinkPurchaseReceiptsAction::make(),
                AddAcquisitionCostAction::make(),
                CreateServiceOrderFromEntryAction::make(),
                GeneratePurchaseReturnAction::make(),
                Action::make('viewLinkedReturnFiscalDocument')
                    ->label('Ver nota vinculada')
                    ->icon(Heroicon::ArrowTopRightOnSquare)
                    ->color('gray')
                    ->visible(fn ($record): bool => $record->linkedReturnFiscalDocument() !== null)
                    ->url(fn ($record): ?string => ($linkedRecord = $record->linkedReturnFiscalDocument())
                        ? SalesFiscalDocumentResource::getUrl('edit', ['record' => $linkedRecord])
                        : null),
                DeleteAction::make()
                    ->modalDescription(fn (FiscalDocument $record): string => $record->isImportedFromDfe()
                        ? 'Ao excluir esta nota, o DF-e ficará novamente disponível para importação. O XML e a manifestação serão preservados.'
                        : 'Tem certeza de que deseja excluir esta nota de entrada?')
                    ->successNotificationTitle(fn (FiscalDocument $record): string => $record->isImportedFromDfe()
                        ? 'Nota excluída. O DF-e está novamente disponível para importação.'
                        : 'Nota de entrada excluída com sucesso.')
                    ->using(function (Model $record): bool {
                        Log::debug('EditFiscalDocument: Iniciando exclusão de nota de entrada', [
                            'metodo' => __METHOD__.'@'.__LINE__,
                            'fiscal_document_id' => $record->id,
                        ]);

                        $service = app(FiscalDocumentService::class);
                        $result = $service->delete($record);

                        if ($service->hasError()) {
                            Log::error('EditFiscalDocument: Erro ao deletar nota de entrada', [
                                'metodo' => __METHOD__.'@'.__LINE__,
                                'error_code' => $service->getErrorCode(),
                                'message' => $service->getMessage(),
                                'fiscal_document_id' => $record->id,
                            ]);

                            notify::error(
                                message: $service->getMessageUser(),
                                errorCode: $service->getErrorCode()
                            );

                            return false;
                        }

                        Log::info('EditFiscalDocument: Nota de entrada deletada com sucesso', [
                            'metodo' => __METHOD__.'@'.__LINE__,
                            'fiscal_document_id' => $record->id,
                        ]);

                        return $result;
                    }),
            ])->button(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        $data['freight_data'] = $record->freight_data;
        $data['payment_data'] = $record->payment_data;
        $data['tax_data'] = $record->tax_data;
        $data['nfe_payload'] = $record->nfe_payload;
        $data['nfse_payload'] = $record->nfse_payload;
        $data['fiscal_payload_preview'] = $this->payloadJson($record);

        return $data;
    }

    private function payloadJson(Model $record): string
    {
        if (! $record instanceof FiscalDocument) {
            return '{}';
        }

        $payload = $record->isNfse() ? $record->nfse_payload : $record->nfe_payload;

        if (! is_array($payload) || $payload === []) {
            return '{}';
        }

        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['is_final_consumer'] = true;

        if (($data['document_type'] ?? $this->getRecord()->document_type?->value) === DocumentModel::NFE->value) {
            $data['buyer_presence_indicator'] ??= $this->getRecord()->buyer_presence_indicator?->value
                ?? BuyerPresenceIndicator::OUTROS->value;

            $data['freight_data'] ??= $this->getRecord()->freight_data
                ?? ['modalidade_frete' => FreightModality::SEM_FRETE->value];

            $data['freight_data']['modalidade_frete'] ??= data_get(
                $this->getRecord()->freight_data,
                'modalidade_frete',
                FreightModality::SEM_FRETE->value,
            );
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        Log::debug('EditFiscalDocument: Iniciando atualização de nota de entrada', [
            'metodo' => __METHOD__.'@'.__LINE__,
            'fiscal_document_id' => $record->id,
            'data' => $data,
        ]);

        $service = app(FiscalDocumentService::class);
        $updated = $service->update($record, $data, Auth::id());

        if ($service->hasError() || $updated === null) {
            Log::error($service->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'error_code' => $service->getErrorCode(),
                'message' => $service->getMessage(),
                'errors' => $service->getErrors(),
                'fiscal_document_id' => $record->id,
            ]);

            notify::error(
                message: $service->getMessageUser(),
                errorCode: $service->getErrorCode()
            );

            $this->halt();
        }

        Log::info('EditFiscalDocument: Nota de entrada atualizada com sucesso', [
            'metodo' => __METHOD__.'@'.__LINE__,
            'fiscal_document_id' => $updated->id,
        ]);

        return $updated;
    }

    protected function getUpdatedNotificationTitle(): ?string
    {
        return 'Nota de entrada atualizada com sucesso';
    }

    protected function getFormActions(): array
    {
        if ($this->getRecord()->isImportedFromDfe()) {
            return [];
        }

        return parent::getFormActions();
    }
}
