<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocumentItem;
use Illuminate\Validation\ValidationException;

final class FiscalReturnCalculation
{
    public function calculate(FiscalDocumentItem $item, array $memory): array
    {
        // Different original treatments must remain separate fiscal lines.
        if ($item->originItems->count() !== 1) {
            throw ValidationException::withMessages(['origin' => 'Vincule uma única linha fiscal de origem por item devolvido.']);
        }
        $origin = $item->originItems->first();
        $original = data_get($origin->fiscal_snapshot, 'metadata.rtc');
        if ((int) $origin->fiscalDocument?->company_id !== $memory['company_id']
            || $origin->product_id !== $item->product_id || ! is_array($original)
            || ! $origin->fiscalDocument?->authorized_at
            || ! in_array($original['status'] ?? null, ['calculated', 'not_applicable'], true)
            || $origin->unit_of_measure !== $item->unit_of_measure) {
            throw ValidationException::withMessages(['origin' => 'Origem autorizada da mesma empresa e produto, com memória RTC, é obrigatória. Origens importadas sem memória exigem conferência contratual.']);
        }
        if ($memory['parameters']['classification'] !== $original['parameters']['classification']) {
            throw ValidationException::withMessages(['origin' => 'A regra de devolução deve preservar a classificação da origem.']);
        }
        $quantity = (string) $item->quantity;
        if (bccomp($quantity, (string) $origin->pivot->linked_quantity, 4) !== 0) {
            throw ValidationException::withMessages(['origin' => 'A quantidade vinculada deve corresponder ao item devolvido.']);
        }
        $linkedQuantity = '0';
        foreach ($origin->destinationLinks as $link) {
            if (! $link->returnDocument?->canceled) {
                $linkedQuantity = bcadd($linkedQuantity, (string) $link->linked_quantity, 4);
            }
        }
        if (bccomp($linkedQuantity, (string) $origin->quantity, 4) > 0) {
            throw ValidationException::withMessages(['origin' => 'A soma das devoluções vinculadas excede a quantidade da origem.']);
        }
        $memory['origin_item_id'] = $origin->id;
        $memory['origin_document_key'] = $origin->fiscalDocument->document_key;
        $memory['original_parameters'] = $original['parameters'];
        $memory['original_regime'] = $original['regime'];
        $memory['regime'] = $original['regime'];
        $memory['taxes'] = $original['taxes'];
        foreach ($memory['taxes'] as &$tax) {
            if ($tax['status'] === 'calculated') {
                $tax['base'] = FiscalDecimal::proportion($tax['base'], $quantity, (string) $origin->quantity);
                // Prorate the original rounded amount, not today's rate against a new commercial base.
                $tax['amount'] = FiscalDecimal::proportion($tax['amount'], $quantity, (string) $origin->quantity);
            }
        }
        unset($tax);
        $memory['status'] = $original['status'];
        $memory['ibs_total'] = $original['status'] === 'not_applicable' ? null : ($memory['taxes']['ibs']['amount'] ?? bcadd($memory['taxes']['ibs_state']['amount'], $memory['taxes']['ibs_city']['amount'], 2));

        return $memory;
    }
}
