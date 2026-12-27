<?php

namespace Tests\Feature\Services\Fiscal;

use App\Enum\Tax\FiscalActivity;
use App\Enum\Tax\TaxRegime;
use App\Filament\Clusters\Inventory\Resources\Products\Pages\EditProduct;
use App\Filament\Clusters\Inventory\Resources\Products\Pages\ListProducts;
use App\Filament\Clusters\Sales\Resources\Services\Pages\EditService;
use App\Filament\Clusters\Sales\Resources\Services\Pages\ListServices;
use App\Filament\Clusters\Settings\Pages\FiscalProfileSettingsPage;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Models\FiscalRevenueCategory;
use App\Models\Partner;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Models\Service;
use App\Models\User;
use App\Services\Fiscal\FiscalRevenueAssignmentService;
use App\Services\Fiscal\FiscalRevenueCategoryResolver;
use App\Services\Fiscal\FiscalRevenueService;
use App\Services\Product\ProductService;
use App\Services\Service\ServiceService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FiscalRevenueAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Company $company;

    private FiscalRevenueCategoryResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = User::factory()->create();
        $this->company = $this->tenant('A');
        $this->actingAs($this->actor);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
        $this->resolver = app(FiscalRevenueCategoryResolver::class);
    }

    private function tenant(string $suffix): Company
    {
        $company = Company::create(['name' => 'Empresa '.$suffix, 'address' => ['state' => 'SC'], 'created_by' => $this->actor->id]);
        $this->actor->companies()->attach($company, ['role' => 'admin', 'is_active' => true]);
        $company->fiscalProfile()->create(['tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'is_active' => true, 'created_by' => $this->actor->id]);

        return $company;
    }

    private function category(FiscalActivity $activity, ?Company $company = null): FiscalRevenueCategory
    {
        return app(FiscalRevenueService::class)->saveCategory($company ?? $this->company, $this->actor, [
            'code' => $activity->value, 'name' => $activity->label(), 'item_type' => $activity->itemType(),
            'activity_scope' => $activity->value, 'activity_type' => $activity->label(), 'is_active' => true,
        ]);
    }

    private function product(string $code = 'P1', array $extra = []): Product
    {
        return Product::create($extra + ['company_id' => $this->company->id, 'created_by' => $this->actor->id,
            'product_code' => $code, 'name' => 'Produto '.$code, 'unit' => 'UN', 'origin_sale_price' => 'free', 'sale_price_value' => 100]);
    }

    private function service(): Service
    {
        return Service::create(['company_id' => $this->company->id, 'created_by' => $this->actor->id,
            'service_code' => 'S1', 'name' => 'Manutenção', 'price' => 200]);
    }

    private function origin(Product $product): RequisitionItem
    {
        $customer = Partner::create(['name' => 'Cliente', 'document_type' => 'CPF', 'document_number' => '12345678909', 'created_by' => $this->actor->id]);
        $order = ProductionOrder::create(['company_id' => $this->company->id, 'created_by' => $this->actor->id,
            'customer_id' => $customer->id, 'status' => 'queued', 'destination_type' => 'direct_delivery']);
        $requisition = Requisition::create(['company_id' => $this->company->id, 'created_by' => $this->actor->id,
            'customer_id' => $customer->id, 'number' => 'REQ-1', 'production_order_id' => $order->id,
            'sale_date' => today(), 'status' => 'open', 'stock_consumed' => false]);

        return RequisitionItem::create(['requisition_id' => $requisition->id, 'product_id' => $product->id,
            'quantity' => 1, 'unit_price' => 100, 'unit_of_measure' => 'UN', 'created_by' => $this->actor->id]);
    }

    public function test_defaults_apply_to_existing_catalog_and_follow_changes_without_rewriting_items(): void
    {
        $product = $this->product();
        $service = $this->service();
        $resale = $this->category(FiscalActivity::RESALE);
        $serviceCategory = $this->category(FiscalActivity::SERVICE);
        $page = Livewire::test(FiscalProfileSettingsPage::class)
            ->set('defaultsData.default_resale_category_id', $resale->id)
            ->set('defaultsData.default_service_category_id', $serviceCategory->id)
            ->call('saveDefaults')->assertHasNoErrors();
        $this->assertSame($resale->id, $this->resolver->resolve($this->company, $product)['category']->id);
        $this->assertSame($serviceCategory->id, $this->resolver->resolve($this->company, $service)['category']->id);
        $this->assertNull($product->fresh()->fiscal_revenue_category_id);
        $this->assertNull($service->fresh()->fiscal_revenue_category_id);
        $resale->replicate()->fill(['code' => 'R2', 'name' => 'Nova revenda'])->save();
        $other = FiscalRevenueCategory::where('code', 'R2')->sole();
        $page->set('defaultsData.default_resale_category_id', $other->id)->call('saveDefaults')->assertHasNoErrors();
        $this->assertSame($other->id, $this->resolver->resolve($this->company, $product)['category']->id);
        $this->assertDatabaseHas('audit_entries', ['event' => 'fiscal_revenue_defaults.updated', 'actor_user_id' => $this->actor->id]);
    }

    public function test_production_origin_and_custom_indicator_choose_distinct_defaults(): void
    {
        $own = $this->category(FiscalActivity::MANUFACTURING);
        $custom = $this->category(FiscalActivity::CUSTOM_MANUFACTURING);
        app(FiscalRevenueAssignmentService::class)->saveDefaults($this->company, $this->actor, [
            'default_manufacturing_category_id' => $own->id, 'default_custom_manufacturing_category_id' => $custom->id,
        ]);
        $product = $this->product();
        $origin = $this->origin($product);
        $result = $this->resolver->resolve($this->company, $product, $origin);
        $this->assertSame($own->id, $result['category']->id);
        $this->assertSame($origin->id, $result['requisition_item_id']);
        $product->update(['is_custom_manufacturing' => true]);
        $this->assertSame($own->id, $this->resolver->resolve($this->company, $product, $origin)['category']->id);
        $product->update(['fiscal_activity' => 'custom_manufacturing']);
        $this->assertSame($custom->id, $this->resolver->resolve($this->company, $product, $origin)['category']->id);
        $fiscalItem = new FiscalDocumentItem(['product_id' => $product->id, 'requisition_item_id' => $origin->id]);
        $fiscalItem->setRelation('fiscalDocument', new FiscalDocument([
            'company_id' => $this->company->id, 'document_type' => 'nfe', 'issued_at' => '2027-01-01',
        ]));
        $resolved = $this->resolver->resolveFiscalItem($fiscalItem);
        $this->assertSame($origin->id, $resolved['requisition_item_id']);
        $this->assertSame($custom->id, $resolved['category']->id);
    }

    public function test_explicit_resale_conflicts_with_production_origin(): void
    {
        $product = $this->product('P1', ['fiscal_activity' => 'resale']);
        $origin = $this->origin($product);
        $this->expectException(ValidationException::class);
        $this->resolver->resolve($this->company, $product, $origin);
    }

    public function test_exception_persists_through_product_service_and_can_be_removed(): void
    {
        $category = $this->category(FiscalActivity::RESALE);
        $productService = app(ProductService::class);
        $product = $productService->create(['company_id' => $this->company->id, 'name' => 'Produto exceção', 'unit' => 'UN',
            'fiscal_revenue_category_id' => $category->id, 'fiscal_activity' => 'resale', 'ibs_cbs_classification_code' => '000001'], $this->actor->id);
        $this->assertNotNull($product, $productService->getMessage());
        $this->assertSame('000001', $product->fresh()->ibs_cbs_classification_code);
        $this->assertSame(FiscalActivity::RESALE, $product->fiscal_activity);
        $result = $this->resolver->resolve($this->company, $product);
        $this->assertSame('item', $result['source']);
        $this->assertSame('000', $result['cst']);
        $productService->update($product, ['fiscal_revenue_category_id' => null], $this->actor->id);
        $this->assertNull($product->fresh()->fiscal_revenue_category_id);
    }

    public function test_service_keeps_manual_codes_and_rejects_product_only_classification(): void
    {
        $category = $this->category(FiscalActivity::SERVICE);
        $service = app(ServiceService::class)->create(['company_id' => $this->company->id, 'name' => 'Manutenção fiscal', 'price' => 200,
            'fiscal_revenue_category_id' => $category->id, 'ibs_cbs_classification_code' => '000001', 'ibs_cbs_operation_code' => '000001'], $this->actor->id);
        $this->assertNotNull($service);
        $this->assertSame('000001', $service->fresh()->ibs_cbs_operation_code);
        $this->assertSame('000', $this->resolver->resolve($this->company, $service)['cst']);
        $this->expectException(ValidationException::class);
        $service->update(['ibs_cbs_classification_code' => '000003']);
    }

    public function test_inactive_specific_category_is_a_pending_configuration_not_a_silent_fallback(): void
    {
        $category = $this->category(FiscalActivity::RESALE);
        $product = $this->product('P1', ['fiscal_revenue_category_id' => $category->id]);
        $category->update(['is_active' => false]);
        $this->expectException(ValidationException::class);
        $this->resolver->resolve($this->company, $product);
    }

    public function test_defaults_and_items_reject_cross_tenant_categories_even_for_shared_user(): void
    {
        $other = $this->tenant('B');
        $foreign = $this->category(FiscalActivity::RESALE, $other);
        try {
            app(FiscalRevenueAssignmentService::class)->saveDefaults($this->company, $this->actor, ['default_resale_category_id' => $foreign->id]);
            $this->fail('Padrão de outra empresa aceito.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('default_resale_category_id', $exception->errors());
        }
        $this->expectException(ValidationException::class);
        $this->product('P1', ['fiscal_revenue_category_id' => $foreign->id]);
    }

    public function test_kind_mismatch_cannot_be_assigned_as_a_default(): void
    {
        $category = $this->category(FiscalActivity::SERVICE);
        $this->expectException(ValidationException::class);
        app(FiscalRevenueAssignmentService::class)->saveDefaults($this->company, $this->actor, ['default_resale_category_id' => $category->id]);
    }

    public function test_bulk_assignment_is_atomic_and_can_restore_inheritance(): void
    {
        $category = $this->category(FiscalActivity::RESALE);
        $product = $this->product();
        $custom = $this->product('P2', ['is_custom_manufacturing' => true]);
        $bulk = app(FiscalRevenueAssignmentService::class);
        try {
            $bulk->assignBulk($this->company, $this->actor, 'product', [$product->id, $custom->id], $category->id);
            $this->fail('Não pode aceitar enquadramento de revenda na encomenda.');
        } catch (ValidationException) {
            $this->assertNull($product->fresh()->fiscal_revenue_category_id);
        }
        $this->assertSame(1, $bulk->assignBulk($this->company, $this->actor, 'product', [$product->id], $category->id));
        $this->assertSame($category->id, $product->fresh()->fiscal_revenue_category_id);
        $bulk->assignBulk($this->company, $this->actor, 'product', [$product->id], null);
        $this->assertNull($product->fresh()->fiscal_revenue_category_id);
    }

    public function test_assigned_category_cannot_change_its_activity_scope(): void
    {
        $category = $this->category(FiscalActivity::RESALE);
        $this->product('P1', ['fiscal_revenue_category_id' => $category->id]);
        $this->expectException(ValidationException::class);
        app(FiscalRevenueService::class)->saveCategory($this->company, $this->actor,
            ['activity_scope' => 'manufacturing'] + $category->getAttributes(), $category->id);
    }

    public function test_classification_validity_is_checked_for_the_operation_date(): void
    {
        $category = $this->category(FiscalActivity::RESALE);
        $product = $this->product('P1', ['fiscal_revenue_category_id' => $category->id, 'ibs_cbs_classification_code' => '000001']);
        $this->expectException(ValidationException::class);
        $this->resolver->resolve($this->company, $product, date: CarbonImmutable::parse('2024-01-01'));
    }

    public function test_settings_permission_is_required_by_the_service(): void
    {
        $this->actor->companies()->updateExistingPivot($this->company->id, ['access_mode' => 'roles']);
        $this->expectException(HttpException::class);
        app(FiscalRevenueAssignmentService::class)->saveDefaults($this->company, $this->actor, []);
    }

    public function test_edit_screens_save_fiscal_exceptions_and_bulk_actions_restore_inheritance(): void
    {
        $category = $this->category(FiscalActivity::RESALE);
        $product = $this->product();
        Livewire::test(EditProduct::class, ['record' => (string) $product->id])
            ->set('data.sale_unit', 'UN')
            ->set('data.fiscal_revenue_category_id', $category->id)
            ->set('data.fiscal_activity', 'resale')
            ->set('data.ibs_cbs_classification_code', '000001')
            ->call('save')->assertHasNoErrors();
        $this->assertSame($category->id, $product->fresh()->fiscal_revenue_category_id);
        Livewire::test(ListProducts::class)
            ->callTableBulkAction('assignFiscalRevenueCategory', [$product], ['fiscal_revenue_category_id' => null])
            ->assertHasNoErrors();
        $this->assertNull($product->fresh()->fiscal_revenue_category_id);

        $serviceCategory = $this->category(FiscalActivity::SERVICE);
        $service = $this->service();
        Livewire::test(EditService::class, ['record' => (string) $service->id])
            ->set('data.fiscal_revenue_category_id', $serviceCategory->id)
            ->set('data.ibs_cbs_classification_code', '000001')
            ->set('data.ibs_cbs_operation_code', '000001')
            ->set('data.iss_withheld', '0')
            ->set('data.ibs_cbs_personal_use', '0')
            ->call('save')->assertHasNoErrors();
        $this->assertSame($serviceCategory->id, $service->fresh()->fiscal_revenue_category_id);
        $this->assertSame('000001', $service->fresh()->ibs_cbs_operation_code);
        $this->assertFalse($service->fresh()->iss_withheld);
        $this->assertFalse($service->fresh()->ibs_cbs_personal_use);
        Livewire::test(ListServices::class)
            ->callTableBulkAction('assignFiscalRevenueCategory', [$service], ['fiscal_revenue_category_id' => null])
            ->assertHasNoErrors();
        $this->assertNull($service->fresh()->fiscal_revenue_category_id);
    }
}
