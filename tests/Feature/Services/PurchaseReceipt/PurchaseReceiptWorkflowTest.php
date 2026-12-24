<?php

namespace Tests\Feature\Services\PurchaseReceipt;

use App\Enum\FiscalDocument\DocumentModel;
use App\Enum\FiscalDocument\OperationType;
use App\Enum\FiscalDocument\Status;
use App\Enum\SefazDistributionDocument\ManifestationStatus;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\Pages\EditFiscalDocument;
use App\Filament\Clusters\Inventory\Resources\PurchaseReceipts\Pages\CreatePurchaseReceipt;
use App\Filament\Clusters\Inventory\Resources\PurchaseReceipts\Pages\EditPurchaseReceipt;
use App\Livewire\SefazDistributionDocumentItemsTable;
use App\Models\AcquisitionCostAdjustment;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Models\NcmCode;
use App\Models\Partner;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptAllocation;
use App\Models\SefazDistributionDocument;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Fiscal\Sefaz\LinkSefazProduct;
use App\Services\FiscalDocument\Actions\ProcessFiscalEntryStockAction;
use App\Services\FiscalDocument\AdditionalAcquisitionCostService;
use App\Services\PurchaseReceipt\PurchaseReceiptFiscalService;
use App\Services\PurchaseReceipt\PurchaseReceiptService;
use App\Services\StockMovement\Actions\CalculateProductStockSnapshotAction;
use App\Services\StockMovement\StockMovementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PurchaseReceiptWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private Partner $supplier;

    private Product $product;

    private ProductStock $stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->company = Company::create(['name' => 'Compras', 'document_number' => '12345678000190',
            'address' => ['city' => 'São Paulo', 'state' => 'SP'], 'is_active' => true, 'created_by' => $this->user->id]);
        $this->user->companies()->attach($this->company, ['role' => 'owner', 'is_active' => true]);
        $this->supplier = Partner::create(['name' => 'Fornecedor', 'document_type' => 'CNPJ', 'document_number' => '22345678000190', 'created_by' => $this->user->id]);
        $this->supplier->companies()->attach($this->company, ['is_active' => true, 'type' => '["supplier"]']);
        $this->product = Product::create(['company_id' => $this->company->id, 'created_by' => $this->user->id,
            'name' => 'Produto', 'product_code' => 'REC-01', 'unit' => 'UN', 'origin_sale_price' => 'free', 'has_stock_control' => true, 'is_active' => true]);
        $this->stock = ProductStock::create(['product_id' => $this->product->id, 'company_id' => $this->company->id,
            'quantity_total' => 0, 'quantity_reserved' => 0, 'average_cost' => 0, 'allow_negative' => false, 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
    }

    private function data(float $quantity = 10, float $price = 10, string $unit = 'UN'): array
    {
        return ['supplier_id' => $this->supplier->id, 'order_number' => 'OC-'.Str::random(6), 'received_at' => '2026-12-10',
            'items' => [['product_id' => $this->product->id, 'operational_unit' => $unit, 'quantity' => $quantity, 'unit_price' => $price]]];
    }

    private function receipt(float $quantity = 10, float $price = 10, string $unit = 'UN'): PurchaseReceipt
    {
        $service = app(PurchaseReceiptService::class);
        $receipt = $service->save($this->data($quantity, $price, $unit), $this->user, $this->company);
        $service->confirm($receipt, $this->user, $this->company);

        return $receipt->fresh('items');
    }

    private function document(float $quantity = 10, float $price = 10): FiscalDocument
    {
        $document = FiscalDocument::create(['customer_id' => $this->supplier->id, 'company_id' => $this->company->id,
            'status' => Status::PENDING->value, 'issued_at' => '2026-12-31', 'movement_at' => '2026-12-31', 'document_type' => DocumentModel::NFE->value,
            'operation_type' => OperationType::ENTRADA->value, 'document_number' => 'NF-'.Str::random(6), 'document_series' => '1',
            'pending' => true, 'confirmed' => false, 'created_by' => $this->user->id]);
        FiscalDocumentItem::create(['fiscal_document_id' => $document->id, 'product_id' => $this->product->id,
            'description' => 'Produto', 'item_number' => 1, 'quantity' => $quantity, 'unit_of_measure' => 'UN',
            'unit_price' => $price, 'total_price' => $quantity * $price, 'included_in_total' => true, 'created_by' => $this->user->id]);

        return $document;
    }

    private function link(FiscalDocument $document, array $receipts): void
    {
        $rows = [];
        foreach ($receipts as [$receipt, $quantity]) {
            $rows[] = ['purchase_receipt_item_id' => $receipt->items->first()->id,
                'fiscal_document_item_id' => $document->items()->first()->id, 'base_quantity' => $quantity];
        }
        app(PurchaseReceiptFiscalService::class)->sync($document, $rows, $this->user, $this->company);
    }

    public function test_confirmation_releases_stock_without_financial_and_is_idempotent(): void
    {
        $receipt = $this->receipt();
        app(PurchaseReceiptService::class)->confirm($receipt, $this->user, $this->company);
        $this->assertEquals(10, $this->stock->fresh()->quantity_available);
        $this->assertSame('pending', $receipt->fresh()->status);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('account_payables', 0);
        $this->assertDatabaseCount('company_card_transactions', 0);
    }

    public function test_entry_updates_the_preview_and_receipt_difference_without_resending_all_inputs(): void
    {
        $document = $this->document();
        $this->link($document, [[$this->receipt(), 10]]);
        $page = Livewire::test(EditFiscalDocument::class, ['record' => (string) $document->id])
            ->mountAction('confirmEntry');
        $this->assertStringNotContainsString('Frete adicional', implode('', $page->effects['partials']));

        $page->set('mountedActions.0.data.cost_fields_loaded', true);
        $this->assertStringContainsString('Frete adicional', implode('', $page->effects['partials']));

        $page->set('mountedActions.0.data.acquisition_costs.freight', 10);
        $updates = implode('', $page->effects['partials']);
        $this->assertStringContainsString('Prévia da composição', $updates);
        $this->assertStringContainsString('R$ 110,00', $updates);
        $this->assertStringContainsString('diferença R$ 10,00', $updates);
        $this->assertStringNotContainsString('Frete adicional', $updates);
    }

    public function test_one_note_reuses_multiple_receipts_and_only_generates_payable_at_fiscal_confirmation(): void
    {
        $first = $this->receipt(4);
        $second = $this->receipt(6);
        $document = $this->document();
        $this->link($document, [[$first, 4], [$second, 6]]);
        $this->assertDatabaseCount('account_payables', 0);
        Livewire::test(EditFiscalDocument::class, ['record' => (string) $document->id])
            ->callAction('confirmEntry', data: ['accept_receipt_costs' => true, 'generate_account_payable_now' => true,
                'payment_method' => 'pix', 'installment_count' => 1, 'due_date' => '2027-01-10'])
            ->assertHasNoActionErrors();
        $this->assertTrue($document->fresh()->confirmed);
        $this->assertEquals(10, $this->stock->fresh()->quantity_total);
        $this->assertSame(2, StockMovement::where('type', 'entry')->count());
        $this->assertSame('linked', $first->fresh()->status);
        $this->assertSame('linked', $second->fresh()->status);
        $this->assertEquals(100, $document->accountPayables()->sole()->due_amount);
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseCount('account_payables', 1);
    }

    public function test_partial_invoicing_and_reservations_prevent_overallocation(): void
    {
        $receipt = $this->receipt();
        $first = $this->document(4);
        $this->link($first, [[$receipt, 4]]);
        app(ProcessFiscalEntryStockAction::class)->execute($first, $this->user->id);
        $this->assertSame('partial', $receipt->fresh()->status);
        $this->assertEquals(6, $receipt->items->first()->remainingQuantity());
        $second = $this->document(7);
        try {
            $this->link($second, [[$receipt, 7]]);
            $this->fail('Should reject quantities above the remaining receipt balance.');
        } catch (ValidationException) {
            $this->assertEquals(6, $receipt->items->first()->remainingQuantity());
        }
        $second->items()->first()->update(['quantity' => 6, 'total_price' => 60]);
        $this->link($second, [[$receipt, 6]]);
        app(ProcessFiscalEntryStockAction::class)->execute($second, $this->user->id);
        $this->assertSame('linked', $receipt->fresh()->status);
        $this->assertEquals(10, $this->stock->fresh()->quantity_total);
    }

    public function test_unlinking_pending_note_releases_reserved_receipt_quantities(): void
    {
        $receipt = $this->receipt();
        $document = $this->document();
        $this->link($document, [[$receipt, 10]]);
        $this->assertEquals(0, $receipt->items->first()->remainingQuantity());
        app(PurchaseReceiptFiscalService::class)->sync($document, [], $this->user, $this->company);
        $this->assertEquals(10, $receipt->items->first()->remainingQuantity());
        $this->assertEquals(10, $this->stock->fresh()->quantity_total);
    }

    public function test_quantity_discrepancy_blocks_confirmation_and_rolls_back_financial(): void
    {
        $receipt = $this->receipt();
        $document = $this->document(11);
        $this->link($document, [[$receipt, 10]]);
        Livewire::test(EditFiscalDocument::class, ['record' => (string) $document->id])
            ->callAction('confirmEntry', data: ['accept_receipt_costs' => true, 'generate_account_payable_now' => true,
                'payment_method' => 'pix', 'installment_count' => 1, 'due_date' => '2027-01-10']);
        $this->assertFalse($document->fresh()->confirmed);
        $this->assertNull(PurchaseReceiptAllocation::sole()->processed_at);
        $this->assertEquals(10, $this->stock->fresh()->quantity_total);
        $this->assertDatabaseCount('account_payables', 0);
    }

    public function test_cost_increase_after_consumption_is_split_and_rebuildable(): void
    {
        $receipt = $this->receipt();
        $this->exit(4);
        $document = $this->document(10, 12);
        $this->link($document, [[$receipt, 10]]);
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $allocation = PurchaseReceiptAllocation::sole();
        $this->assertEquals(20, $allocation->cost_difference);
        $this->assertEquals(12, $allocation->inventory_amount);
        $this->assertEquals(8, $allocation->consumed_amount);
        $this->assertEquals(8, AcquisitionCostAdjustment::sole()->consumed_amount);
        $this->assertEquals(6, $this->stock->fresh()->quantity_total);
        $this->assertEquals(12, $this->stock->fresh()->average_cost);
        $state = app(CalculateProductStockSnapshotAction::class)->calculate($this->stock->fresh());
        $this->assertEquals(12, $state['average_cost']);
        $this->assertEquals(6, $state['quantity_total']);
    }

    public function test_cost_reduction_adjusts_value_without_quantity_changes(): void
    {
        $receipt = $this->receipt();
        $document = $this->document(10, 8);
        $this->link($document, [[$receipt, 10]]);
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $this->assertEquals(-20, PurchaseReceiptAllocation::sole()->inventory_amount);
        $this->assertEquals(8, $this->stock->fresh()->average_cost);
        $this->assertEquals(10, $this->stock->fresh()->quantity_total);
    }

    public function test_receipt_conversion_snapshot_is_preserved_for_later_invoice(): void
    {
        $conversion = $this->product->alternativeUnitConversions()->create(['unit' => 'CX', 'conversion_factor' => 12]);
        $receipt = $this->receipt(2, 120, 'CX');
        $conversion->update(['conversion_factor' => 24]);
        $document = $this->document(24, 10);
        $this->link($document, [[$receipt, 24]]);
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $this->assertEquals(24, $this->stock->fresh()->quantity_total);
        $this->assertEquals(10, $this->stock->fresh()->average_cost);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_cancel_preserves_history_and_compensates_stock(): void
    {
        $receipt = $this->receipt();
        app(PurchaseReceiptService::class)->cancel($receipt, 'Entrega incorreta', $this->user, $this->company);
        $this->assertEquals(0, $this->stock->fresh()->quantity_total);
        $this->assertSame('canceled', $receipt->fresh()->status);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseCount('account_payables', 0);
    }

    public function test_cancel_is_blocked_when_receipt_is_reserved_by_a_note(): void
    {
        $receipt = $this->receipt();
        $document = $this->document();
        $this->link($document, [[$receipt, 10]]);
        $this->expectException(ValidationException::class);
        app(PurchaseReceiptService::class)->cancel($receipt, 'Cancelar', $this->user, $this->company);
    }

    public function test_supplier_changes_are_revalidated_before_processing(): void
    {
        $receipt = $this->receipt();
        $document = $this->document();
        $this->link($document, [[$receipt, 10]]);
        $other = Partner::create(['name' => 'Outro', 'document_type' => 'CNPJ', 'document_number' => '32345678000190', 'created_by' => $this->user->id]);
        $document->update(['customer_id' => $other->id]);
        $this->expectException(ValidationException::class);
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
    }

    public function test_cross_company_products_are_rejected_on_receipt_creation(): void
    {
        $other = Company::create(['name' => 'Outra', 'document_number' => '42345678000190', 'address' => [], 'created_by' => $this->user->id]);
        $product = Product::create(['company_id' => $other->id, 'name' => 'Outro produto', 'product_code' => 'OTHER', 'unit' => 'UN',
            'origin_sale_price' => 'free', 'has_stock_control' => true, 'is_active' => true]);
        $data = $this->data();
        $data['items'][0]['product_id'] = $product->id;
        $this->expectException(ModelNotFoundException::class);
        app(PurchaseReceiptService::class)->save($data, $this->user, $this->company);
    }

    public function test_filament_creates_draft_and_confirms_receipt(): void
    {
        Livewire::test(CreatePurchaseReceipt::class)->fillForm($this->data())->call('create')->assertHasNoFormErrors();
        $receipt = PurchaseReceipt::sole();
        $this->assertSame($this->company->id, $receipt->company_id);
        $this->assertEquals(0, $this->stock->fresh()->quantity_total);
        Livewire::test(EditPurchaseReceipt::class, ['record' => (string) $receipt->id])->callAction('confirmReceipt')->assertHasNoActionErrors();
        $this->assertEquals(10, $this->stock->fresh()->quantity_total);
    }

    public function test_additional_acquisition_cost_can_target_a_receipt_entry_after_invoice(): void
    {
        $receipt = $this->receipt();
        $document = $this->document();
        $this->link($document, [[$receipt, 10]]);
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $document->update(['confirmed' => true]);
        app(AdditionalAcquisitionCostService::class)->add($document, ['entry_movement_id' => $receipt->items->first()->stock_movement_id,
            'amount' => 10, 'reason' => 'Frete posterior', 'request_key' => (string) Str::uuid()], $this->user, $this->company);
        $this->assertEquals(11, $this->stock->fresh()->average_cost);
        $this->assertEquals(10, $this->stock->fresh()->quantity_total);
    }

    public function test_filament_links_multiple_deliveries_to_one_invoice_item(): void
    {
        $first = $this->receipt(4);
        $second = $this->receipt(6);
        $document = $this->document();
        $fiscalItem = $document->items()->sole();
        Livewire::test(EditFiscalDocument::class, ['record' => (string) $document->id])
            ->callAction('linkPurchaseReceipts', data: ['allocations' => [
                ['purchase_receipt_item_id' => $first->items->first()->id, 'fiscal_document_item_id' => $fiscalItem->id, 'base_quantity' => 4],
                ['purchase_receipt_item_id' => $second->items->first()->id, 'fiscal_document_item_id' => $fiscalItem->id, 'base_quantity' => 6],
            ]])->assertHasNoActionErrors();
        $this->assertDatabaseCount('purchase_receipt_allocations', 2);
        $this->assertDatabaseCount('account_payables', 0);
    }

    public function test_pending_links_in_other_notes_also_reserve_the_receipt_balance(): void
    {
        $receipt = $this->receipt();
        $this->link($this->document(6), [[$receipt, 6]]);
        $this->expectException(ValidationException::class);
        $this->link($this->document(5), [[$receipt, 5]]);
    }

    public function test_user_without_company_membership_cannot_receive_products(): void
    {
        $outsider = User::factory()->create();
        $this->expectException(HttpException::class);
        app(PurchaseReceiptService::class)->save($this->data(), $outsider, $this->company);
    }

    public function test_other_company_receipt_cannot_be_linked_even_by_a_user_in_both_companies(): void
    {
        $receipt = $this->receipt();
        $other = Company::create(['name' => 'Outra', 'document_number' => '42345678000190', 'address' => [], 'is_active' => true, 'created_by' => $this->user->id]);
        $this->user->companies()->attach($other, ['role' => 'owner', 'is_active' => true]);
        $document = $this->document();
        $document->update(['company_id' => $other->id]);
        $this->expectException(ValidationException::class);
        app(PurchaseReceiptFiscalService::class)->sync($document, [[
            'purchase_receipt_item_id' => $receipt->items->first()->id, 'fiscal_document_item_id' => $document->items()->sole()->id, 'base_quantity' => 10,
        ]], $this->user, $other);
    }

    public function test_unvalidated_nested_fields_cannot_inject_processed_state(): void
    {
        $data = $this->data();
        $data['items'][0]['base_quantity'] = 999;
        $data['items'][0]['stock_movement_id'] = 999;
        $receipt = app(PurchaseReceiptService::class)->save($data, $this->user, $this->company);
        $this->assertNull($receipt->items->first()->stock_movement_id);
        $this->assertNull($receipt->items->first()->base_quantity);
        app(PurchaseReceiptService::class)->confirm($receipt, $this->user, $this->company);
        $receipt->refresh()->load('items');
        $document = $this->document();
        app(PurchaseReceiptFiscalService::class)->sync($document, [[
            'purchase_receipt_item_id' => $receipt->items->first()->id, 'fiscal_document_item_id' => $document->items()->sole()->id,
            'base_quantity' => 10, 'processed_at' => now()->toDateTimeString(), 'fiscal_amount' => 999,
        ]], $this->user, $this->company);
        $this->assertNull(PurchaseReceiptAllocation::sole()->processed_at);
        $this->assertNull(PurchaseReceiptAllocation::sole()->fiscal_amount);
    }

    public function test_cent_allocation_never_creates_negative_fiscal_costs(): void
    {
        $receipts = [[$this->receipt(1), 1], [$this->receipt(1), 1], [$this->receipt(1), 1], [$this->receipt(1), 1]];
        $document = $this->document(4, 0.005);
        $this->link($document, $receipts);
        app(ProcessFiscalEntryStockAction::class)->execute($document, $this->user->id);
        $this->assertEquals(0.02, PurchaseReceiptAllocation::sum('fiscal_amount'));
        $this->assertGreaterThanOrEqual(0, (float) PurchaseReceiptAllocation::min('fiscal_amount'));
        $this->assertEquals(4, $this->stock->fresh()->quantity_total);
    }

    private function dfe(string $ncm): SefazDistributionDocument
    {
        return SefazDistributionDocument::create([
            'company_id' => $this->company->id, 'partner_id' => $this->supplier->id, 'document_key' => str_repeat('1', 44),
            'status' => \App\Enum\SefazDistributionDocument\Status::FULL_XML_AVAILABLE, 'full_xml_available' => true,
            'manifestation_status' => ManifestationStatus::ACCEPTED,
            'items_json' => [['line' => 1, 'product_code' => 'M-1', 'description' => 'Material', 'unit' => 'UN', 'ncm' => $ncm]],
        ]);
    }

    public function test_quick_product_creation_and_later_ncm_from_manual_dfe_link(): void
    {
        $page = Livewire::test(CreatePurchaseReceipt::class);
        $key = array_key_first($page->get('data.items'));
        $page->callAction(TestAction::make('createOption')->schemaComponent("items.{$key}.product_id", 'form'), data: [
            'name' => 'Material novo', 'unit' => 'UN', 'manufacturer_code' => 'M-1',
        ])->assertHasNoActionErrors();
        $product = Product::where('name', 'Material novo')->sole();
        $this->assertNull($product->tax->ncm_code);
        $this->assertEquals(0, $product->stock->quantity_total);
        $page->assertSet("data.items.{$key}.product_id", $product->id)->assertSet("data.items.{$key}.operational_unit", 'UN')
            ->set('data.supplier_id', $this->supplier->id)->set('data.order_number', 'OC-1')
            ->set("data.items.{$key}.quantity", 3)->set("data.items.{$key}.unit_price", 12.3456)
            ->assertSee('37,04')->call('create')->assertHasNoFormErrors();
        $receipt = PurchaseReceipt::sole();
        $this->assertEquals($product->id, $receipt->items()->sole()->product_id);
        $document = $this->dfe('01012100');
        Livewire::test(SefazDistributionDocumentItemsTable::class, ['documentId' => $document->id])
            ->assertSee('01012100')->callAction(TestAction::make('link')->table('0'), data: ['product_id' => $product->id, 'product_unit' => 'UN'])->assertHasNoActionErrors();
        $this->assertSame('01012100', $product->fresh()->tax->ncm_code);
        $this->assertSame($product->id, $document->fresh()->items_json[0]['product_id']);
        $this->assertDatabaseHas('audit_entries', ['event' => 'product.ncm_from_dfe', 'actor_user_id' => $this->user->id]);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_divergent_ncm_is_preserved_and_reported(): void
    {
        $this->product->tax()->create(['created_by' => $this->user->id, 'ncm_code' => '73181500']);
        $document = $this->dfe('01012100');
        $result = app(LinkSefazProduct::class)->execute($this->company, $this->user, $document->id, 0, $this->product->id, 'UN');
        $this->assertTrue($result['warning']);
        $this->assertSame('73181500', $this->product->fresh()->tax->ncm_code);
        $this->assertSame($this->product->id, $document->fresh()->items_json[0]['product_id']);
    }

    public function test_quick_creation_saves_a_known_formatted_ncm(): void
    {
        NcmCode::create(['code' => '73181500', 'description' => 'Parafusos', 'start_date' => '2020-01-01']);
        $page = Livewire::test(CreatePurchaseReceipt::class);
        $key = array_key_first($page->get('data.items'));
        $page->callAction(TestAction::make('createOption')->schemaComponent("items.{$key}.product_id", 'form'), data: [
            'name' => 'Parafuso', 'unit' => 'UN', 'ncm_code' => '7318.15.00',
        ])->assertHasNoActionErrors();
        $this->assertSame('73181500', Product::where('name', 'Parafuso')->sole()->tax->ncm_code);
    }

    public function test_ncm_is_not_copied_from_a_different_company(): void
    {
        $foreign = Company::create(['name' => 'Outra', 'document_number' => '42345678000190', 'address' => [], 'is_active' => true, 'created_by' => $this->user->id]);
        $this->user->companies()->attach($foreign, ['role' => 'owner', 'is_active' => true]);
        $document = $this->dfe('01012100');
        $this->expectException(ModelNotFoundException::class);
        app(LinkSefazProduct::class)->execute($foreign, $this->user, $document->id, 0, $this->product->id, 'UN');
    }

    public function test_invalid_ncm_and_missing_product_permission_do_not_prevent_mapping(): void
    {
        $document = $this->dfe('00');
        $service = app(LinkSefazProduct::class);
        $result = $service->execute($this->company, $this->user, $document->id, 0, $this->product->id, 'UN');
        $this->assertTrue($result['warning']);
        $this->assertNull($this->product->fresh()->tax);
        $this->user->companyAccesses()->create(['company_id' => $this->company->id, 'permissions' => ['sefaz_documents.update', 'products.view'], 'panels' => ['admin' => true], 'navigation' => []]);
        $document->update(['items_json' => [['line' => 1, 'ncm_code' => '73181500']]]);
        $result = $service->execute($this->company, $this->user, $document->id, 0, $this->product->id, 'UN');
        $this->assertStringContainsString('permissão', $result['message']);
        $this->assertNull($this->product->fresh()->tax);
        $this->assertSame($this->product->id, $document->fresh()->items_json[0]['product_id']);
    }

    public function test_form_shows_base_quantity_and_confirms_the_displayed_items(): void
    {
        $this->product->alternativeUnitConversions()->create(['unit' => 'CX', 'conversion_factor' => 12]);
        $receipt = app(PurchaseReceiptService::class)->save($this->data(1, 120, 'CX'), $this->user, $this->company);
        $page = Livewire::test(EditPurchaseReceipt::class, ['record' => (string) $receipt->id]);
        $key = array_key_first($page->get('data.items'));
        $page->set("data.items.{$key}.quantity", 2)->assertSee('24,000 UN')->assertSee('240,00')
            ->callAction('confirmReceipt')->assertHasNoActionErrors()->assertSee('Aguardando NF')->assertSee('240,00');
        $this->assertEquals(24, $this->stock->fresh()->quantity_total);
        $this->assertEquals(240, StockMovement::sole()->additional_info['acquisition_cost']['total']);
    }

    private function exit(float $quantity): void
    {
        $movement = app(StockMovementService::class)->create(['company_id' => $this->company->id, 'product_id' => $this->product->id,
            'product_stock_id' => $this->stock->id, 'type' => 'exit', 'quantity' => $quantity, 'unit_price' => 0,
            'source_type' => 'manual', 'source_id' => 0], $this->user->id);
        $this->assertNotNull($movement);
    }
}
