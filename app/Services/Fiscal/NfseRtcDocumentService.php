<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Services\Fiscal\Actions\PersistFiscalSnapshotAction;
use App\Services\Fiscal\Actions\ResolveFiscalContextAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NfseRtcDocumentService
{
    public function prepareMissingMemory(FiscalDocument $document): void
    {
        if (! self::applies($document)) {
            return;
        }
        DB::transaction(function () use ($document): void {
            $record = FiscalDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
            if ($record->authorized_at || $record->confirmed || $record->canceled || $record->isNfseInProcessing() || $record->isNfseAuthorized()) {
                $this->fail('NFS-e finalizada/em processamento não pode ser recalculada.');
            }
            if ($record->issued_at?->toDateString() < '2027-01-01' || ! $record->service_provided_at || ! $record->competence_at) {
                $this->fail('Revise emissão, prestação e competência explicitamente antes de determinar RTC; não recalcular rascunho antigo pelo caminho legado.');
            }
            $items = $record->items()->lockForUpdate()->get();
            if ($items->contains(fn ($item) => data_get($item->fiscal_snapshot, 'metadata.rtc_nfse') !== null)) {
                return;
            }
            $resolver = app(ResolveFiscalContextAction::class);
            $decisions = $resolver->execute($record, $items->all());
            if ($resolver->hasError() || $decisions === []) {
                throw ValidationException::withMessages($resolver->getErrors() ?: ['rtc' => $resolver->getMessage()]);
            }
            $persist = app(PersistFiscalSnapshotAction::class);
            if (! $persist->execute($record, $decisions)) {
                $this->fail($persist->getMessage());
            }
        });
        $document->unsetRelation('items');
    }

    public static function applies(FiscalDocument $document): bool
    {
        return $document->isNfse() && ($document->issued_at?->toDateString() >= '2027-01-01'
            || $document->service_provided_at?->toDateString() >= '2027-01-01' || today()->toDateString() >= '2027-01-01');
    }

    public static function identity(FiscalDocument $document): array
    {
        return ['company_id' => (int) $document->company_id, 'customer_id' => $document->customer_id, 'invoice_id' => $document->invoice_id,
            'operation_type' => $document->operation_type?->value,
            'issued_at' => $document->issued_at?->toDateString(), 'provided_at' => $document->service_provided_at?->toDateString(),
            'competence_at' => $document->competence_at?->toDateString(), 'model' => $document->nfse_model];
    }

    public static function inputs(FiscalDocumentItem $item): array
    {
        $result = $item->only(['service_id', 'item_number', 'municipal_tax_code', 'nbs_code', 'cnae_code', 'unit_of_measure']);
        $result['quantity'] = bcadd((string) $item->quantity, '0', 4);
        foreach (['unit_price', 'total_price', 'discount_amount', 'freight_amount', 'insurance_amount', 'other_expenses_amount'] as $field) {
            $result[$field] = FiscalDecimal::cents($item->getAttributes()[$field] ?? null);
        }

        return $result;
    }

    public function ensureReady(FiscalDocument $document): void
    {
        if (! self::applies($document)) {
            return;
        }
        $document->refresh();
        if ($document->authorized_at || $document->isNfseAuthorized() || $document->canceled) {
            $this->fail('Documento NFS-e finalizado deve usar XML/payload armazenados, sem recálculo.');
        }
        if (! $document->service_provided_at || ! $document->competence_at || $document->issued_at?->toDateString() < '2027-01-01') {
            $this->fail('Informe emissão, prestação e competência RTC explicitamente; não converter rascunho de 2026 pelo relógio atual.');
        }
        $document->load(['company', 'customer.address', 'items.service']);
        if ($document->items->count() !== 1) {
            $this->fail('NFS-e exige um item fiscal consolidado, preservando todas as OS de origem.');
        }
        $item = $document->items->first();
        $memory = data_get($item->fiscal_snapshot, 'metadata.rtc_nfse');
        if (! is_array($memory) || $memory['company_id'] !== (int) $document->company_id || $memory['document_id'] !== $document->id
            || $memory['item_id'] !== $item->id || $memory['identity'] !== self::identity($document) || $memory['inputs'] !== self::inputs($item)) {
            $this->fail('Memória NFS-e ausente ou dados da nota alterados. Revise e regenere/recalcule explicitamente o rascunho.');
        }
        $clone = clone $item;
        $clone->tax_data = $memory['input_tax_data'];
        $data = new FiscalResolutionData($document, $document->items);
        $fresh = app(FiscalDecisionService::class)->resolveRtcNfseItem($clone, $data)->metadata['rtc_nfse'];
        if ($this->canonical($fresh) !== $this->canonical($memory) || $this->canonical($item->tax_data) !== $this->canonical($memory['tax_data'])
            || $document->tax_regime_used !== $memory['tax_regime']) {
            $this->fail('Regras, percentuais, datas, valores ou origens NFS-e mudaram após o cálculo. Revise o rascunho sem alterar o comercial automaticamente.');
        }
        if (bccomp((string) $item->iss_rate, $memory['signature']['iss_rate'], 4) !== 0
            || $item->iss_withheld !== $memory['signature']['iss_withheld'] || $item->iss_exigibility !== '1') {
            $this->fail('ISS do item consolidado diverge da memória/origem.');
        }
        app(NfseRtcTaxAdapter::class)->group($memory);
    }

    private function canonical(mixed $value): string
    {
        $sort = function ($data) use (&$sort) {
            if (! is_array($data)) {
                return $data;
            }
            if (! array_is_list($data)) {
                ksort($data);
            }

            return array_map($sort, $data);
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['rtc' => $message]);
    }
}
