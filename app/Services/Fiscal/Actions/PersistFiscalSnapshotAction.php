<?php

namespace App\Services\Fiscal\Actions;

use App\Domain\DTO\Fiscal\FiscalDecisionDTO;
use App\Models\FiscalDocument;
use App\Models\FiscalProfile;
use App\Services\Fiscal\FiscalDecimal;
use App\Services\Fiscal\NfeRtcTaxAdapter;
use App\Services\Fiscal\NfseRtcDocumentService;
use App\Support\Fiscal\FiscalItemAmounts;
use App\Traits\HandlesActionResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PersistFiscalSnapshotAction
{
    use HandlesActionResponse;

    /**
     * Persiste o snapshot fiscal imutável nos itens do documento e referencia o perfil fiscal no header.
     *
     * @param  array<int, FiscalDecisionDTO>  $decisions  Indexado por item_number
     */
    public function execute(FiscalDocument $document, array $decisions): bool
    {
        $this->resetResponse();
        try {
            return DB::transaction(function () use ($document, $decisions): bool {
                $document = FiscalDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
                if ($document->authorized_at || $document->confirmed || $document->canceled) {
                    throw new \LogicException('Documento fiscal finalizado não pode ter a memória fiscal substituída.');
                }
                // Gravar referência do perfil fiscal no header do documento
                $profile = FiscalProfile::where('company_id', $document->company_id)
                    ->where('is_active', true)
                    ->first();

                if ($profile) {
                    $document->update([
                        'fiscal_profile_id' => $profile->id,
                        'tax_regime_used' => $profile->tax_regime->value,
                    ]);
                }

                // Gravar snapshot + tax_data em cada item
                $document->setRelation('items', $document->items()->lockForUpdate()->get());
                $isNfse = $document->isNfse();

                if ($document->items->count() !== count($decisions)) {
                    throw new \LogicException('A decisão fiscal deve abranger todos os itens do documento.');
                }

                foreach ($document->items as $item) {
                    $decision = $decisions[$item->item_number] ?? null;

                    if ($decision === null) {
                        throw new \LogicException('Decisão fiscal ausente para o item '.$item->item_number.'.');
                    }

                    $baseCalculo = FiscalItemAmounts::taxableBase(
                        $item->total_price,
                        $item->discount_amount
                    );

                    $updateData = [
                        'fiscal_snapshot' => array_replace($item->fiscal_snapshot ?? [], $decision->toSnapshotArray()),
                    ];

                    $nfse = $decision->metadata['rtc_nfse'] ?? null;
                    if ($nfse !== null) {
                        if (! $isNfse || $nfse['company_id'] !== (int) $document->company_id || $nfse['document_id'] !== $document->id
                            || $nfse['item_id'] !== $item->id || $nfse['identity'] !== NfseRtcDocumentService::identity($document)
                            || $nfse['inputs'] !== NfseRtcDocumentService::inputs($item)) {
                            throw new \LogicException('Memória NFS-e não corresponde ao documento/item atual.');
                        }
                        $document->update(['fiscal_profile_id' => $nfse['profile_id'], 'tax_regime_used' => $nfse['tax_regime']]);
                        $item->update($updateData + ['tax_data' => $nfse['tax_data'], 'iss_rate' => $nfse['signature']['iss_rate'],
                            'iss_withheld' => $nfse['signature']['iss_withheld'], 'iss_exigibility' => '1', 'iss_amount' => $nfse['taxes']['iss']['amount']]);

                        continue;
                    }

                    $rtc = $decision->metadata['rtc'] ?? null;
                    if ($rtc !== null) {
                        if ($rtc['company_id'] !== (int) $document->company_id || $rtc['issued_at'] !== $document->issued_at?->toDateString()
                            || $rtc['document_id'] !== $document->id || $rtc['item_id'] !== $item->id
                            || $rtc['quantity'] !== (string) $item->quantity
                            || ($rtc['requisition_item_id'] !== $item->requisition_item_id && $rtc['parameters']['source'] !== 'original')) {
                            throw new \LogicException('A memória de cálculo não corresponde à empresa, data, item e origem do documento.');
                        }
                        foreach ($rtc['base_calculation']['components'] ?? [] as $field => $amount) {
                            if (FiscalDecimal::cents($item->getAttributes()[$field] ?? null) !== $amount) {
                                throw new \LogicException('Valores do item alterados após o cálculo fiscal; recalcule o rascunho.');
                            }
                        }
                        $document->update(['fiscal_profile_id' => $rtc['profile_id'], 'tax_regime_used' => $rtc['tax_regime']]);
                        if (($rtc['transition'] ?? null) !== null && $rtc['regime'] !== 'ibs_regular_cbs_das') {
                            $updateData['tax_data'] = app(NfeRtcTaxAdapter::class)->taxData($rtc);
                        }
                        $updateData['cfop_code'] = $decision->cfop;
                        $item->update($updateData);

                        continue;
                    }

                    if ($isNfse) {
                        $updateData['tax_data'] = $decision->toNfseTaxData($baseCalculo);
                        $updateData['iss_rate'] = $decision->issAliquota;
                        $updateData['iss_withheld'] = $decision->issRetido;
                        $updateData['iss_exigibility'] = $decision->issExigibilidade;
                        $updateData['iss_amount'] = round($baseCalculo * ($decision->issAliquota ?? 0) / 100, 2);
                    } else {
                        $updateData['tax_data'] = $decision->toTaxData($baseCalculo);

                        if ($decision->cfop !== null) {
                            $updateData['cfop_code'] = $decision->cfop;
                        }
                    }

                    $item->update($updateData);
                }

                $this->setSuccess();

                return true;
            });
        } catch (\Exception $e) {
            Log::error('PersistFiscalSnapshotAction: Erro ao persistir snapshot fiscal', [
                'fiscal_document_id' => $document->id,
                'error' => $e->getMessage(),
            ]);

            $this->setError('Erro ao persistir snapshot fiscal: '.$e->getMessage());

            return false;
        }
    }
}
