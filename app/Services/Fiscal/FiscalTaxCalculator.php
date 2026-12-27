<?php

namespace App\Services\Fiscal;

use Illuminate\Validation\ValidationException;

final class FiscalTaxCalculator
{
    public function calculate(array $bases, array $rates, array $groups): array
    {
        $result = [];
        foreach (['ibs', 'ibs_state', 'ibs_city', 'cbs', ...(in_array('iss', $groups, true) ? ['iss'] : [])] as $group) {
            if (! in_array($group, $groups, true)) {
                $result[$group] = ['status' => 'not_applicable', 'base' => null, 'rate' => null, 'amount' => null];

                continue;
            }
            $rate = $rates[$group.'_rate'] ?? null;
            if ($rate === null) {
                throw ValidationException::withMessages(['rates' => "Informe a alíquota de {$group}; ausência não equivale a zero."]);
            }
            $base = $bases[$group]['amount'] ?? null;
            if ($base === null) {
                throw ValidationException::withMessages(['base' => "Base ausente para {$group}."]);
            }
            $amount = FiscalDecimal::percent($base, (string) $rate);
            $result[$group] = ['status' => 'calculated', 'base' => $base, 'rate' => bcadd((string) $rate, '0', 4), 'amount' => $amount];
        }

        return $result;
    }
}
