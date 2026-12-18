<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\ProductManagement;
use App\Models\Company;
use App\Models\CompanyRole;
use App\Models\CompanyRoleAssignment;
use App\Models\Partner;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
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
