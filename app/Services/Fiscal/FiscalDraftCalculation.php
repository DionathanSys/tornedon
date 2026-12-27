<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use Illuminate\Validation\ValidationException;

/** A transient plan: delegates determination to the existing engine and never writes models. */
final class FiscalDraftCalculation
{
    public function calculate(FiscalDocument $document): array
    {
        $document->load(['company', 'customer.address', 'items.product', 'items.service',
            'items.originItems.fiscalDocument', 'items.originItems.destinationLinks.returnDocument']);
        $data = new FiscalResolutionData($document, $document->items);
        $decisions = $errors = [];
        foreach ($document->items as $item) {
            try {
                if ($document->isNfe()) {
                    app(NfeRtcDocumentService::class)->validateCommercialSource($item, $data);
                }
                $clone = clone $item;
                $clone->tax_data = $this->originalInput($item);
                $decisions[$item->item_number] = $document->isNfse()
                    ? app(FiscalDecisionService::class)->resolveRtcNfseItem($clone, $data)
                    : app(FiscalDecisionService::class)->resolveRtcItem($clone, $data);
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    $errors['items.'.$item->item_number.'.'.$field] = array_map(fn ($message) => 'Item '.$item->item_number.': '.$message, $messages);
                }
            }
        }
        if ($document->items->isEmpty()) {
            $errors['items'] = ['Informe os itens fiscais antes de determinar os tributos.'];
        }

        return ['decisions' => $decisions, 'errors' => $errors];
    }

    private function originalInput(FiscalDocumentItem $item): array
    {
        $snapshot = $item->fiscal_snapshot ?? [];
        $nfse = data_get($snapshot, 'metadata.rtc_nfse');
        if (is_array($nfse) && self::canonical($item->tax_data ?? []) === self::canonical($nfse['tax_data'] ?? [])) {
            return $nfse['input_tax_data'] ?? [];
        }
        $nfe = data_get($snapshot, 'metadata.rtc');
        if (is_array($nfe) && isset($nfe['transition'])) {
            try {
                $rendered = app(NfeRtcTaxAdapter::class)->taxData($nfe);
                if (self::canonical($item->tax_data ?? []) === self::canonical($rendered)) {
                    return $nfe['transition']['input_tax_data'] ?? [];
                }
            } catch (ValidationException) {
                // Unsupported groups are not rebuilt to manufacture a valid input.
            }
        }

        return $item->tax_data ?? [];
    }

    public static function canonical(mixed $value): string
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
}
