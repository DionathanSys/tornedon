<?php

namespace App\Support\Financial;

use Illuminate\Validation\ValidationException;

/** Calculates a single new adjustment to settle the remaining balance; all amounts are cents. */
final class InstallmentPaymentDifference
{
    public static function calculate(int $balance, int $payment, string $field, array $adjustments): int
    {
        if ($balance <= 0 || $payment <= 0) {
            throw ValidationException::withMessages(['amount' => 'Informe um valor pago maior que zero e selecione uma parcela com saldo em aberto.']);
        }

        $signs = ['interest_amount' => 1, 'fine_amount' => 1, 'discount_amount' => -1];
        if (! isset($signs[$field])) {
            throw new \InvalidArgumentException('Campo de ajuste financeiro inválido.');
        }

        $adjustedBalance = $balance;
        foreach ($signs as $name => $sign) {
            // Replace the target field rather than adding its old value again.
            if ($name === $field) {
                continue;
            }
            $amount = $adjustments[$name] ?? 0;
            if ($amount < 0) {
                throw ValidationException::withMessages([$name => 'Juros, multa e desconto não podem ser negativos.']);
            }
            $adjustedBalance += $sign * $amount;
        }

        $difference = ($payment - $adjustedBalance) * $signs[$field];
        if ($difference < 0) {
            throw ValidationException::withMessages([$field => 'A diferença não pode ser aplicada a este campo sem gerar um valor negativo. Confira o valor pago e os demais ajustes.']);
        }

        return $difference;
    }
}
