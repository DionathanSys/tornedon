<?php

namespace App\Services\Fiscal;

use InvalidArgumentException;

/** Decimal arithmetic; money enters from raw integer cents, never MoneyCast::get(). */
final class FiscalDecimal
{
    public static function money(string $value): string
    {
        self::nonNegative($value);

        return bcadd($value, '0.005', 2);
    }

    public static function cents(mixed $value): string
    {
        $value = (string) ($value ?? '0');
        if (! preg_match('/^\d+(\.0+)?$/D', $value)) {
            throw new InvalidArgumentException('Valor fiscal deve estar armazenado em centavos inteiros não negativos.');
        }

        return bcdiv($value, '100', 2);
    }

    public static function percent(string $base, string $rate): string
    {
        self::nonNegative($base);
        if (! preg_match('/^\d+(\.\d{1,4})?$/D', $rate) || bccomp($rate, '100', 4) > 0) {
            throw new InvalidArgumentException('Alíquota fiscal inválida; informe de 0 a 100 com até quatro casas.');
        }

        return self::money(bcdiv(bcmul($base, $rate, 8), '100', 8));
    }

    public static function proportion(string $amount, string $quantity, string $originalQuantity): string
    {
        self::nonNegative($quantity);
        self::nonNegative($originalQuantity);
        if (bccomp($originalQuantity, '0', 4) <= 0 || bccomp($quantity, $originalQuantity, 4) > 0) {
            throw new InvalidArgumentException('Quantidade devolvida deve respeitar a quantidade original.');
        }

        return self::money(bcdiv(bcmul($amount, $quantity, 10), $originalQuantity, 10));
    }

    private static function nonNegative(string $value): void
    {
        if (! preg_match('/^\d+(\.\d+)?$/D', $value)) {
            throw new InvalidArgumentException('Valor decimal fiscal inválido.');
        }
    }
}
