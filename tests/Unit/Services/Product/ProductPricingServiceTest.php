<?php

namespace Tests\Unit\Services\Product;

use App\Services\Product\ProductPricingService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductPricingServiceTest extends TestCase
{
    public function test_markup_and_margin_have_distinct_meanings(): void
    {
        $pricing = new ProductPricingService;
        $this->assertSame(130.0, $pricing->suggest(100, 30, 'markup', []));
        $this->assertSame(142.8571, $pricing->suggest(100, 30, 'margin', []));
    }

    public function test_outside_tax_inside_tax_and_fees_are_covered_by_target_margin(): void
    {
        $pricing = new ProductPricingService;
        $settings = ['taxes' => [
            ['name' => 'CBS', 'rate' => 10, 'base_percent' => 100, 'calculation' => 'added'],
            ['name' => 'Tributo por dentro', 'rate' => 5, 'base_percent' => 50, 'calculation' => 'included'],
        ], 'fee_percent' => 2, 'commission_percent' => 3, 'other_percent' => 1];
        $price = $pricing->suggest(100, 30, 'margin', $settings);
        $analysis = $pricing->analyze($price, 100, $settings);
        $this->assertEqualsWithDelta(30, $analysis['margin'], 0.01);
        $this->assertEqualsWithDelta($price, $analysis['base_price'] + $analysis['added_tax'], 0.01);
        $this->assertEqualsWithDelta($analysis['base_price'] * 0.125, $analysis['tax'], 0.01);
    }

    public function test_future_and_expired_rules_do_not_accumulate(): void
    {
        $pricing = new ProductPricingService;
        $old = ['name' => 'Antigo', 'rate' => 10, 'base_percent' => 100, 'calculation' => 'included', 'ends_on' => '2026-12-31'];
        $new = ['name' => 'Novo', 'rate' => 20, 'base_percent' => 100, 'calculation' => 'added', 'starts_on' => '2027-01-01'];
        $settings = $pricing->activeSettings(['taxes' => [$old, $new]], '2027-01-01');
        $this->assertSame([$new], $settings['taxes']);
        $this->assertSame(20.0, $pricing->analyze(120, 0, $settings)['tax']);
    }

    public function test_impossible_margin_is_rejected_instead_of_dividing_by_zero(): void
    {
        $this->expectException(ValidationException::class);
        (new ProductPricingService)->suggest(100, 90, 'margin', ['fee_percent' => 10]);
    }

    public function test_invalid_future_burden_is_rejected_even_if_not_active_today(): void
    {
        $this->expectException(ValidationException::class);
        (new ProductPricingService)->validate(['taxes' => [
            ['name' => 'Futuro', 'rate' => 100, 'base_percent' => 100, 'calculation' => 'included', 'starts_on' => '2090-01-01'],
        ]]);
    }
}
