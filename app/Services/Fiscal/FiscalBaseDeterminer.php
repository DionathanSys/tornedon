<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocumentItem;
use Illuminate\Validation\ValidationException;

final class FiscalBaseDeterminer
{
    /** Policies are manually confirmed per rule. No inference from CST or tax name. */
    public function determine(FiscalDocumentItem $item, array $policy, array $groups): array
    {
        if (! trim((string) ($policy['basis'] ?? ''))) {
            throw ValidationException::withMessages(['rtc_base_policy' => 'Registre o fundamento das bases de IBS/CBS com o contador.']);
        }
        $components = [];
        foreach (['total_price', 'discount_amount', 'freight_amount', 'insurance_amount', 'other_expenses_amount'] as $field) {
            $components[$field] = FiscalDecimal::cents($item->getAttributes()[$field] ?? null);
        }
        // discount_amount already contains the item + invoice allocations. Do not deduct the header again.
        $net = bcsub($components['total_price'], $components['discount_amount'], 2);
        if (bccomp($net, '0', 2) < 0) {
            throw ValidationException::withMessages(['discount_amount' => 'Desconto fiscal excede o valor do item.']);
        }
        $operation = $net;
        foreach (['freight_amount', 'insurance_amount', 'other_expenses_amount'] as $field) {
            $operation = bcadd($operation, $components[$field], 2);
        }
        $bases = [];
        foreach ($groups as $group) {
            $exclusions = $policy[$group] ?? null;
            if (! is_array($exclusions) || array_diff($exclusions, ['icms', 'iss', 'pis', 'cofins', 'ipi'])) {
                throw ValidationException::withMessages(['rtc_base_policy' => "Confirme as exclusões da base {$group}, inclusive quando não houver exclusões."]);
            }
            $base = $operation;
            $excluded = [];
            foreach (array_unique($exclusions) as $tax) {
                $amount = data_get($item->tax_data, "imposto.{$tax}.valor");
                if ($tax === 'iss') {
                    $amount = data_get($item->tax_data, 'iss.valor');
                }
                if ($amount === null) {
                    throw ValidationException::withMessages(['rtc_base_policy' => "Informe o valor de {$tax} a excluir da base {$group}."]);
                }
                $excluded[$tax] = FiscalDecimal::money((string) $amount);
                $base = bcsub($base, $excluded[$tax], 2);
            }
            if (bccomp($base, '0', 2) < 0) {
                throw ValidationException::withMessages(['rtc_base_policy' => 'Exclusões fiscais excedem a base da operação.']);
            }
            $bases[$group] = ['amount' => $base, 'exclusions' => $excluded];
        }

        return ['components' => $components, 'operation_amount' => $operation, 'policy' => $policy, 'bases' => $bases];
    }
}
