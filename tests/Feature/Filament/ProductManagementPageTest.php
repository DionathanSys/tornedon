<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\ProductManagement;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\CompanyPreference;
use App\Models\CompanyRole;
use App\Models\CompanyRoleAssignment;
use App\Models\Partner;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Product\ProductManagementPricingService;
use App\Services\Product\ProductSalePriceService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProductManagementPageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->company = Company::factory()->create(['is_active' => true]);
        $this->user->companies()->attach($this->company, ['role' => 'owner', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        Filament::bootCurrentPanel();
        $this->product = Product::factory()->create([
            'company_id' => $this->company->id, 'created_by' => $this->user->id,
            'name' => 'Produto do painel lateral', 'description' => 'Descrição exclusiva do produto selecionado',
            'unit' => 'UN', 'sale_unit' => 'UN', 'has_stock_control' => true,
            'origin_sale_price' => 'calculated', 'pricing_method' => 'markup', 'profit_margin' => 30,
        ]);
        ProductStock::create([
            'company_id' => $this->company->id, 'product_id' => $this->product->id, 'created_by' => $this->user->id,
            'quantity_total' => 20, 'quantity_reserved' => 2, 'average_cost' => 100, 'last_cost' => 110,
            'is_active' => true,
        ]);
    }

    public function test_page_lists_products_and_opens_details_without_leaving_the_page(): void
    {
        $this->get(ProductManagement::getUrl(tenant: $this->company))->assertOk()->assertSee('Gestão de produtos');
        $inactive = Product::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);
        Livewire::test(ProductManagement::class)
            ->assertSuccessful()->assertSee('Selecione um produto')
            ->assertCanSeeTableRecords([$this->product, $inactive])
            ->callAction(TestAction::make('selectProduct')->table($this->product))
            ->assertSet('selectedProductId', $this->product->id)
            ->assertSee('Descrição exclusiva do produto selecionado')
            ->assertSee('R$ 130,00')->assertSee('R$ 100,0000')
            ->assertSee('18,000')->assertSee('Simular preço e margem')
            ->assertDispatched('product-management-selected')->assertNoRedirect();
    }

    public function test_selection_switches_and_can_be_cleared(): void
    {
        $second = Product::factory()->create(['company_id' => $this->company->id, 'name' => 'Segundo item', 'description' => 'Detalhamento do segundo item']);
        Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)
            ->call('selectProduct', $second->id)->assertSet('selectedProductId', $second->id)
            ->assertSee('Detalhamento do segundo item')->assertDontSee('Descrição exclusiva do produto selecionado')
            ->call('clearSelection')->assertSet('selectedProductId', null)->assertSee('Selecione um produto');
    }

    public function test_search_filters_and_pagination_are_preserved_when_selecting_a_product(): void
    {
        Product::factory()->count(17)->create(['company_id' => $this->company->id, 'name' => 'Outro produto']);
        Livewire::test(ProductManagement::class)->searchTable('painel lateral')
            ->assertCanSeeTableRecords([$this->product])->assertCountTableRecords(1)
            ->call('selectProduct', $this->product->id)->assertCountTableRecords(1)
            ->filterTable('is_active', true)->assertCanSeeTableRecords([$this->product])
            ->searchTable('')->call('gotoPage', 2)
            ->callAction(TestAction::make('selectProduct')->table($this->product))
            ->assertSet('paginators.page', 2);
    }

    public function test_foreign_products_are_not_listed_or_selectable_even_when_user_belongs_to_both_companies(): void
    {
        $other = Company::factory()->create(['is_active' => true]);
        $this->user->companies()->attach($other, ['role' => 'owner', 'is_active' => true]);
        Filament::setTenant($other);
        $foreign = Product::factory()->create(['company_id' => $other->id]);
        Filament::setTenant($this->company);
        $page = Livewire::test(ProductManagement::class);
        $page->assertCanNotSeeTableRecords([$foreign]);
        $this->expectException(ModelNotFoundException::class);
        $page->call('selectProduct', $foreign->id);
    }

    public function test_simulator_updates_in_the_panel_and_does_not_save_product(): void
    {
        $page = Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)
            ->set('simulationMethod', 'margin')->set('simulationPercent', '30')->assertSee('R$ 142,86')
            ->set('simulationPrice', '150')->assertSee('33,33%');
        $this->assertSame('markup', $this->product->fresh()->pricing_method);
        $this->assertEquals(30, $this->product->fresh()->profit_margin);
        $page->set('simulationPercent', '100')->assertSee('somam 100% ou mais')
            ->set('simulationPercent', 'inválido')->assertSee('Informe um percentual');
    }

    public function test_sales_metrics_use_historical_costs_and_exclude_cancelled_future_and_out_of_period_sales(): void
    {
        $this->sale('closed', today()->toDateString(), 2, 200, 100);
        $this->sale('cancelled', today()->toDateString(), 10, 200, 100);
        $this->sale('closed', today()->addDay()->toDateString(), 10, 200, 100);
        $this->sale('closed', today()->subDays(100)->toDateString(), 10, 200, 100);
        $page = Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id);
        $sales = $page->instance()->getDetailsProperty()['sales'];
        $this->assertSame(1, $sales['count']);
        $this->assertSame(400.0, $sales['total']);
        $this->assertSame(200.0, $sales['contribution']);
        $this->assertSame(['UN' => 2.0], $sales['quantities']);
        $page->set('salesPeriod', '365');
        $this->assertSame(2, $page->instance()->getDetailsProperty()['sales']['count']);
    }

    public function test_products_only_role_does_not_see_sales_movements_or_edit_link(): void
    {
        $this->role(['products.view' => 'company']);
        Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)
            ->assertSuccessful()->assertSee('Custos e preço atual')
            ->assertDontSee('Vendas e rentabilidade')->assertDontSee('Últimas movimentações')
            ->assertDontSee('Abrir cadastro do produto');
    }

    public function test_own_product_scope_is_preserved_and_revocation_blocks_mounted_page(): void
    {
        $other = Product::factory()->create(['company_id' => $this->company->id]);
        $role = $this->role(['products.view' => 'own']);
        $page = Livewire::test(ProductManagement::class)->assertCanSeeTableRecords([$this->product])->assertCanNotSeeTableRecords([$other])
            ->call('selectProduct', $this->product->id);
        $role->update(['permissions' => ['products.view' => 'none']]);
        $page->call('$refresh')->assertForbidden();
    }

    public function test_sales_summary_respects_own_requisition_scope(): void
    {
        $this->sale('closed', today()->toDateString(), 1, 200, 100);
        $this->sale('closed', today()->toDateString(), 10, 200, 100);
        Requisition::query()->latest('id')->first()->update(['created_by' => User::factory()->create()->id]);
        $this->role(['products.view' => 'company', 'reports.view' => 'company', 'requisitions.view' => 'own', 'product_stocks.view' => 'company']);
        $page = Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id);
        $this->assertSame(1, $page->instance()->getDetailsProperty()['sales']['count']);
        $this->assertSame(200.0, $page->instance()->getDetailsProperty()['sales']['total']);
    }

    public function test_selected_product_is_not_disclosed_after_it_becomes_unavailable(): void
    {
        $page = Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id);
        $this->product->delete();
        $page->call('$refresh')->assertSee('Produto indisponível')->assertDontSee('Descrição exclusiva do produto selecionado');
    }

    public function test_indicators_count_attention_flags_and_cards_filter_the_catalog(): void
    {
        $this->product->update(['origin_sale_price' => 'fixed', 'sale_price_value' => 50]);
        $this->product->stock->update(['quantity_minimum' => 18]);
        $missing = Product::factory()->create(['company_id' => $this->company->id, 'name' => 'Produto sem custo']);
        $this->sale('closed', today()->toDateString(), 1, 200, 100);
        $page = Livewire::test(ProductManagement::class);
        $indicators = $page->instance()->getIndicatorsProperty();
        $this->assertSame(2, $indicators['counts']['all']);
        $this->assertSame(1, $indicators['counts']['missing_cost']);
        $this->assertSame(1, $indicators['counts']['below_target']);
        $this->assertSame(1, $indicators['counts']['loss']);
        $this->assertSame(1, $indicators['counts']['low_stock']);
        $this->assertSame(1, $indicators['counts']['no_sales']);
        $this->assertSame(1, $indicators['counts']['cost_rise']);
        $page->call('setAttention', 'loss')->assertCanSeeTableRecords([$this->product])->assertCanNotSeeTableRecords([$missing])
            ->call('setAttention', 'missing_cost')->assertCanSeeTableRecords([$missing])->assertCanNotSeeTableRecords([$this->product])
            ->call('setAttention', 'all')->assertCanSeeTableRecords([$this->product, $missing]);
    }

    public function test_attention_cards_respect_search_and_own_product_scope(): void
    {
        Product::factory()->create(['company_id' => $this->company->id, 'name' => 'Produto alheio']);
        $this->role(['products.view' => 'own', 'product_stocks.view' => 'company']);
        $page = Livewire::test(ProductManagement::class);
        $this->assertSame(1, $page->instance()->getIndicatorsProperty()['counts']['all']);
        $page->searchTable('não existe')->call('setAttention', 'all')->assertCountTableRecords(0)
            ->assertDontSee('Sem giro em 90 dias');
    }

    public function test_list_exposes_current_price_margin_and_attention_labels(): void
    {
        $this->product->update(['origin_sale_price' => 'fixed', 'sale_price_value' => 50]);
        Livewire::test(ProductManagement::class)->assertTableColumnStateSet('current_price', 50.0, $this->product)
            ->assertTableColumnStateSet('current_margin', -100.0, $this->product)
            ->assertSee('Preço com prejuízo')->assertSee('Abaixo da meta');
    }

    public function test_simulation_selects_last_cost_and_shows_break_even_and_maximum_discount(): void
    {
        $page = Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)
            ->set('simulationBasis', 'last')->set('simulationMethod', 'margin')->set('simulationPercent', '30')
            ->set('simulationPrice', '200')->assertSee('Preço de equilíbrio')->assertSee('Desconto possível até a meta');
        $simulation = $page->instance()->getDetailsProperty()['simulation'];
        $this->assertSame(110.0, $simulation['cost']);
        $this->assertSame(110.0, $simulation['break_even']);
        $this->assertSame(157.14, $simulation['suggested']);
        $this->assertSame(42.86, $simulation['discount_amount']);
        $this->assertSame(21.43, $simulation['discount_percent']);
    }

    public function test_last_cost_does_not_silently_fall_back_to_average_when_unavailable(): void
    {
        $this->product->stock->update(['last_cost' => null]);
        Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)
            ->set('simulationBasis', 'last')->assertSee('Registre o último custo de compra')->assertActionHidden('applyPricing');
    }

    public function test_fixed_price_is_applied_from_review_and_records_the_author_reason_and_values(): void
    {
        Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)
            ->set('simulationMethod', 'margin')->set('simulationPercent', '30')->set('simulationPrice', '150')
            ->callAction('applyPricing', data: ['mode' => 'fixed', 'reason' => 'Adequação comercial'])
            ->assertHasNoActionErrors()->assertNotified('Precificação aplicada')->assertSee('Adequação comercial')
            ->assertTableColumnStateSet('current_price', 150.0, $this->product);
        $product = $this->product->fresh();
        $this->assertSame('fixed', $product->origin_sale_price->value);
        $this->assertSame('margin', $product->pricing_method);
        $this->assertEquals(150, $product->sale_price_value);
        $this->assertSame($this->user->id, $product->updated_by);
        $audit = AuditEntry::where('event', 'product.pricing.updated')->sole();
        $this->assertSame($this->user->id, $audit->actor_user_id);
        $this->assertSame('Adequação comercial', $audit->metadata['reason']);
        $this->assertEquals(130, $audit->metadata['old_price']);
        $this->assertEquals(150, $audit->metadata['new_price']);
        $this->assertSame('calculated', $audit->diff['origin_sale_price']['before']);
        $this->assertSame('fixed', $audit->diff['origin_sale_price']['after']);
    }

    public function test_automatic_pricing_uses_selected_cost_and_does_not_save_manual_test_price(): void
    {
        Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)
            ->set('simulationBasis', 'last')->set('simulationPercent', '40')->set('simulationPrice', '999')
            ->callAction('applyPricing', data: ['mode' => 'automatic', 'reason' => 'Acompanhar últimas compras'])->assertHasNoActionErrors();
        $product = $this->product->fresh();
        $this->assertSame('calculated_ii', $product->origin_sale_price->value);
        $this->assertEquals(40, $product->profit_margin);
        $this->assertSame(154.0, app(ProductSalePriceService::class)->resolve($product));
        $product->stock->update(['last_cost' => 120]);
        $this->assertSame(168.0, app(ProductSalePriceService::class)->resolve($product->fresh()));
    }

    public function test_applying_requires_explicit_mode_and_reason_and_respects_minimum_price(): void
    {
        $this->product->update(['min_sale_price' => 140]);
        $page = Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)->set('simulationPrice', '120');
        $page->callAction('applyPricing', data: ['reason' => 'Revisão'])->assertHasActionErrors(['mode' => 'required']);
        $page->setActionData(['mode' => 'fixed', 'reason' => 'Revisão'])->callMountedAction()->assertHasActionErrors(['mode']);
        $this->assertSame('calculated', $this->product->fresh()->origin_sale_price->value);
        $this->assertDatabaseMissing('audit_entries', ['event' => 'product.pricing.updated']);
    }

    public function test_applying_without_a_reason_does_not_write_price_or_history(): void
    {
        Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)->set('simulationPrice', '150')
            ->callAction('applyPricing', data: ['mode' => 'fixed', 'reason' => ''])->assertHasActionErrors(['reason' => 'required']);
        $this->assertSame('calculated', $this->product->fresh()->origin_sale_price->value);
        $this->assertDatabaseMissing('audit_entries', ['event' => 'product.pricing.updated']);
    }

    public function test_simulation_covers_taxes_fees_and_commissions_in_the_break_even_and_discount(): void
    {
        $this->product->update(['pricing_settings' => ['taxes' => [['name' => 'Tributo', 'rate' => 10, 'base_percent' => 100, 'calculation' => 'included']], 'fee_percent' => 2, 'commission_percent' => 3]]);
        $simulation = app(ProductManagementPricingService::class)->simulate($this->product->fresh('stock'), [
            'method' => 'margin', 'percent' => 30, 'basis' => 'average', 'price' => 200,
        ]);
        $this->assertSame(117.65, $simulation['break_even']);
        $this->assertSame(181.82, $simulation['suggested']);
        $this->assertSame(18.18, $simulation['discount_amount']);
        $this->assertSame(35.0, $simulation['margin']);
        $this->assertSame(70.0, $simulation['contribution']);
    }

    public function test_updating_someone_elses_product_is_rejected_with_own_update_scope(): void
    {
        $other = Product::factory()->create(['company_id' => $this->company->id, 'origin_sale_price' => 'fixed', 'sale_price_value' => 150]);
        $this->role(['products.view' => 'company', 'products.update' => 'own', 'product_stocks.view' => 'company']);
        Livewire::test(ProductManagement::class)->call('selectProduct', $other->id)->assertActionHidden('applyPricing');
        $this->expectException(HttpException::class);
        app(ProductManagementPricingService::class)->review($other, ['method' => 'margin', 'percent' => 30, 'basis' => 'average', 'price' => 200], $this->user, $this->company);
    }

    public function test_revoking_update_permission_after_review_blocks_the_service(): void
    {
        $role = $this->role(['products.view' => 'company', 'products.update' => 'company', 'product_stocks.view' => 'company']);
        $service = app(ProductManagementPricingService::class);
        $review = $service->review($this->product->fresh('stock'), ['method' => 'margin', 'percent' => 30, 'basis' => 'average', 'price' => 150], $this->user, $this->company);
        $role->update(['permissions' => ['products.view' => 'company', 'products.update' => 'none', 'product_stocks.view' => 'company']]);
        $this->expectException(HttpException::class);
        $service->apply($review, ['mode' => 'fixed', 'reason' => 'Tentativa após revogação'], $this->user, $this->company);
    }

    public function test_cancelled_preview_changes_nothing_and_read_only_users_cannot_mount_apply_action(): void
    {
        Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)->mountAction('applyPricing')->unmountAction();
        $this->assertDatabaseMissing('audit_entries', ['event' => 'product.pricing.updated']);
        $this->role(['products.view' => 'company', 'product_stocks.view' => 'company']);
        Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)->assertActionHidden('applyPricing');
        $this->assertSame('calculated', $this->product->fresh()->origin_sale_price->value);
    }

    public function test_a_changed_cost_invalidates_an_open_preview_without_overwriting_anything(): void
    {
        $page = Livewire::test(ProductManagement::class)->call('selectProduct', $this->product->id)->set('simulationPrice', '150')
            ->mountAction('applyPricing')->setActionData(['mode' => 'fixed', 'reason' => 'Custo anterior']);
        $this->product->stock->update(['average_cost' => 120]);
        $page->callMountedAction()->assertHasActionErrors(['mode']);
        $this->assertSame('calculated', $this->product->fresh()->origin_sale_price->value);
        $this->assertDatabaseMissing('audit_entries', ['event' => 'product.pricing.updated']);
    }

    public function test_changed_tax_rules_invalidate_preview_and_repeated_submission_does_not_duplicate_audit(): void
    {
        $pricing = app(ProductManagementPricingService::class);
        $review = $pricing->review($this->product->fresh('stock'), ['method' => 'margin', 'percent' => 30, 'basis' => 'average', 'price' => 150], $this->user, $this->company);
        CompanyPreference::set('product_pricing', ['fee_percent' => 5], $this->company->id);
        try {
            $pricing->apply($review, ['mode' => 'fixed', 'reason' => 'Revisar'], $this->user, $this->company);
            $this->fail('A alteração da regra precisa invalidar a prévia.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('audit_entries', ['event' => 'product.pricing.updated']);
        }
        $review = $pricing->review($this->product->fresh('stock'), $review['input'], $this->user, $this->company);
        $pricing->apply($review, ['mode' => 'fixed', 'reason' => 'Aplicar'], $this->user, $this->company);
        try {
            $pricing->apply($review, ['mode' => 'fixed', 'reason' => 'Aplicar'], $this->user, $this->company);
        } catch (ValidationException) {
            // A primeira gravação já alterou a versão do preço.
        }
        $this->assertSame(1, AuditEntry::where('event', 'product.pricing.updated')->count());
    }

    public function test_audit_failure_rolls_back_the_product_price(): void
    {
        $service = app(ProductManagementPricingService::class);
        $review = $service->review($this->product->fresh('stock'), ['method' => 'margin', 'percent' => 30, 'basis' => 'average', 'price' => 150], $this->user, $this->company);
        $this->mock(AuditRecorder::class, fn ($mock) => $mock->shouldReceive('recordModelEvent')->once()->andThrow(new \RuntimeException('Falha na auditoria')));
        try {
            $service->apply($review, ['mode' => 'fixed', 'reason' => 'Não gravar parcialmente'], $this->user, $this->company);
            $this->fail('A operação precisa falhar junto com a auditoria.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Falha na auditoria', $exception->getMessage());
        }
        $this->assertSame('calculated', $this->product->fresh()->origin_sale_price->value);
        $this->assertEquals(30, $this->product->fresh()->profit_margin);
        $this->assertDatabaseMissing('audit_entries', ['event' => 'product.pricing.updated']);
    }

    public function test_catalog_metrics_queries_do_not_grow_per_product(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        Livewire::test(ProductManagement::class)->assertSuccessful();
        $small = count(DB::getQueryLog());
        Product::factory()->count(35)->create(['company_id' => $this->company->id]);
        DB::flushQueryLog();
        Livewire::test(ProductManagement::class)->assertSuccessful();
        $queries = DB::getQueryLog();
        $large = count($queries);
        DB::disableQueryLog();
        $this->assertLessThanOrEqual($small + 8, $large, 'Consultas por produto: '.json_encode(collect($queries)->countBy('query')->sortDesc()->take(8)->all()));
    }

    private function role(array $permissions): CompanyRole
    {
        $this->user->update(['scoped_access_enabled' => true]);
        $this->user->companies()->updateExistingPivot($this->company->id, ['access_mode' => 'roles']);
        $role = CompanyRole::create(['company_id' => $this->company->id, 'name' => 'Gestão', 'panels' => ['admin'], 'permissions' => $permissions, 'is_active' => true]);
        CompanyRoleAssignment::create(['user_id' => $this->user->id, 'company_id' => $this->company->id, 'company_role_id' => $role->id, 'is_active' => true, 'granted_by' => $this->user->id]);

        return $role;
    }

    private function sale(string $status, string $date, float $quantity, float $price, float $cost): void
    {
        $sale = Requisition::create(['company_id' => $this->company->id, 'customer_id' => Partner::factory()->create()->id,
            'number' => 'GEST-'.Requisition::count(), 'sale_date' => $date, 'status' => $status, 'created_by' => $this->user->id]);
        RequisitionItem::create(['requisition_id' => $sale->id, 'product_id' => $this->product->id,
            'unit_of_measure' => 'UN', 'quantity' => $quantity, 'unit_price' => $price, 'unit_cost' => $cost, 'created_by' => $this->user->id]);
    }
}
