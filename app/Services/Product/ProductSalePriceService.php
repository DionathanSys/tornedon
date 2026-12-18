<?php

namespace App\Services\Product;

use App\Enum\Product\OriginSalePrice;
use App\Models\Product;
use App\Models\ProductStock;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Resolve o preço de venda de um produto com base em sua configuração (origin_sale_price),
 * e nos dados de custo registrados no estoque (average_cost, last_cost).
 */
class ProductSalePriceService
{
    /**
     * Obtém o preço de venda calculado para o produto.
     *
     * Retorna null para preço livre ou quando a configuração não permite um preço calculável.
     *
     * @param  Product  $product  Produto com origin_sale_price e profit_margin carregados
     * @param  ProductStock|null  $stock  Registro de estoque (necessário para CALCULATED e CALCULATED_II)
     */
    public function resolve(int|Product $product, ?ProductStock $stock = null, ?string $unit = null): ?float
    {
        if (is_int($product)) {
            $product = Product::with('stock')->find($product);
            if (! $product) {
                Log::warning('ProductSalePriceService: Produto não encontrado', [
                    'metodo' => __METHOD__.'@'.__LINE__,
                    'product_id' => $product,
                ]);

                return null;
            }
        }

        $origin = $product->origin_sale_price;

        if ($origin === null) {
            Log::debug('ProductSalePriceService: origin_sale_price não definido, retornando null', [
                'metodo' => __METHOD__.'@'.__LINE__,
                'product_id' => $product->id,
            ]);

            return 0;
        }

        try {
            $price = match ($origin) {
                OriginSalePrice::FIXED => $this->resolveFixed($product),
                OriginSalePrice::CALCULATED => $this->resolveCalculated($product, $stock ?? $product->stock),
                OriginSalePrice::CALCULATED_II => $this->resolveCalculatedII($product, $stock ?? $product->stock),
                OriginSalePrice::FREE => null,
            };
        } catch (ValidationException $exception) {
            Log::warning('Precificação sem solução: revise margem, impostos e despesas.', ['product_id' => $product->id, 'errors' => $exception->errors()]);

            return null;
        }

        // Garante que o preço calculado nunca seja inferior ao mínimo de venda configurado
        if ($price !== null && $product->min_sale_price > 0) {
            $minPrice = (float) $product->min_sale_price;
            if ($price < $minPrice) {
                Log::debug('ProductSalePriceService: Preço calculado abaixo do mínimo, usando min_sale_price', [
                    'metodo' => __METHOD__.'@'.__LINE__,
                    'product_id' => $product->id,
                    'calculated' => $price,
                    'min_sale_price' => $minPrice,
                ]);
                $price = $minPrice;
            }
        }

        return $price !== null && $unit !== null
            ? app(ProductUnitConversionService::class)->convertPrice($product, $price, $product->unit->value, $unit)
            : $price;
    }

    /**
     * Resolve o preço de venda para um produto pelo ID.
     * Carrega automaticamente o estoque da mesma empresa do produto.
     */
    public function resolveById(int $productId): ?float
    {
        $product = Product::with('stock')->find($productId);

        if (! $product) {
            Log::warning('ProductSalePriceService: Produto não encontrado', [
                'metodo' => __METHOD__.'@'.__LINE__,
                'product_id' => $productId,
            ]);

            return null;
        }

        return $this->resolve($product, $product->stock);
    }

    /**
     * Retorna o preço mínimo de venda configurado para um produto pelo ID.
     * Retorna 0 quando não há preço mínimo definido.
     */
    public function getMinSalePriceById(int $productId, ?string $unit = null): float
    {
        $product = Product::find($productId);

        if (! $product || ! $product->min_sale_price || $product->min_sale_price <= 0) {
            return 0;
        }

        return app(ProductUnitConversionService::class)->convertPrice(
            $product, (float) $product->min_sale_price, $product->unit->value, $unit ?? $product->unit->value,
        );
    }

    /**
     * FIXED: usa o valor fixo cadastrado no produto.
     */
    private function resolveFixed(Product $product): float
    {
        return (float) ($product->sale_price_value ?? 0);
    }

    /**
     * CALCULATED: custo médio com acréscimo ou margem, cobrindo tributos/despesas configurados.
     * Se o estoque não for carregado ou não existir, retorna 0.
     */
    private function resolveCalculated(Product $product, ?ProductStock $stock): float
    {
        if ($stock === null) {
            Log::warning('ProductSalePriceService: CALCULATED sem estoque disponível para o produto', [
                'metodo' => __METHOD__.'@'.__LINE__,
                'product_id' => $product->id,
            ]);

            return 0;
        }

        $cost = (float) ($stock->average_cost ?? 0);
        $margin = (float) ($product->profit_margin ?? 0);

        if ($cost === 0.0) {
            Log::debug('ProductSalePriceService: CALCULATED sem custo médio disponível', [
                'metodo' => __METHOD__.'@'.__LINE__,
                'product_id' => $product->id,
            ]);
        }

        return app(ProductPricingService::class)->suggest($cost, $margin, $product->pricing_method ?? 'markup', app(ProductPricingService::class)->settings($product));
    }

    /**
     * CALCULATED_II: último custo com acréscimo ou margem, cobrindo tributos/despesas configurados.
     * Fallback para average_cost quando last_cost não estiver disponível.
     * Se o estoque não for carregado ou não existir, retorna 0.
     */
    private function resolveCalculatedII(Product $product, ?ProductStock $stock): float
    {
        if ($stock === null) {
            Log::warning('ProductSalePriceService: CALCULATED_II sem estoque disponível para o produto', [
                'metodo' => __METHOD__.'@'.__LINE__,
                'product_id' => $product->id,
            ]);

            return 0;
        }

        $lastCost = (float) ($stock->last_cost ?? 0);
        $averageCost = (float) ($stock->average_cost ?? 0);

        // Fallback para custo médio se o último custo não estiver disponível
        $cost = $lastCost > 0 ? $lastCost : $averageCost;
        $margin = (float) ($product->profit_margin ?? 0);

        if ($cost === 0.0) {
            Log::debug('ProductSalePriceService: CALCULATED_II sem custo disponível (last_cost e average_cost zerados)', [
                'metodo' => __METHOD__.'@'.__LINE__,
                'product_id' => $product->id,
            ]);
        }

        return app(ProductPricingService::class)->suggest($cost, $margin, $product->pricing_method ?? 'markup', app(ProductPricingService::class)->settings($product));
    }
}
