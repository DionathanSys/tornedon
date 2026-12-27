<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocument;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Fiscal\Actions\PersistFiscalSnapshotAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FiscalDraftRecalculationService
{
    public static function blockedReason(FiscalDocument $document): ?string
    {
        if ($document->authorized_at || $document->confirmed || $document->canceled || in_array($document->status?->value, ['confirmed', 'cancelled'], true)
            || in_array($document->nfe_status?->value, ['queued', 'in_processing', 'authorized', 'canceled', 'rps_reconciliation_pending'], true)
            || in_array($document->nfse_status?->value, ['queued', 'in_processing', 'authorized', 'canceled', 'rps_reconciliation_pending'], true)
            || $document->document_key || $document->nfe_sequence_id || $document->nfse_sequence_id || $document->emission_requested_at
            || $document->operational_reset_at || data_get($document->logs, 'imported_from_dfe')
            || $document->return_financial_processed_at || $document->return_stock_processed_at) {
            return 'Documento finalizado, importado ou com comunicação/efeitos fiscais iniciados: consultar memória histórica, sem recálculo.';
        }
        if ($document->operation_type?->value !== '1' || ! $document->issued_at || $document->issued_at->toDateString() < '2027-01-01') {
            return 'Recálculo RTC disponível somente para rascunho de saída com emissão declarada a partir de 2027.';
        }

        return null;
    }

    public function recalculate(User $actor, int $companyId, int $documentId): array
    {
        $access = app(FiscalWorkspaceAccess::class);
        $initial = $access->document($actor, $companyId, $documentId, 'update');
        abort_unless($access->allows($actor, $companyId, $initial, 'fiscal_documents.view'), 403);
        DB::transaction(function () use ($actor, $companyId, $documentId, $initial, $access): void {
            if ($initial->invoice_id) {
                $invoice = Invoice::where('company_id', $companyId)->lockForUpdate()->findOrFail($initial->invoice_id);
                if ($invoice->canceled || $invoice->operations()->where('active_slot', 1)->exists()) {
                    throw ValidationException::withMessages(['document' => 'Fatura cancelada ou com operação em andamento; recálculo indisponível.']);
                }
            }
            $document = FiscalDocument::where('company_id', $companyId)->lockForUpdate()->findOrFail($documentId);
            abort_unless($access->allows($actor, $companyId, $document, 'fiscal_documents.update'), 403);
            abort_unless($access->allows($actor, $companyId, $document, 'fiscal_documents.view'), 403);
            $reason = self::blockedReason($document);
            if ($reason || $initial->invoice_id !== $document->invoice_id || $document->fiscalIssues()->where('active_slot', 1)->exists()
                || $document->stockEffects()->whereNotNull('processed_at')->exists()) {
                throw ValidationException::withMessages(['document' => $reason ?? 'Vínculos, operação ou efeitos fiscais exigem revisão antes do recálculo.']);
            }
            $document->items()->lockForUpdate()->get();
            $plan = app(FiscalDraftCalculation::class)->calculate($document);
            if ($plan['errors'] !== []) {
                throw ValidationException::withMessages($plan['errors']);
            }
            $audit = app(AuditRecorder::class);
            $before = $audit->snapshot($document);
            $changes = $document->items->map(fn ($item) => ['item_number' => $item->item_number,
                'before' => $item->tax_data, 'after' => $this->taxData($plan['decisions'][$item->item_number])])->all();
            $persist = app(PersistFiscalSnapshotAction::class);
            if (! $persist->execute($document, $plan['decisions'])) {
                throw ValidationException::withMessages(['document' => $persist->getMessage()]);
            }
            $audit->recordModelEvent($document->fresh(), 'fiscal_document.rtc_recalculated', 'Tributos do rascunho recalculados explicitamente',
                $before, $audit->snapshot($document->fresh()), $actor->id, null, ['items' => $changes]);
        });

        return app(FiscalReadinessService::class)->document($actor, $companyId, $documentId);
    }

    private function taxData($decision): ?array
    {
        if (isset($decision->metadata['rtc_nfse'])) {
            return $decision->metadata['rtc_nfse']['tax_data'];
        }
        try {
            return app(NfeRtcTaxAdapter::class)->taxData($decision->metadata['rtc']);
        } catch (ValidationException) {
            return null; // Internal calculation may be available while its provider contract is blocked.
        }
    }
}
