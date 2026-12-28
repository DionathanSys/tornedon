<?php

namespace Tests\Feature\Services\Fiscal;

use App\Enum\Tax\FiscalActivity;
use App\Enum\Tax\TaxRegime;
use App\Filament\Clusters\Inventory\Resources\Products\Pages\ListProducts;
use App\Filament\Clusters\Settings\Pages\FiscalPreparationPage;
use App\Models\Company;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Fiscal\FiscalCompanyPreparationService;
use App\Services\Fiscal\FiscalRegimePeriodService;
use App\Services\Fiscal\FiscalRevenueAssignmentService;
use App\Services\Fiscal\FiscalRevenueService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FiscalCompanyPreparationTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = User::factory()->create();
        $this->company = Company::create(['name' => 'Preparação', 'address' => ['state' => 'SC'],
            'created_by' => $this->actor->id, 'is_active' => true]);
        $this->actor->companies()->attach($this->company, ['role' => 'admin', 'is_active' => true]);
        $this->company->fiscalProfile()->create(['tax_regime' => TaxRegime::SIMPLES_NACIONAL,
            'is_active' => true, 'created_by' => $this->actor->id]);
        $this->actingAs($this->actor);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
    }

    private function inspect(string $date = '2027-01-01'): array
    {
        return app(FiscalCompanyPreparationService::class)->inspect($this->company, $this->actor, $date);
    }

    private function product(string $code = 'P1', array $extra = []): Product
    {
        return Product::create($extra + ['company_id' => $this->company->id, 'created_by' => $this->actor->id,
            'product_code' => $code, 'name' => 'Produto '.$code, 'unit' => 'UN', 'origin_sale_price' => 'free',
            'sale_price_value' => 100, 'is_active' => true, 'is_invoiceable' => true]);
    }

    private function configure(string $name = 'Revenda'): array
    {
        $category = app(FiscalRevenueService::class)->saveCategory($this->company, $this->actor, [
            'code' => 'R', 'name' => $name, 'item_type' => 'product', 'activity_type' => 'Revenda',
            'activity_scope' => FiscalActivity::RESALE->value, 'is_active' => true,
        ]);
        app(FiscalRevenueAssignmentService::class)->saveDefaults($this->company, $this->actor, ['default_resale_category_id' => $category->id]);
        $period = app(FiscalRegimePeriodService::class)->save($this->company, $this->actor, [
            'valid_from' => '2027-01-01', 'valid_until' => '2027-01-31', 'ibs_cbs_regime' => 'simples_das',
        ]);
        app(FiscalRevenueService::class)->saveRate($this->company, $this->actor, $category->id, [
            'fiscal_regime_period_id' => $period->id, 'valid_from' => '2027-01-01', 'valid_until' => '2027-01-31',
            'ibs_rate' => '0', 'cbs_rate' => '0',
        ]);

        return [$category, $period];
    }

    public function test_legacy_catalog_reports_missing_configuration_without_writes_or_invented_history(): void
    {
        $product = $this->product();
        Service::create(['company_id' => $this->company->id, 'created_by' => $this->actor->id,
            'service_code' => 'S1', 'name' => 'Serviço', 'price' => 50, 'is_active' => true]);
        $before = $product->fresh()->getRawOriginal();
        DB::enableQueryLog();
        $report = $this->inspect();
        $writes = collect(DB::getQueryLog())->filter(fn ($query) => preg_match('/^\s*(insert|update|delete|alter|create|drop)\b/i', $query['query']));
        DB::disableQueryLog();
        $this->assertCount(0, $writes);
        $this->assertNull($report['regime']);
        $this->assertNotEmpty($report['configuration_issues']);
        $this->assertSame(1, $report['catalogs']['product']['total']);
        $this->assertSame(0, $report['catalogs']['product']['resolved']);
        $this->assertSame(1, $report['catalogs']['service']['total']);
        $this->assertSame($before, $product->fresh()->getRawOriginal());
        $this->assertDatabaseCount('fiscal_regime_periods', 0);
        $this->assertDatabaseCount('fiscal_documents', 0);
    }

    public function test_manual_defaults_cover_existing_items_without_copying_and_zero_rates_are_present(): void
    {
        $product = $this->product();
        $this->configure();
        $january = $this->inspect();
        $this->assertSame(1, $january['catalogs']['product']['resolved']);
        $this->assertSame(1, $january['catalogs']['product']['profile']);
        $this->assertSame([], $january['catalogs']['product']['rate_reviews']);
        $this->assertNull($product->fresh()->fiscal_revenue_category_id);
        $february = $this->inspect('2027-02-01');
        $this->assertNull($february['regime']);
        $this->assertCount(1, $february['catalogs']['product']['rate_reviews']);
    }

    public function test_invalid_explicit_exception_does_not_fall_back_to_valid_default(): void
    {
        [$category] = $this->configure();
        $invalid = $category->replicate();
        $invalid->fill(['code' => 'X', 'name' => 'Inativo', 'is_active' => false])->save();
        $product = $this->product();
        // Simulate an existing legacy inconsistency, rather than bypassing the normal validator in the UI.
        DB::table('products')->where('id', $product->id)->update(['fiscal_revenue_category_id' => $invalid->id]);
        $summary = $this->inspect()['catalogs']['product'];
        $this->assertSame(0, $summary['resolved']);
        $this->assertSame(1, array_sum($summary['issues']));
        $this->assertSame($invalid->id, $product->fresh()->fiscal_revenue_category_id);
    }

    public function test_inventory_is_tenant_scoped_and_excludes_inactive_deleted_and_non_invoiceable_items(): void
    {
        $this->product();
        $this->product('inactive', ['is_active' => false]);
        $this->product('internal', ['is_invoiceable' => false]);
        $this->product('deleted')->delete();
        $other = Company::create(['name' => 'Outra', 'address' => ['state' => 'SC'], 'created_by' => $this->actor->id]);
        $this->product('other', ['company_id' => $other->id]);
        $this->assertSame(1, $this->inspect()['catalogs']['product']['total']);
        $this->expectException(HttpException::class);
        app(FiscalCompanyPreparationService::class)->inspect($other, $this->actor, '2027-01-01');
    }

    public function test_settings_permission_is_required_even_when_the_user_can_view_fiscal_documents(): void
    {
        $this->actor->companyAccesses()->create(['company_id' => $this->company->id, 'navigation' => [],
            'panels' => ['admin' => true], 'permissions' => ['fiscal_documents.view']]);
        Livewire::test(FiscalPreparationPage::class)->assertForbidden();
        $this->expectException(HttpException::class);
        $this->inspect();
    }

    public function test_revoked_membership_is_rechecked_with_a_previously_loaded_actor(): void
    {
        $this->inspect();
        $this->actor->companies()->updateExistingPivot($this->company->id, ['is_active' => false]);
        $this->expectException(HttpException::class);
        $this->inspect();
    }

    public function test_pre_transition_date_is_not_accepted(): void
    {
        $this->expectException(ValidationException::class);
        $this->inspect('2026-12-31');
    }

    public function test_pending_link_filters_out_non_invoiceable_products(): void
    {
        $pending = $this->product();
        $excluded = $this->product('P2', ['is_invoiceable' => false]);
        Livewire::test(FiscalPreparationPage::class)->assertSee('Revisar pendências');
        Livewire::withQueryParams(['filters' => ['fiscal_pending' => ['date' => '2027-01-01']]])
            ->test(ListProducts::class)->assertCanSeeTableRecords([$pending])->assertCanNotSeeTableRecords([$excluded]);
    }

    public function test_page_inspects_on_open_escapes_catalog_text_and_refreshes_by_date(): void
    {
        $this->assertContains(FiscalPreparationPage::class, Filament::getPanel('admin')->getPages());
        $this->product();
        $this->configure('<script>alert(1)</script>');
        Livewire::test(FiscalPreparationPage::class)->assertSet('report.date', '2027-01-01')
            ->assertSet('report.catalogs.product.resolved', 1)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('Este inventário não calcula impostos nem certifica emissão.')
            ->set('data.date', '2027-02-01')->call('inspect')->assertHasNoErrors()
            ->assertSee('01/02/2027')->assertSet('report.regime_valid', false);
    }

    public function test_service_exception_is_resolved_separately_without_copying_product_defaults(): void
    {
        $this->configure();
        $category = app(FiscalRevenueService::class)->saveCategory($this->company, $this->actor, [
            'code' => 'S', 'name' => 'Serviços', 'item_type' => 'service', 'activity_type' => 'Manutenção', 'is_active' => true,
        ]);
        Service::create(['company_id' => $this->company->id, 'created_by' => $this->actor->id,
            'service_code' => 'S1', 'name' => 'Serviço', 'price' => 50, 'is_active' => true,
            'fiscal_revenue_category_id' => $category->id]);
        $summary = $this->inspect()['catalogs']['service'];
        $this->assertSame(1, $summary['item']);
        $this->assertSame(0, $summary['profile']);
        $this->assertSame([], $summary['issues']);
        $this->assertCount(1, $summary['rate_reviews']);
    }

    public function test_inventory_accumulates_results_across_batch_boundaries(): void
    {
        $this->configure();
        $template = $this->product()->fresh()->getRawOriginal();
        unset($template['id']);
        $rows = [];
        foreach (range(2, 501) as $id) {
            $rows[] = array_replace($template, ['product_code' => 'P'.$id]);
        }
        foreach (array_chunk($rows, 100) as $batch) {
            DB::table('products')->insert($batch);
        }
        $summary = $this->inspect()['catalogs']['product'];
        $this->assertSame(501, $summary['total']);
        $this->assertSame(501, $summary['profile']);
        $this->assertSame([], $summary['issues']);
        $this->assertSame([], $summary['rate_reviews']);
    }

    public function test_catalog_queries_are_bounded_within_a_batch(): void
    {
        $this->configure();
        $this->product();
        DB::enableQueryLog();
        $this->inspect();
        $one = count(DB::getQueryLog());
        DB::disableQueryLog();
        foreach (range(2, 25) as $id) {
            $this->product('P'.$id);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $report = $this->inspect();
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame(25, $report['catalogs']['product']['resolved']);
        $this->assertSame($one, $many, 'O diagnóstico não deve consultar configuração por item.');
    }
}
