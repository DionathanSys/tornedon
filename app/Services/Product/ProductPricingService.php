<?php

namespace App\Services\Product;

use App\Models\CompanyPreference;
use App\Models\Product;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Precificação gerencial. O preço recebido/retornado é o total para o cliente. */
class ProductPricingService
{
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'taxes' => ['nullable', 'array', 'max:30'],
            $prefix.'taxes.*.name' => ['required', 'string', 'max:80'],
            $prefix.'taxes.*.rate' => ['required', 'numeric', 'between:0,100'],
            $prefix.'taxes.*.base_percent' => ['required', 'numeric', 'between:0,100'],
            $prefix.'taxes.*.calculation' => ['required', Rule::in(['included', 'added'])],
            $prefix.'taxes.*.starts_on' => ['nullable', 'date_format:Y-m-d'],
            $prefix.'taxes.*.ends_on' => ['nullable', 'date_format:Y-m-d'],
            $prefix.'fee_percent' => ['nullable', 'numeric', 'between:0,100'],
            $prefix.'commission_percent' => ['nullable', 'numeric', 'between:0,100'],
            $prefix.'other_percent' => ['nullable', 'numeric', 'between:0,100'],
        ];
    }

    public function validate(array $settings): array
    {
        $validated = Validator::make($settings, self::rules())->validate();
        // Testa todas as fronteiras de vigência, não apenas as alíquotas de hoje.
        $dates = [now()->toDateString()];
        foreach ($validated['taxes'] ?? [] as $tax) {
            if (! empty($tax['starts_on']) && ! empty($tax['ends_on']) && $tax['ends_on'] < $tax['starts_on']) {
                throw ValidationException::withMessages(['pricing_settings' => 'O fim da vigência não pode anteceder o início.']);
            }
            foreach (['starts_on', 'ends_on'] as $key) {
                if (! empty($tax[$key])) {
                    $dates[] = $tax[$key];
                }
            }
        }
        foreach ($dates as $date) {
            if ($this->burden($this->activeSettings($validated, $date)) >= 1) {
                throw ValidationException::withMessages(['pricing_settings' => 'Impostos e despesas devem deixar uma parcela positiva do preço disponível para cobrir o custo.']);
            }
        }

        return $validated;
    }

    public function settings(Product $product, ?string $date = null): array
    {
        $settings = $product->pricing_settings ?? CompanyPreference::get('product_pricing', (int) $product->company_id, []);

        return $this->activeSettings($settings, $date ?? now()->toDateString());
    }

    public function activeSettings(array $settings, string $date): array
    {
        $settings['taxes'] = array_values(array_filter($settings['taxes'] ?? [], fn (array $tax): bool => (empty($tax['starts_on']) || $tax['starts_on'] <= $date)
            && (empty($tax['ends_on']) || $tax['ends_on'] >= $date)));

        return $settings;
    }

    public function taxRates(array $settings): array
    {
        $rates = ['included' => 0.0, 'added' => 0.0];
        foreach ($settings['taxes'] ?? [] as $tax) {
            $calculation = $tax['calculation'] ?? 'included';
            if (array_key_exists($calculation, $rates)) {
                $rates[$calculation] += (float) ($tax['rate'] ?? 0) / 100 * (float) ($tax['base_percent'] ?? 100) / 100;
            }
        }

        return $rates;
    }

    public function burden(array $settings): float
    {
        $rates = $this->taxRates($settings);

        return ($rates['included'] + $rates['added']) / (1 + $rates['added'])
            + ((float) ($settings['fee_percent'] ?? 0) + (float) ($settings['commission_percent'] ?? 0) + (float) ($settings['other_percent'] ?? 0)) / 100;
    }

    public function suggest(float $cost, float $percent, string $method, array $settings): float
    {
        $available = 1 - $this->burden($settings) - ($method === 'margin' ? $percent / 100 : 0);
        if ($available <= 0) {
            throw ValidationException::withMessages(['profit_margin' => 'A margem desejada, impostos e despesas somam 100% ou mais do preço.']);
        }

        return round($cost * ($method === 'markup' ? 1 + $percent / 100 : 1) / $available, 4);
    }

    public function analyze(float $price, float $cost, array $settings): array
    {
        $rates = $this->taxRates($settings);
        $base = $price / (1 + $rates['added']);
        $tax = round($base * ($rates['included'] + $rates['added']), 2);
        $fee = round($price * (float) ($settings['fee_percent'] ?? 0) / 100, 2);
        $commission = round($price * (float) ($settings['commission_percent'] ?? 0) / 100, 2);
        $other = round($price * (float) ($settings['other_percent'] ?? 0) / 100, 2);
        $contribution = round($price - $cost - $tax - $fee - $commission - $other, 2);

        return [
            'price' => $price, 'base_price' => round($base, 2), 'added_tax' => round($price - $base, 2),
            'cost' => $cost, 'tax' => $tax, 'fee' => $fee, 'commission' => $commission, 'other' => $other,
            'expenses' => round($tax + $fee + $commission + $other, 2),
            'contribution' => $contribution,
            'margin' => $price > 0 ? round($contribution / $price * 100, 2) : null,
        ];
    }
}
