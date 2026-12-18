<?php

namespace Tests\Feature\Services\Product;

use App\Enum\FiscalDocument\DocumentModel;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\Pages\EditFiscalDocument;
use App\Filament\Clusters\Inventory\Resources\Products\Pages\EditProduct;
use App\Filament\Clusters\Inventory\Resources\Products\Pages\ListProducts;
use App\Filament\Clusters\Settings\Pages\CompanyPreferences;
use App\Filament\Pages\ProductProfitReport;
use App\Models\Company;
use App\Models\CompanyPreference;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Models\Partner;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Company\CompanyOperationalResetService;
use App\Services\FiscalDocument\AcquisitionCostService;
use App\Services\FiscalDocument\Actions\ProcessFiscalEntryStockAction;
use App\Services\FiscalDocument\AdditionalAcquisitionCostService;
use App\Services\Product\ProductInventoryService;
use App\Services\Product\ProductSalePriceService;
use App\Services\StockMovement\Actions\CalculateProductStockSnapshotAction;
use App\Services\StockMovement\Actions\RecalculateProductStockFromMovementsAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProductManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private Product $product;

    private ProductStock $stock;

    private Partner $partner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->company = Company::factory()->create(['is_active' => true]);
        $this->user->companies()->attach($this->company, ['role' => 'owner', 'is_active' => true]);
        $this->actingAs($this->user);
        $this->partner = Partner::factory()->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $this->product = Product::factory()->create(['company_id' => $this->company->id, 'created_by' => $this->user->id, 'has_stock_control' => true,
            'origin_sale_price' => 'calculated', 'profit_margin' => 30, 'gross_weight' => 1, 'sale_unit' => 'UN']);
        $this->stock = ProductStock::create(['product_id' => $this->product->id, 'company_id' => $this->company->id,
            'quantity_total' => 0, 'quantity_reserved' => 0, 'average_cost' => 0, 'is_active' => true, 'allow_negative' => false]);
    }

    public function test_company_defaults_product_override_and_legacy_markup(): void
    {
        $this->stock->update(['average_cost' => 100]);
        $pricing = app(ProductSalePriceService::class);
        $this->assertSame(130.0, $pricing->resolve($this->product->fresh()));
        CompanyPreference::set('product_pricing', ['fee_percent' => 10], $this->company->id);
        $this->assertSame(144.4444, $pricing->resolve($this->product->fresh()));
        $this->product->update(['pricing_method' => 'margin', 'pricing_settings' => []]);
        $this->assertSame(142.8571, $pricing->resolve($this->product->fresh()));
        $this->product->update(['min_sale_price' => 200]);
        $this->assertSame(200.0, $pricing->resolve($this->product->fresh()));
    }

    public function test_fiscal_cost_composition_reaches_weighted_stock_cost_without_cent_rounding_loss(): void
    {
        $this->stock->update(['quantity_total' => 10, 'average_cost' => 50]);
        [$document, $item] = $this->document();
        $item->update(['discount_amount' => 50, 'freight_amount' => 40, 'insurance_amount' => 10, 'other_expenses_amount' => 5]);
        $document->update(['acquisition_costs' => ['allocation' => 'value', 'freight' => 100, 'expenses' => 20,
            'items' => [['id' => $item->id, 'tax_addition' => 25, 'tax_credit' => 50]]]]);
        $result = app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $this->assertSame([], $result['errors']);
        // 1000 - 50 + 40 + 10 + 5 + 100 + 20 + 25 - 50 = 1100.
        $this->assertEquals(80, $this->stock->fresh()->average_cost);
        $this->assertEquals(110, $this->stock->fresh()->last_cost);
        $this->assertEquals(20, $this->stock->fresh()->quantity_total);
        $this->assertEquals(1100, StockMovement::sole()->additional_info['acquisition_cost']['total']);
        app(RecalculateProductStockFromMovementsAction::class)->recalculate($this->stock->fresh());
        $this->assertEquals(80, $this->stock->fresh()->average_cost);
    }

    public function test_rateio_closes_cents_and_weight_and_manual_allocation_are_validated(): void
    {
        [$document, $first] = $this->document();
        $second = $first->replicate();
        $second->item_number = 2;
        $second->save();
        $third = $first->replicate();
        $third->item_number = 3;
        $third->save();
        $document->refresh();
        $service = app(AcquisitionCostService::class);
        $rows = $service->preview($document, ['allocation' => 'value', 'freight' => 0.01]);
        $this->assertEquals(0.01, array_sum(array_column($rows, 'extra')));
        $this->assertEquals(3000.01, array_sum(array_column($rows, 'total')));
        $weighted = $service->preview($document, ['allocation' => 'weight', 'freight' => 3]);
        $this->assertEquals(1, $weighted[$first->id]['extra']);
        $this->expectException(ValidationException::class);
        $service->preview($document, ['allocation' => 'manual', 'freight' => 100,
            'items' => [['id' => $first->id, 'extra' => 99.99]]]);
    }

    public function test_foreign_item_cannot_be_used_in_cost_allocation(): void
    {
        [$document] = $this->document();
        [, $foreign] = $this->document();
        $this->expectException(ValidationException::class);
        app(AcquisitionCostService::class)->preview($document, ['allocation' => 'value', 'items' => [['id' => $foreign->id, 'tax_credit' => 10]]]);
    }

    public function test_zero_cost_fiscal_entry_dilutes_existing_stock_and_replays_correctly(): void
    {
        $this->stock->update(['quantity_total' => 10, 'average_cost' => 100]);
        [$document, $item] = $this->document();
        $item->update(['discount_amount' => 1000]);
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $this->assertEquals(50, $this->stock->fresh()->average_cost);
        $this->assertEquals(0, $this->stock->fresh()->last_cost);
    }

    public function test_manual_entry_includes_additional_costs_and_converts_units(): void
    {
        $this->product->alternativeUnitConversions()->create(['unit' => 'CX', 'conversion_factor' => 2]);
        app(ProductInventoryService::class)->move($this->product, ['type' => 'entry', 'quantity' => 5, 'operational_unit' => 'CX',
            'unit_price' => 100, 'freight' => 50, 'expenses' => 10, 'discount' => 20, 'tax_credit' => 40, 'reason' => 'Compra'], $this->user, $this->company);
        $this->assertEquals(50, $this->stock->fresh()->average_cost);
        $this->assertEquals(10, $this->stock->fresh()->quantity_total);
    }

    public function test_late_cost_is_split_between_remaining_stock_and_consumed_goods_and_is_idempotent(): void
    {
        [$document] = $this->document();
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $entry = StockMovement::sole();
        $document->update(['confirmed' => true]);
        $this->exit(4);
        $data = ['entry_movement_id' => $entry->id, 'amount' => 100, 'reason' => 'Frete cobrado depois', 'request_key' => (string) Str::uuid()];
        $service = app(AdditionalAcquisitionCostService::class);
        $adjustment = $service->add($document, $data, $this->user, $this->company);
        $this->assertEquals(60, $adjustment->inventory_amount);
        $this->assertEquals(40, $adjustment->consumed_amount);
        $this->assertEquals(110, $this->stock->fresh()->average_cost);
        $this->assertEquals(110, $this->stock->fresh()->last_cost);
        $this->assertEquals(6, $this->stock->fresh()->quantity_total);
        $this->assertSame($adjustment->id, $service->add($document, $data, $this->user, $this->company)->id);
        $this->assertDatabaseCount('acquisition_cost_adjustments', 1);
        app(RecalculateProductStockFromMovementsAction::class)->recalculate($this->stock->fresh());
        $this->assertEquals(110, $this->stock->fresh()->average_cost);
        $this->assertSame([], app(CalculateProductStockSnapshotAction::class)->diff($this->stock->fresh(), app(CalculateProductStockSnapshotAction::class)->calculate($this->stock->fresh())));
        $this->expectException(\LogicException::class);
        $entry->update(['unit_price' => 1]);
    }

    public function test_late_cost_after_mixed_purchases_uses_moving_average_and_can_be_added_twice(): void
    {
        [$document] = $this->document();
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $entry = StockMovement::sole();
        $document->update(['confirmed' => true]);
        app(ProductInventoryService::class)->move($this->product, ['type' => 'entry', 'quantity' => 10, 'operational_unit' => 'UN', 'unit_price' => 200, 'reason' => 'Segunda compra'], $this->user, $this->company);
        $this->exit(10);
        foreach ([1, 2] as $ignored) {
            $adjustment = app(AdditionalAcquisitionCostService::class)->add($document, [
                'entry_movement_id' => $entry->id, 'amount' => 100, 'reason' => 'Custo posterior', 'request_key' => (string) Str::uuid(),
            ], $this->user, $this->company);
            $this->assertEquals(50, $adjustment->inventory_amount);
            $this->assertEquals(50, $adjustment->consumed_amount);
        }
        $this->assertEquals(160, $this->stock->fresh()->average_cost);
        // Última compra custou 200; o complemento pertence à primeira compra.
        $this->assertEquals(200, $this->stock->fresh()->last_cost);
    }

    public function test_late_cost_when_stock_is_empty_does_not_create_inventory_value(): void
    {
        [$document] = $this->document();
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $entry = StockMovement::sole();
        $document->update(['confirmed' => true]);
        $this->exit(10);
        $adjustment = app(AdditionalAcquisitionCostService::class)->add($document, [
            'entry_movement_id' => $entry->id, 'amount' => 100, 'reason' => 'Frete', 'request_key' => (string) Str::uuid(),
        ], $this->user, $this->company);
        $this->assertEquals(0, $adjustment->inventory_amount);
        $this->assertEquals(100, $adjustment->consumed_amount);
        $this->assertEquals(0, $this->stock->fresh()->quantity_total);
    }

    public function test_member_cannot_add_late_cost(): void
    {
        [$document] = $this->document();
        $document->update(['confirmed' => true]);
        $this->user->companies()->updateExistingPivot($this->company->id, ['role' => 'member']);
        $this->expectException(HttpException::class);
        app(AdditionalAcquisitionCostService::class)->add($document, [], $this->user, $this->company);
    }

    public function test_sales_report_keeps_historical_rates_and_includes_discounts_and_item_commission(): void
    {
        CompanyPreference::set('product_pricing', ['taxes' => [['name' => 'Imposto', 'rate' => 10, 'base_percent' => 100, 'calculation' => 'included']], 'fee_percent' => 2, 'commission_percent' => 20], $this->company->id);
        $sale = Requisition::create(['company_id' => $this->company->id, 'customer_id' => $this->partner->id, 'number' => 'GEST-01',
            'sale_date' => today(), 'status' => 'closed', 'created_by' => $this->user->id]);
        $item = RequisitionItem::create(['requisition_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => 2,
            'unit_of_measure' => 'UN', 'unit_price' => 100, 'unit_cost' => 40, 'discount_amount' => 20, 'commission_percentage' => 5,
            'created_by' => $this->user->id]);
        CompanyPreference::set('product_pricing', ['fee_percent' => 90], $this->company->id);
        $item->update(['observations' => 'Editar não altera regra histórica']);
        $report = new ProductProfitReport;
        $row = $report->getRowsProperty()->sole();
        $this->assertSame(180.0, $row['sold_amount']);
        $this->assertSame(18.0, $row['tax_amount']);
        $this->assertSame(3.6, $row['fee_amount']);
        $this->assertSame(9.0, $row['commission_amount']);
        $this->assertSame(69.4, $row['contribution_amount']);
        $this->assertSame('A', $row['abc']);
        $this->assertEqualsWithDelta(69.4, $report->getTrendProperty()->sole()->contribution, 0.001);
        $sale->update(['status' => 'cancelled']);
        $this->assertCount(0, $report->getRowsProperty());
    }

    public function test_report_does_not_include_another_company_and_legacy_rules_are_not_invented(): void
    {
        $sale = Requisition::create(['company_id' => $this->company->id, 'customer_id' => $this->partner->id, 'number' => 'GEST-02',
            'sale_date' => today(), 'status' => 'closed', 'created_by' => $this->user->id]);
        $item = RequisitionItem::create(['requisition_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => 1,
            'unit_of_measure' => 'UN', 'unit_price' => 100, 'unit_cost' => 40, 'created_by' => $this->user->id]);
        RequisitionItem::whereKey($item->id)->update(['pricing_snapshot' => null]);
        CompanyPreference::set('product_pricing', ['fee_percent' => 90], $this->company->id);
        $row = (new ProductProfitReport)->getRowsProperty()->sole();
        $this->assertSame(1, $row['missing_pricing_items']);
        $this->assertSame(60.0, $row['contribution_amount']);
        Filament::setTenant(Company::factory()->create());
        $this->assertCount(0, (new ProductProfitReport)->getRowsProperty());
    }

    public function test_product_screen_saves_custom_rules_then_can_return_to_company_defaults(): void
    {
        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->fillForm(['custom_pricing_settings' => true, 'pricing_method' => 'margin', 'profit_margin' => 30,
                'pricing_settings' => ['taxes' => [], 'fee_percent' => 5, 'commission_percent' => 0, 'other_percent' => 0]])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('margin', $this->product->fresh()->pricing_method);
        $this->assertEquals(5, $this->product->fresh()->pricing_settings['fee_percent']);
        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->fillForm(['custom_pricing_settings' => false])->call('save')->assertHasNoFormErrors();
        $this->assertNull($this->product->fresh()->pricing_settings);
    }

    public function test_product_screen_rejects_impossible_margin(): void
    {
        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->fillForm(['custom_pricing_settings' => true, 'pricing_method' => 'margin', 'profit_margin' => 90,
                'pricing_settings' => ['taxes' => [], 'fee_percent' => 20]])
            ->call('save')->assertHasFormErrors();
        $this->assertSame('markup', $this->product->fresh()->pricing_method);
    }

    public function test_product_listing_and_report_render_and_export(): void
    {
        Livewire::test(ListProducts::class)
            ->assertSuccessful()->assertSee('Custo médio')->assertSee('Contribuição estimada/un.');
        Livewire::test(ProductProfitReport::class)->assertSuccessful()->assertSee('Evolução mensal da rentabilidade')
            ->call('exportCsv')->assertFileDownloaded();
        Livewire::test(ProductProfitReport::class)->call('exportPdf')->assertFileDownloaded();
    }

    public function test_confirm_entry_modal_applies_costs_and_additional_cost_action_is_available(): void
    {
        [$document, $item] = $this->document();
        Livewire::test(EditFiscalDocument::class, ['record' => $document->id])
            ->callAction('confirmEntry', data: ['acquisition_costs' => ['allocation' => 'value', 'freight' => 100]])
            ->assertHasNoActionErrors();
        $this->assertTrue($document->fresh()->confirmed);
        $this->assertEquals(110, $this->stock->fresh()->average_cost);
        $entry = StockMovement::sole();
        Livewire::test(EditFiscalDocument::class, ['record' => $document->id])
            ->callAction('addAcquisitionCost', data: ['entry_movement_id' => $entry->id, 'amount' => 50, 'reason' => 'Complemento transportadora', 'request_key' => (string) Str::uuid()])
            ->assertHasNoActionErrors();
        $this->assertEquals(115, $this->stock->fresh()->average_cost);
        $report = Livewire::test(ProductProfitReport::class)->assertSuccessful()->assertSee('Complemento transportadora');
        $report->call('exportCsv')->assertFileDownloaded();
        $report->call('exportPdf')->assertFileDownloaded();
    }

    public function test_company_preferences_store_tax_rules_with_validity(): void
    {
        Livewire::test(CompanyPreferences::class)
            ->fillForm(['product_pricing' => ['taxes' => [[
                'name' => 'CBS', 'rate' => 10, 'base_percent' => 100, 'calculation' => 'added',
                'starts_on' => '2027-01-01', 'ends_on' => null,
            ]], 'fee_percent' => 2]])->call('save')->assertHasNoFormErrors();
        $settings = CompanyPreference::get('product_pricing', $this->company->id);
        $this->assertSame('CBS', $settings['taxes'][0]['name']);
        $this->assertEquals(10, $settings['taxes'][0]['rate']);
    }

    public function test_operational_reset_removes_cost_complements_with_the_stock_history(): void
    {
        [$document] = $this->document();
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $entry = StockMovement::sole();
        $document->update(['confirmed' => true, 'status' => 'confirmed', 'nfe_status' => 'authorized']);
        app(AdditionalAcquisitionCostService::class)->add($document, [
            'entry_movement_id' => $entry->id, 'amount' => 100, 'reason' => 'Frete', 'request_key' => (string) Str::uuid(),
        ], $this->user, $this->company);
        app(CompanyOperationalResetService::class)->execute($this->company->id);
        $this->assertDatabaseCount('acquisition_cost_adjustments', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertEquals(0, $this->stock->fresh()->quantity_total);
        $this->assertTrue($document->fresh()->isOperationalHistory());
    }

    private function document(): array
    {
        $document = FiscalDocument::create(['company_id' => $this->company->id, 'customer_id' => $this->partner->id, 'document_type' => DocumentModel::NFE,
            'operation_type' => '0', 'status' => 'pending', 'issued_at' => today(), 'movement_at' => today(), 'document_number' => random_int(10000, 99999),
            'document_series' => '1', 'created_by' => $this->user->id]);
        $item = FiscalDocumentItem::create(['fiscal_document_id' => $document->id, 'product_id' => $this->product->id,
            'description' => $this->product->name, 'item_number' => 1, 'quantity' => 10, 'unit_of_measure' => 'UN',
            'unit_price' => 100, 'total_price' => 1000, 'included_in_total' => true, 'created_by' => $this->user->id]);

        return [$document, $item];
    }

    private function exit(float $quantity): void
    {
        app(ProductInventoryService::class)->move($this->product, ['type' => 'exit', 'quantity' => $quantity, 'operational_unit' => 'UN',
            'unit_price' => (float) $this->stock->fresh()->average_cost, 'reason' => 'Saída'], $this->user, $this->company);
    }
}
