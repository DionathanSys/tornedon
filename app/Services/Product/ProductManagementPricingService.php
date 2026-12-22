<?php

namespace App\Services\Product;

use App\Enum\Product\OriginSalePrice;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\User;
use App\Services\Product\Validators\ProductValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductManagementPricingService
{
    public const FIELDS = ['origin_sale_price', 'pricing_method', 'profit_margin', 'sale_price_value'];

    public function simulate(Product $product, array $input): array
    {
        $input = $this->validateInput($input);
        $cost = (float) ($input['basis'] === 'last' ? $product->stock?->last_cost : $product->stock?->average_cost);
        if ($cost <= 0) {
            throw ValidationException::withMessages(['basis' => $input['basis'] === 'last' ? 'Registre o último custo de compra para usar esta referência.' : 'Registre o custo médio para simular a rentabilidade.']);
        }
        $pricing = app(ProductPricingService::class);
        $settings = $pricing->settings($product);
        $suggested = max((float) $product->min_sale_price, $pricing->suggest($cost, (float) $input['percent'], $input['method'], $settings));
        $price = filled($input['price'] ?? null) ? (float) $input['price'] : round($suggested, 2);
        $breakEven = $pricing->suggest($cost, 0, 'markup', $settings);

        return [
            ...$pricing->analyze($price, $cost, $settings),
            'suggested' => round($suggested, 2), 'basis' => $input['basis'],
            'break_even' => ceil(($breakEven - 0.00000001) * 100) / 100,
            'discount_amount' => round(max(0, $price - $suggested), 2),
            'discount_percent' => $price > 0 ? round(max(0, ($price - $suggested) / $price * 100), 2) : 0,
            'below_minimum' => $price + 0.00001 < (float) $product->min_sale_price,
            'below_target' => round($price, 2) + 0.005 < round($suggested, 2),
        ];
    }

    public function metrics(Product $product): array
    {
        $pricing = app(ProductPricingService::class);
        $settings = $pricing->settings($product);
        $price = app(ProductSalePriceService::class)->resolve($product, $product->stock);
        $cost = (float) $product->stock?->average_cost;
        $analysis = $cost > 0 && $price !== null ? $pricing->analyze($price, $cost, $settings) : null;
        $target = $lastTarget = null;
        try {
            $target = $cost > 0 ? $pricing->suggest($cost, (float) $product->profit_margin, $product->pricing_method ?? 'markup', $settings) : null;
            $lastTarget = (float) $product->stock?->last_cost > 0 ? $pricing->suggest((float) $product->stock->last_cost, (float) $product->profit_margin, $product->pricing_method ?? 'markup', $settings) : null;
        } catch (ValidationException) {
            // A regra inválida é exibida como pendência, nunca como margem zero.
        }
        $below = $price !== null && $target !== null && round($price, 2) + 0.005 < round($target, 2);
        $loss = $analysis !== null && $analysis['contribution'] < -0.005;
        $costRise = $cost > 0 && (float) $product->stock?->last_cost > $cost + 0.0001
            && $price !== null && $lastTarget !== null && round($price, 2) + 0.005 < round($lastTarget, 2);
        $low = $product->has_stock_control && $product->stock && (float) $product->stock->quantity_available <= (float) $product->stock->quantity_minimum;

        return [
            'price' => $price, 'analysis' => $analysis, 'missing_cost' => $cost <= 0,
            'below_target' => $below, 'loss' => $loss, 'cost_rise' => $costRise, 'low_stock' => (bool) $low,
            'invalid_pricing' => $price === null && $product->origin_sale_price !== OriginSalePrice::FREE,
            'invalid_target' => $cost > 0 && $target === null,
            'target_price' => $target, 'last_target_price' => $lastTarget,
        ];
    }

    public function review(Product $product, array $input, User $user, Company $company): array
    {
        app(ProductInventoryService::class)->authorize($product, $user, $company, 'products.update');
        $input = $this->validateInput($input);
        $simulation = $this->simulate($product, $input);

        return [
            'product_id' => $product->id, 'product_name' => $product->name,
            'input' => $input, 'simulation' => $simulation,
            'old_price' => app(ProductSalePriceService::class)->resolve($product, $product->stock),
            'old_origin' => $product->origin_sale_price?->description() ?? 'Não configurado',
            'fingerprint' => $this->fingerprint($product),
        ];
    }

    public function apply(array $review, array $data, User $user, Company $company): Product
    {
        $data = Validator::make($data, [
            'mode' => ['required', Rule::in(['fixed', 'automatic'])],
            'reason' => ['required', 'string', 'max:500'],
        ])->validate();

        return DB::transaction(function () use ($review, $data, $user, $company): Product {
            $product = Product::where('company_id', $company->id)->lockForUpdate()->findOrFail($review['product_id']);
            app(ProductInventoryService::class)->authorize($product, $user, $company, 'products.update');
            $product->setRelation('stock', ProductStock::where('company_id', $company->id)->where('product_id', $product->id)->lockForUpdate()->first());
            if (($review['fingerprint'] ?? '') !== $this->fingerprint($product)) {
                throw ValidationException::withMessages(['mode' => 'O produto, os custos ou as alíquotas mudaram. Feche esta prévia e simule novamente.']);
            }
            $simulation = $this->simulate($product, $review['input']);
            if ($data['mode'] === 'fixed' && $simulation['below_minimum']) {
                throw ValidationException::withMessages(['mode' => 'O preço testado está abaixo do preço mínimo cadastrado.']);
            }
            $values = [
                'pricing_method' => $review['input']['method'], 'profit_margin' => (float) $review['input']['percent'],
                'origin_sale_price' => $data['mode'] === 'fixed' ? 'fixed' : ($review['input']['basis'] === 'last' ? 'calculated_ii' : 'calculated'),
            ];
            if ($data['mode'] === 'fixed') {
                $values['sale_price_value'] = round($simulation['price'], 2);
            }
            $values = ProductValidator::validateUpdate($values, $product->id, $company->id);
            $before = $product->only(self::FIELDS);
            $product->fill($values);
            if (! $product->isDirty(self::FIELDS)) {
                return $product;
            }
            $product->updated_by = $user->id;
            $product->save();
            app(ProductInventoryService::class)->record($product, 'product.pricing.updated', 'Precificação aplicada pela gestão de produtos',
                $before, $product->only(self::FIELDS), $user, [
                    'reason' => trim($data['reason']), 'mode' => $data['mode'], 'basis' => $review['input']['basis'],
                    'reference_cost' => $simulation['cost'], 'settings' => app(ProductPricingService::class)->settings($product),
                    'old_price' => $review['old_price'], 'new_price' => app(ProductSalePriceService::class)->resolve($product, $product->stock),
                ]);

            return $product;
        }, 3);
    }

    private function validateInput(array $input): array
    {
        return Validator::make($input, [
            'method' => ['required', Rule::in(['markup', 'margin'])],
            'basis' => ['required', Rule::in(['average', 'last'])],
            'percent' => ['required', 'numeric', 'between:0,100'],
            'price' => ['nullable', 'numeric', 'min:0'],
        ])->validate();
    }

    private function fingerprint(Product $product): string
    {
        return hash('sha256', json_encode([
            $product->only([...self::FIELDS, 'min_sale_price', 'pricing_settings', 'company_id', 'unit']),
            $product->stock?->only(['id', 'average_cost', 'last_cost']),
            app(ProductPricingService::class)->settings($product),
        ], JSON_THROW_ON_ERROR));
    }
}
