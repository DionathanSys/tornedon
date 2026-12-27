<?php

namespace Tests\Feature\Services\Invoice;

use App\Enum\Financial\FinancialAccountType;
use App\Enum\FiscalDocument\BuyerPresenceIndicator;
use App\Enum\FiscalDocument\DocumentModel;
use App\Enum\FiscalDocument\FreightModality;
use App\Enum\FiscalDocument\IssuePurpose;
use App\Enum\FiscalDocument\NfseModel;
use App\Enum\FiscalDocument\OperationNature;
use App\Enum\FiscalDocument\OperationType;
use App\Enum\Invoice\Status as InvoiceStatus;
use App\Enum\Payment\Condition as PaymentCondition;
use App\Enum\Payment\Method as PaymentMethod;
use App\Enum\Product\Origin;
use App\Enum\Product\OriginSalePrice;
use App\Enum\Product\Unit;
use App\Enum\Requisition\Status as RequisitionStatus;
use App\Enum\ServiceOrder\Priority as ServiceOrderPriority;
use App\Enum\ServiceOrder\State as ServiceOrderState;
use App\Enum\ServiceOrder\Type as ServiceOrderType;
use App\Enum\Tax\TaxRegime;
use App\Models\AccountReceivable;
use App\Models\CardInstitution;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\CompanyPreference;
use App\Models\Equipment;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FiscalEffectiveRate;
use App\Models\FiscalProfile;
use App\Models\FiscalRegimePeriod;
use App\Models\FiscalRevenueCategory;
use App\Models\FiscalRule;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductTax;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderItem;
use App\Models\User;
use App\Services\Invoice\InvoiceDiscountService;
use App\Services\Invoice\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceServiceFiscalDiscountTest extends TestCase
{
    use RefreshDatabase;

    public static function closingDiscounts(): array
    {
        return ['sale discount only' => [0.0], 'sale and invoice discount' => [10.0]];
    }

    private function applyClosingDiscount(Invoice $invoice, User $user, float $amount): void
    {
        if ($amount === 0.0) {
            return;
        }
        $user->companies()->syncWithoutDetaching([$invoice->company_id => ['role' => 'owner', 'is_active' => true]]);
        $service = app(InvoiceDiscountService::class);
        $weights = array_map(fn (array $row): int => $row['base'], $service->rows($invoice));
        $shares = array_map(fn (int $value): float => $value / 1000000, $service->allocate(100000000, $weights));
        $service->apply($invoice, $amount, $shares, 'Fechamento', $user->id);
    }

    #[DataProvider('closingDiscounts')]
    public function test_it_copies_requisition_item_discount_to_nfe_items(float $closingDiscount): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);

        $product = Product::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'product_code' => 'PRD-NFE-001',
            'name' => 'Produto NF-e',
            'unit' => Unit::UN->value,
            'origin_sale_price' => OriginSalePrice::FREE->value,
            'sale_price_value' => 100,
            'is_active' => true,
        ]);

        ProductTax::query()->create([
            'product_id' => $product->id,
            'product_origin' => Origin::NACIONAL->value,
            'ncm_code' => '84733049',
            'cest_code' => '1234567',
            'created_by' => $user->id,
        ]);

        $requisition = Requisition::query()->create([
            'number' => 'REQ-001',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'sale_date' => now()->toDateString(),
            'status' => RequisitionStatus::OPEN->value,
            'stock_consumed' => false,
            'created_by' => $user->id,
        ]);

        RequisitionItem::query()->create([
            'requisition_id' => $requisition->id,
            'product_id' => $product->id,
            'unit_of_measure' => Unit::UN->value,
            'quantity' => 2,
            'unit_price' => 50,
            'discount_amount' => 15,
            'created_by' => $user->id,
        ]);

        $this->applyClosingDiscount($invoice, $user, $closingDiscount);
        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFE->value,
            'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO->value,
            'operation_type' => OperationType::SAIDA->value,
            'issue_purpose' => IssuePurpose::NORMAL->value,
            'is_final_consumer' => true,
            'buyer_presence_indicator' => BuyerPresenceIndicator::OUTROS->value,
            'freight_data' => [
                'modalidade_frete' => FreightModality::SEM_FRETE->value,
            ],
            'issued_at' => now()->toDateString(),
            'movement_at' => now()->toDateString(),
        ], $user->id);

        $this->assertNotNull($document, $service->getMessage());

        $item = $document->items()->first();

        $this->assertNotNull($item);
        $this->assertSame(100.0, (float) $item->total_price);
        $this->assertSame(15.0 + $closingDiscount, (float) $item->discount_amount);
    }

    public function test_it_generates_taxable_fields_in_base_unit_when_requisition_item_uses_alternative_unit(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);

        $product = Product::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'product_code' => 'PRD-NFE-ALT-001',
            'name' => 'Produto NF-e Alternativo',
            'unit' => Unit::JG->value,
            'origin_sale_price' => OriginSalePrice::FREE->value,
            'sale_price_value' => 100,
            'is_active' => true,
        ]);

        $product->alternativeUnitConversions()->create([
            'unit' => Unit::PC->value,
            'conversion_factor' => 0.125,
        ]);

        ProductTax::query()->create([
            'product_id' => $product->id,
            'product_origin' => Origin::NACIONAL->value,
            'ncm_code' => '84733049',
            'cest_code' => '1234567',
            'created_by' => $user->id,
        ]);

        $requisition = Requisition::query()->create([
            'number' => 'REQ-ALT-001',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'sale_date' => now()->toDateString(),
            'status' => RequisitionStatus::OPEN->value,
            'stock_consumed' => false,
            'created_by' => $user->id,
        ]);

        RequisitionItem::query()->create([
            'requisition_id' => $requisition->id,
            'product_id' => $product->id,
            'unit_of_measure' => Unit::PC->value,
            'quantity' => 16,
            'unit_price' => 5,
            'discount_amount' => 0,
            'created_by' => $user->id,
        ]);

        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFE->value,
            'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO->value,
            'operation_type' => OperationType::SAIDA->value,
            'issue_purpose' => IssuePurpose::NORMAL->value,
            'is_final_consumer' => true,
            'buyer_presence_indicator' => BuyerPresenceIndicator::OUTROS->value,
            'freight_data' => [
                'modalidade_frete' => FreightModality::SEM_FRETE->value,
            ],
            'issued_at' => now()->toDateString(),
            'movement_at' => now()->toDateString(),
        ], $user->id);

        $this->assertNotNull($document, $service->getMessage());

        $item = $document->items()->first();

        $this->assertNotNull($item);
        $this->assertSame(Unit::PC->value, $item->unit_of_measure);
        $this->assertEquals(16.0, (float) $item->quantity);
        $this->assertSame(Unit::JG->value, $item->taxable_unit);
        $this->assertEquals(2.0, (float) $item->taxable_quantity);
        $this->assertEquals(40.0, (float) $item->taxable_unit_price);
    }

    #[DataProvider('closingDiscounts')]
    public function test_it_consolidates_service_order_discounts_into_single_nfse_item(float $closingDiscount): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);

        FiscalProfile::query()
            ->where('company_id', $company->id)
            ->update(['allow_unconditional_discount_nfse' => true]);

        $serviceOrder = ServiceOrder::query()->create([
            'number' => 'SO-001',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'order_date' => now()->toDateString(),
            'status' => ServiceOrderState::CLOSED->value,
            'priority' => ServiceOrderPriority::NORMAL->value,
            'type' => ServiceOrderType::MAINTENANCE->value,
            'created_by' => $user->id,
        ]);

        $serviceModel = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-001',
            'name' => 'Servico Municipal',
            'price' => 100,
            'tax_rate' => 5,
            'nbs_code' => '123456789',
            'cnae_code' => '6201500',
            'municipal_tax_code' => '01.01',
            'is_active' => true,
        ]);

        ServiceOrderItem::query()->create([
            'service_order_id' => $serviceOrder->id,
            'service_id' => $serviceModel->id,
            'quantity' => 1,
            'unit_price' => 100,
            'discount_amount' => 10,
            'created_by' => $user->id,
        ]);

        ServiceOrderItem::query()->create([
            'service_order_id' => $serviceOrder->id,
            'service_id' => $serviceModel->id,
            'quantity' => 1,
            'unit_price' => 50,
            'discount_amount' => 5,
            'created_by' => $user->id,
        ]);

        $this->applyClosingDiscount($invoice, $user, $closingDiscount);
        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFSE->value,
            'nfse_model' => NfseModel::MUNICIPAL->value,
            'issued_at' => now()->toDateString(),
            'nfse_item_description' => 'Descricao consolidada',
        ], $user->id);

        $this->assertNotNull($document, $service->getMessage());

        $item = $document->items()->first();

        $this->assertNotNull($item);
        $this->assertSame(150.0, (float) $item->total_price);
        $this->assertSame(15.0 + $closingDiscount, (float) $item->discount_amount);
    }

    #[DataProvider('closingDiscounts')]
    public function test_it_uses_net_service_total_when_unconditional_discount_is_not_allowed(float $closingDiscount): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);

        $serviceOrder = ServiceOrder::query()->create([
            'number' => 'SO-003',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'order_date' => now()->toDateString(),
            'status' => ServiceOrderState::CLOSED->value,
            'priority' => ServiceOrderPriority::NORMAL->value,
            'type' => ServiceOrderType::MAINTENANCE->value,
            'created_by' => $user->id,
        ]);

        $serviceModel = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-003',
            'name' => 'Servico sem desconto incondicionado',
            'price' => 120,
            'tax_rate' => 5,
            'nbs_code' => '123456789',
            'cnae_code' => '6201500',
            'municipal_tax_code' => '01.01',
            'is_active' => true,
        ]);

        ServiceOrderItem::query()->create([
            'service_order_id' => $serviceOrder->id,
            'service_id' => $serviceModel->id,
            'quantity' => 1,
            'unit_price' => 120,
            'discount_amount' => 20,
            'created_by' => $user->id,
        ]);

        $this->applyClosingDiscount($invoice, $user, $closingDiscount);
        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFSE->value,
            'nfse_model' => NfseModel::MUNICIPAL->value,
            'issued_at' => now()->toDateString(),
            'nfse_item_description' => 'Descricao consolidada liquida',
        ], $user->id);

        $this->assertNotNull($document, $service->getMessage());

        $item = $document->items()->first();

        $this->assertNotNull($item);
        $this->assertSame(100.0 - $closingDiscount, (float) $item->total_price);
        $this->assertSame(0.0, (float) $item->discount_amount);
    }

    public function test_invoice_totals_do_not_apply_service_order_discount_twice(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);

        $serviceOrder = ServiceOrder::query()->create([
            'number' => 'SO-002',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'order_date' => now()->toDateString(),
            'status' => ServiceOrderState::CLOSED->value,
            'priority' => ServiceOrderPriority::NORMAL->value,
            'type' => ServiceOrderType::MAINTENANCE->value,
            'created_by' => $user->id,
        ]);

        $serviceModel = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-002',
            'name' => 'Servico com desconto',
            'price' => 75,
            'tax_rate' => 5,
            'nbs_code' => '123456789',
            'cnae_code' => '6201500',
            'municipal_tax_code' => '01.01',
            'is_active' => true,
        ]);

        ServiceOrderItem::query()->create([
            'service_order_id' => $serviceOrder->id,
            'service_id' => $serviceModel->id,
            'quantity' => 1,
            'unit_price' => 75,
            'discount_amount' => 7.5,
            'created_by' => $user->id,
        ]);

        $invoice->refresh();

        $this->assertSame(67.5, (float) $invoice->services_amount);
        $this->assertSame(67.5, (float) $invoice->total_amount);
        $this->assertSame(7.5, (float) $invoice->discount_amount);
        $this->assertSame(67.5, (float) $invoice->net_value);
    }

    public function test_nfse_generation_allows_custom_description_and_additional_information(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);

        $serviceOrder = ServiceOrder::query()->create([
            'number' => 'SO-NAME-001',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'order_date' => now()->toDateString(),
            'status' => ServiceOrderState::CLOSED->value,
            'priority' => ServiceOrderPriority::NORMAL->value,
            'type' => ServiceOrderType::MAINTENANCE->value,
            'created_by' => $user->id,
        ]);

        $serviceModel = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-NAME-001',
            'name' => 'Manutenção preventiva',
            'price' => 200,
            'tax_rate' => 5,
            'nbs_code' => '123456789',
            'cnae_code' => '6201500',
            'municipal_tax_code' => '01.01',
            'is_active' => true,
        ]);

        ServiceOrderItem::query()->create([
            'service_order_id' => $serviceOrder->id,
            'service_id' => $serviceModel->id,
            'quantity' => 1,
            'unit_price' => 200,
            'created_by' => $user->id,
        ]);

        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFSE->value,
            'nfse_model' => NfseModel::MUNICIPAL->value,
            'issued_at' => now()->toDateString(),
            'nfse_item_description' => 'Descrição ajustada pelo usuário',
            'nfse_additional_information' => 'Informação adicional ajustada',
        ], $user->id);

        $this->assertNotNull($document, $service->getMessage());

        $item = $document->items()->first();

        $this->assertNotNull($item);
        $this->assertSame($serviceModel->id, $item->service_id);
        $this->assertSame('Descrição ajustada pelo usuário', $item->description);
        $this->assertSame('Informação adicional ajustada', $item->additional_information);
    }

    public function test_nfse_generation_uses_configured_print_fields_for_single_service_order(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);

        CompanyPreference::set('print_settings.nfse', [
            'documento_fiscal_nfse' => [
                'description' => ['service_name', 'service_order_number'],
                'additional_information' => ['equipment_display', 'customer_observations', 'invoice_number'],
            ],
        ], $company->id);

        $equipment = Equipment::query()->create([
            'company_id' => $company->id,
            'name' => 'Bomba Centrifuga',
            'serial_number' => 'EQ-123',
            'created_by' => $user->id,
        ]);

        $serviceOrder = ServiceOrder::query()->create([
            'number' => 'SO-PRINT-001',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'equipment_id' => $equipment->id,
            'customer_observations' => 'Cliente solicitou revisão completa.',
            'order_date' => now()->toDateString(),
            'status' => ServiceOrderState::CLOSED->value,
            'priority' => ServiceOrderPriority::NORMAL->value,
            'type' => ServiceOrderType::MAINTENANCE->value,
            'created_by' => $user->id,
        ]);

        $serviceModel = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-PRINT-001',
            'name' => 'Manutenção preventiva',
            'price' => 200,
            'tax_rate' => 5,
            'nbs_code' => '123456789',
            'cnae_code' => '6201500',
            'municipal_tax_code' => '01.01',
            'is_active' => true,
        ]);

        ServiceOrderItem::query()->create([
            'service_order_id' => $serviceOrder->id,
            'service_id' => $serviceModel->id,
            'quantity' => 1,
            'unit_price' => 200,
            'created_by' => $user->id,
        ]);

        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFSE->value,
            'nfse_model' => NfseModel::MUNICIPAL->value,
            'issued_at' => now()->toDateString(),
        ], $user->id);

        $this->assertNotNull($document, $service->getMessage());

        $item = $document->items()->first();

        $this->assertNotNull($item);
        $this->assertSame('Manutenção preventiva | SO-PRINT-001', $item->description);
        $this->assertSame("EQ-123 - Bomba Centrifuga\nCliente solicitou revisão completa.\n{$invoice->invoice_number}", $item->additional_information);
    }

    public function test_nfse_generation_uses_configured_print_fields_for_multiple_service_orders(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);

        CompanyPreference::set('print_settings.nfse', [
            'documento_fiscal_nfse' => [
                'description' => ['service_name', 'service_order_number'],
                'additional_information' => ['equipment_display', 'customer_observations'],
            ],
        ], $company->id);

        $serviceModel = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-PRINT-002',
            'name' => 'Inspeção técnica',
            'price' => 150,
            'tax_rate' => 5,
            'nbs_code' => '123456789',
            'cnae_code' => '6201500',
            'municipal_tax_code' => '01.01',
            'is_active' => true,
        ]);

        foreach ([
            ['number' => 'SO-PRINT-101', 'serial' => 'EQ-101', 'name' => 'Motor A', 'observation' => 'Parada intermitente.'],
            ['number' => 'SO-PRINT-102', 'serial' => 'EQ-102', 'name' => 'Motor B', 'observation' => 'Ruído acima do normal.'],
        ] as $row) {
            $equipment = Equipment::query()->create([
                'company_id' => $company->id,
                'name' => $row['name'],
                'serial_number' => $row['serial'],
                'created_by' => $user->id,
            ]);

            $serviceOrder = ServiceOrder::query()->create([
                'number' => $row['number'],
                'customer_id' => $customer->id,
                'company_id' => $company->id,
                'invoice_id' => $invoice->id,
                'equipment_id' => $equipment->id,
                'customer_observations' => $row['observation'],
                'order_date' => now()->toDateString(),
                'status' => ServiceOrderState::CLOSED->value,
                'priority' => ServiceOrderPriority::NORMAL->value,
                'type' => ServiceOrderType::MAINTENANCE->value,
                'created_by' => $user->id,
            ]);

            ServiceOrderItem::query()->create([
                'service_order_id' => $serviceOrder->id,
                'service_id' => $serviceModel->id,
                'quantity' => 1,
                'unit_price' => 150,
                'created_by' => $user->id,
            ]);
        }

        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFSE->value,
            'nfse_model' => NfseModel::MUNICIPAL->value,
            'issued_at' => now()->toDateString(),
        ], $user->id);

        $this->assertNotNull($document, $service->getMessage());

        $item = $document->items()->first();

        $this->assertNotNull($item);
        $this->assertSame('Inspeção técnica | SO-PRINT-101, SO-PRINT-102', $item->description);
        $this->assertSame("EQ-101 - Motor A\nEQ-102 - Motor B\nParada intermitente.\nRuído acima do normal.", $item->additional_information);
    }

    public function test_nfse_generation_limits_configured_additional_information_to_2000_characters(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);

        CompanyPreference::set('print_settings.nfse', [
            'documento_fiscal_nfse' => [
                'additional_information' => ['customer_observations'],
            ],
        ], $company->id);

        $serviceOrder = ServiceOrder::query()->create([
            'number' => 'SO-LIMIT-001',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'customer_observations' => str_repeat('A', 2100),
            'order_date' => now()->toDateString(),
            'status' => ServiceOrderState::CLOSED->value,
            'priority' => ServiceOrderPriority::NORMAL->value,
            'type' => ServiceOrderType::MAINTENANCE->value,
            'created_by' => $user->id,
        ]);

        $serviceModel = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-LIMIT-001',
            'name' => 'Serviço limite',
            'price' => 200,
            'tax_rate' => 5,
            'nbs_code' => '123456789',
            'cnae_code' => '6201500',
            'municipal_tax_code' => '01.01',
            'is_active' => true,
        ]);

        ServiceOrderItem::query()->create([
            'service_order_id' => $serviceOrder->id,
            'service_id' => $serviceModel->id,
            'quantity' => 1,
            'unit_price' => 200,
            'created_by' => $user->id,
        ]);

        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFSE->value,
            'nfse_model' => NfseModel::MUNICIPAL->value,
            'issued_at' => now()->toDateString(),
        ], $user->id);

        $this->assertNotNull($document, $service->getMessage());

        $item = $document->items()->first();

        $this->assertNotNull($item);
        $this->assertSame(2000, mb_strlen((string) $item->additional_information));
    }

    public function test_nfse_generation_requires_service_choice_when_invoice_has_multiple_services(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);

        $serviceOrder = ServiceOrder::query()->create([
            'number' => 'SO-MULTI-001',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'order_date' => now()->toDateString(),
            'status' => ServiceOrderState::CLOSED->value,
            'priority' => ServiceOrderPriority::NORMAL->value,
            'type' => ServiceOrderType::MAINTENANCE->value,
            'created_by' => $user->id,
        ]);

        $firstService = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-MULTI-001',
            'name' => 'Instalação',
            'price' => 100,
            'tax_rate' => 3,
            'nbs_code' => '111111111',
            'cnae_code' => '6201500',
            'municipal_tax_code' => '01.01',
            'is_active' => true,
        ]);

        $secondService = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-MULTI-002',
            'name' => 'Treinamento operacional',
            'price' => 150,
            'tax_rate' => 4,
            'nbs_code' => '222222222',
            'cnae_code' => '8599604',
            'municipal_tax_code' => '08.02',
            'is_active' => true,
        ]);

        foreach ([$firstService, $secondService] as $serviceModel) {
            ServiceOrderItem::query()->create([
                'service_order_id' => $serviceOrder->id,
                'service_id' => $serviceModel->id,
                'quantity' => 1,
                'unit_price' => (float) $serviceModel->price,
                'created_by' => $user->id,
            ]);
        }

        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFSE->value,
            'nfse_model' => NfseModel::MUNICIPAL->value,
            'issued_at' => now()->toDateString(),
        ], $user->id);

        $this->assertNull($document);
        $this->assertSame(
            'A fatura possui mais de um serviço nas ordens de serviço. Selecione qual serviço deve ser usado na descrição do item da NFS-e.',
            $service->getMessage()
        );
    }

    public function test_nfse_generation_uses_selected_service_for_description_and_classification(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);

        $serviceOrder = ServiceOrder::query()->create([
            'number' => 'SO-SELECT-001',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'order_date' => now()->toDateString(),
            'status' => ServiceOrderState::CLOSED->value,
            'priority' => ServiceOrderPriority::NORMAL->value,
            'type' => ServiceOrderType::MAINTENANCE->value,
            'created_by' => $user->id,
        ]);

        $firstService = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-SELECT-001',
            'name' => 'Diagnóstico técnico',
            'price' => 100,
            'tax_rate' => 3,
            'nbs_code' => '111111111',
            'cnae_code' => '6201500',
            'municipal_tax_code' => '01.01',
            'is_active' => true,
        ]);

        $secondService = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-SELECT-002',
            'name' => 'Comissionamento',
            'price' => 150,
            'tax_rate' => 4,
            'nbs_code' => '222222222',
            'cnae_code' => '8599604',
            'municipal_tax_code' => '08.02',
            'is_active' => true,
        ]);

        foreach ([$firstService, $secondService] as $serviceModel) {
            ServiceOrderItem::query()->create([
                'service_order_id' => $serviceOrder->id,
                'service_id' => $serviceModel->id,
                'quantity' => 1,
                'unit_price' => (float) $serviceModel->price,
                'created_by' => $user->id,
            ]);
        }

        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFSE->value,
            'nfse_model' => NfseModel::MUNICIPAL->value,
            'issued_at' => now()->toDateString(),
            'nfse_service_id' => $secondService->id,
            'nfse_item_description' => 'Descrição de comissionamento ajustada',
            'nfse_additional_information' => 'OS #SO-SELECT-001 validada pelo usuário',
        ], $user->id);

        $this->assertNotNull($document, $service->getMessage());

        $item = $document->items()->first();

        $this->assertNotNull($item);
        $this->assertSame($secondService->id, $item->service_id);
        $this->assertSame('Descrição de comissionamento ajustada', $item->description);
        $this->assertSame('OS #SO-SELECT-001 validada pelo usuário', $item->additional_information);
        $this->assertSame('08.02', $item->municipal_tax_code);
        $this->assertSame('222222222', $item->nbs_code);
        $this->assertSame('8599604', $item->cnae_code);
        $this->assertSame(4.0, (float) $item->iss_rate);
    }

    public function test_confirm_invoice_uses_nfse_description_and_additional_information_from_confirmation_data(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);
        $category = FinancialCategory::query()->create([
            'company_id' => $company->id,
            'name' => 'Recebiveis Confirmacao',
            'is_active' => true,
            'allow_receivable' => true,
            'allow_cash_movement' => true,
        ]);

        $serviceOrder = ServiceOrder::query()->create([
            'number' => 'SO-CONFIRM-001',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'order_date' => now()->toDateString(),
            'status' => ServiceOrderState::CLOSED->value,
            'priority' => ServiceOrderPriority::NORMAL->value,
            'type' => ServiceOrderType::MAINTENANCE->value,
            'created_by' => $user->id,
        ]);

        $serviceModel = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-CONFIRM-001',
            'name' => 'Serviço de confirmação',
            'price' => 180,
            'tax_rate' => 5,
            'nbs_code' => '123456789',
            'cnae_code' => '6201500',
            'municipal_tax_code' => '01.01',
            'is_active' => true,
        ]);

        ServiceOrderItem::query()->create([
            'service_order_id' => $serviceOrder->id,
            'service_id' => $serviceModel->id,
            'quantity' => 1,
            'unit_price' => 180,
            'created_by' => $user->id,
        ]);

        $service = app(InvoiceService::class);
        $result = $service->confirm($invoice->fresh(), [
            'payment_method' => PaymentMethod::PIX->value,
            'payment_condition' => PaymentCondition::CASH->value,
            'financial_category_id' => $category->id,
            'nfse_item_description' => 'Descrição definida na confirmação',
            'nfse_additional_information' => 'Informação adicional definida na confirmação',
        ], $user->id);

        $this->assertNotNull($result, $service->getMessage());

        $document = $invoice->fresh()->fiscalDocuments()->where('document_type', DocumentModel::NFSE->value)->first();
        $item = $document?->items()->first();

        $this->assertNotNull($item);
        $this->assertSame('Descrição definida na confirmação', $item->description);
        $this->assertSame('Informação adicional definida na confirmação', $item->additional_information);
        $this->assertSame($category->id, $invoice->fresh()->financial_category_id);
        $this->assertSame($category->id, $invoice->fresh()->installments()->first()?->financial_category_id);
    }

    public function test_confirm_bank_slip_invoice_does_not_require_financial_account(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);
        $category = FinancialCategory::query()->create([
            'company_id' => $company->id,
            'name' => 'Recebiveis Boleto Sem Conta',
            'is_active' => true,
            'allow_receivable' => true,
            'allow_cash_movement' => true,
        ]);

        $serviceOrder = ServiceOrder::query()->create([
            'number' => 'SO-CONFIRM-NO-ACCOUNT',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'order_date' => now()->toDateString(),
            'status' => ServiceOrderState::CLOSED->value,
            'priority' => ServiceOrderPriority::NORMAL->value,
            'type' => ServiceOrderType::MAINTENANCE->value,
            'created_by' => $user->id,
        ]);
        $serviceModel = Service::query()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'service_code' => 'SRV-CONFIRM-NO-ACCOUNT',
            'name' => 'Servico sem conta financeira',
            'price' => 180,
            'tax_rate' => 5,
            'nbs_code' => '123456789',
            'cnae_code' => '6201500',
            'municipal_tax_code' => '01.01',
            'is_active' => true,
        ]);
        ServiceOrderItem::query()->create([
            'service_order_id' => $serviceOrder->id,
            'service_id' => $serviceModel->id,
            'quantity' => 1,
            'unit_price' => 180,
            'created_by' => $user->id,
        ]);

        $service = app(InvoiceService::class);
        $result = $service->confirm($invoice->fresh(), [
            'payment_method' => PaymentMethod::BANK_SLIP->value,
            'payment_condition' => PaymentCondition::DAYS_30->value,
            'financial_category_id' => $category->id,
            'mark_as_received' => true,
            'received_at' => now()->toDateString(),
        ], $user->id);

        $this->assertNotNull($result, $service->getMessage());
        $this->assertSame(1, $result['payments_count']);
        $this->assertNull($invoice->fresh()->installments()->first()?->financial_account_id);
        $this->assertFalse((bool) $invoice->fresh()->auto_bank_slip_issuance);
        $this->assertSame(0, CashMovement::query()->count());
    }

    public function test_card_confirmation_schedules_receipt_without_marking_customer_payment_as_bank_receipt(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);
        $category = FinancialCategory::create([
            'company_id' => $company->id, 'name' => 'Repasse cartão',
            'is_active' => true, 'allow_receivable' => true, 'allow_cash_movement' => true,
        ]);
        $account = FinancialAccount::create([
            'company_id' => $company->id, 'name' => 'Banco',
            'type' => FinancialAccountType::BANK->value,
            'is_active' => true, 'opening_balance' => 0, 'created_by' => $user->id,
        ]);
        $institution = CardInstitution::create([
            'company_id' => $company->id, 'name' => 'Stone', 'settlement_days' => 30, 'is_default' => true,
        ]);
        $serviceOrder = ServiceOrder::create([
            'number' => 'SO-CARD-CONFIRM', 'customer_id' => $customer->id, 'company_id' => $company->id,
            'invoice_id' => $invoice->id, 'order_date' => '2026-05-04',
            'status' => ServiceOrderState::CLOSED->value, 'priority' => ServiceOrderPriority::NORMAL->value,
            'type' => ServiceOrderType::MAINTENANCE->value, 'created_by' => $user->id,
        ]);
        $serviceModel = Service::create([
            'company_id' => $company->id, 'created_by' => $user->id, 'service_code' => 'SRV-CARD-CONFIRM',
            'name' => 'Serviço cartão', 'price' => 180, 'tax_rate' => 5, 'nbs_code' => '123456789',
            'cnae_code' => '6201500', 'municipal_tax_code' => '01.01', 'is_active' => true,
        ]);
        ServiceOrderItem::create([
            'service_order_id' => $serviceOrder->id, 'service_id' => $serviceModel->id,
            'quantity' => 1, 'unit_price' => 180, 'created_by' => $user->id,
        ]);
        $service = app(InvoiceService::class);
        $result = $service->confirm($invoice->fresh(), [
            'payment_method' => PaymentMethod::CREDIT_CARD->value,
            'payment_condition' => PaymentCondition::CASH->value,
            'card_payment_profile_id' => $institution->id, 'payment_date' => '2026-05-04',
            'financial_category_id' => $category->id, 'auto_register_receipt_on_due_date' => true,
            'auto_receipt_financial_account_id' => $account->id,
        ], $user->id);

        $this->assertNotNull($result, json_encode($service->getErrors()));
        $this->assertSame(0, $result['payments_count']);
        $receivable = $invoice->fresh()->accountReceivables()->first();
        $this->assertFalse($receivable->paid);
        $this->assertTrue($receivable->auto_register_receipt_on_due_date);
        $this->assertSame($account->id, $receivable->auto_receipt_financial_account_id);
        $this->assertSame('2026-06-03', $receivable->installments()->first()->due_date->toDateString());
        $this->assertDatabaseCount('cash_movements', 0);

        $this->artisan('account-receivables:process-auto-receipts', ['--date' => '2026-06-03'])->assertExitCode(0);
        $this->assertTrue($receivable->fresh()->paid);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_receivable_failure_rolls_back_confirmation_and_fiscal_documents(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);
        $category = FinancialCategory::create([
            'company_id' => $company->id, 'name' => 'Receitas',
            'is_active' => true, 'allow_receivable' => true, 'allow_cash_movement' => true,
        ]);
        $order = ServiceOrder::create([
            'number' => 'SO-ROLLBACK', 'customer_id' => $customer->id, 'company_id' => $company->id,
            'invoice_id' => $invoice->id, 'order_date' => now()->toDateString(),
            'status' => ServiceOrderState::CLOSED, 'priority' => ServiceOrderPriority::NORMAL,
            'type' => ServiceOrderType::MAINTENANCE, 'created_by' => $user->id,
        ]);
        $item = Service::create([
            'company_id' => $company->id, 'created_by' => $user->id, 'service_code' => 'SRV-ROLLBACK',
            'name' => 'Serviço', 'price' => 180, 'tax_rate' => 5, 'nbs_code' => '123456789',
            'cnae_code' => '6201500', 'municipal_tax_code' => '01.01', 'is_active' => true,
        ]);
        ServiceOrderItem::create([
            'service_order_id' => $order->id, 'service_id' => $item->id,
            'quantity' => 1, 'unit_price' => 180, 'created_by' => $user->id,
        ]);
        $before = $invoice->fresh()->getRawOriginal();
        $attempted = false;
        AccountReceivable::creating(function () use (&$attempted, $invoice): void {
            $attempted = true;
            $this->assertSame(1, $invoice->fiscalDocuments()->count());
            throw new \RuntimeException('Falha simulada após gerar o documento fiscal.');
        });

        $service = app(InvoiceService::class);
        $result = $service->confirm($invoice, [
            'payment_method' => PaymentMethod::PIX->value,
            'payment_condition' => PaymentCondition::CASH->value,
            'financial_category_id' => $category->id,
        ], $user->id);

        $this->assertNull($result);
        $this->assertTrue($attempted);
        $this->assertTrue($service->hasError());
        $this->assertSame($before, $invoice->fresh()->getRawOriginal());
        $this->assertSame(0, $invoice->fiscalDocuments()->count());
        $this->assertSame(0, $invoice->accountReceivables()->count());
        $this->assertDatabaseCount('cash_movements', 0);
    }

    /**
     * @return array{Company, Partner, Invoice}
     */
    public function test_simples_invoice_keeps_requisition_lines_and_consolidates_only_services_after_discount(): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);
        $company->fiscalProfile->update([
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL,
            'allow_unconditional_discount_nfse' => true,
        ]);
        $owner = ['company_id' => $company->id, 'created_by' => $user->id];
        $source = $owner + ['customer_id' => $customer->id, 'invoice_id' => $invoice->id];
        $product = Product::create($owner + [
            'product_code' => 'P-01', 'name' => 'Rolamento', 'unit' => Unit::UN->value,
            'origin_sale_price' => OriginSalePrice::FREE->value, 'sale_price_value' => 100, 'is_active' => true,
        ]);
        ProductTax::create([
            'product_id' => $product->id, 'created_by' => $user->id,
            'product_origin' => Origin::NACIONAL->value, 'ncm_code' => '84821010',
        ]);
        $maintenance = Service::create($owner + [
            'service_code' => 'S-01', 'name' => 'Manutenção', 'price' => 100, 'tax_rate' => 5,
            'municipal_tax_code' => '14.01', 'nbs_code' => '123456789', 'is_active' => true,
        ]);

        $lines = [];
        foreach ([1, 2] as $number) {
            $requisition = Requisition::create($source + [
                'number' => "REQ-{$number}", 'sale_date' => today(),
                'status' => RequisitionStatus::CLOSED, 'stock_consumed' => false,
            ]);
            $line = ['quantity' => $number, 'unit_price' => 100, 'created_by' => $user->id];
            $lines[] = RequisitionItem::create($line + [
                'requisition_id' => $requisition->id, 'product_id' => $product->id,
                'unit_of_measure' => Unit::UN->value,
            ])->id;
            $order = ServiceOrder::create($source + [
                'number' => "OS-{$number}", 'order_date' => today(), 'status' => ServiceOrderState::CLOSED,
                'priority' => ServiceOrderPriority::NORMAL, 'type' => ServiceOrderType::MAINTENANCE,
            ]);
            ServiceOrderItem::create($line + ['service_order_id' => $order->id, 'service_id' => $maintenance->id]);
        }

        $this->applyClosingDiscount($invoice, $user, 60);
        $service = app(InvoiceService::class);
        $nfe = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFE->value,
            'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO->value,
            'operation_type' => OperationType::SAIDA->value, 'issue_purpose' => IssuePurpose::NORMAL->value,
            'is_final_consumer' => true, 'buyer_presence_indicator' => BuyerPresenceIndicator::OUTROS->value,
            'freight_data' => ['modalidade_frete' => FreightModality::SEM_FRETE->value],
            'issued_at' => today()->toDateString(), 'movement_at' => today()->toDateString(),
        ], $user->id);
        $this->assertNotNull($nfe, $service->getMessage());
        $this->assertEqualsCanonicalizing($lines, $nfe->items->pluck('requisition_item_id')->all());
        $this->assertEquals(300, $nfe->items->sum('total_price'));
        $this->assertEquals(30, $nfe->items->sum('discount_amount'));

        $nfse = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => DocumentModel::NFSE->value, 'nfse_model' => NfseModel::NACIONAL->value,
            'issued_at' => today()->toDateString(),
        ], $user->id);
        $this->assertNotNull($nfse, $service->getMessage());
        $item = $nfse->items->sole();
        $this->assertSame($maintenance->id, $item->service_id);
        $this->assertEquals(300, $item->total_price);
        $this->assertEquals(30, $item->discount_amount);
        $this->assertCount(2, $item->fiscal_snapshot['service_order_ids']);
        $this->assertCount(2, $item->fiscal_snapshot['service_orders']);
        $this->assertEquals(540, $invoice->fresh()->total_amount);
    }

    public static function rtcConfiguration(): array
    {
        return ['configured' => [true], 'missing regime' => [false]];
    }

    #[DataProvider('rtcConfiguration')]
    public function test_rtc_invoice_preserves_requisition_and_production_origins_and_rolls_back_pending_configuration(bool $configured): void
    {
        $user = User::factory()->create();
        [$company, $customer, $invoice] = $this->createInvoiceContext($user);
        $profile = $company->fiscalProfile;
        $profile->update(['tax_regime' => TaxRegime::SIMPLES_NACIONAL]);
        $category = FiscalRevenueCategory::create(['company_id' => $company->id, 'code' => 'P', 'name' => 'Produtos',
            'item_type' => 'product', 'activity_type' => 'Produtos', 'is_active' => true]);
        $profile->update(['default_resale_category_id' => $category->id, 'default_manufacturing_category_id' => $category->id]);
        if ($configured) {
            $period = FiscalRegimePeriod::create(['company_id' => $company->id, 'fiscal_profile_id' => $profile->id,
                'tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'ibs_cbs_regime' => 'simples_das', 'valid_from' => '2027-01-01']);
            FiscalEffectiveRate::create(['company_id' => $company->id, 'fiscal_revenue_category_id' => $category->id,
                'fiscal_regime_period_id' => $period->id, 'valid_from' => '2027-01-01', 'ibs_rate' => '0.1000', 'cbs_rate' => '1.0000']);
        }
        $rule = FiscalRule::create(['company_id' => $company->id, 'fiscal_profile_id' => $profile->id,
            'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO, 'tax_regime' => TaxRegime::SIMPLES_NACIONAL,
            'cfop' => '5102', 'cst_ibs_cbs' => '000', 'classificacao_tributaria_ibs_cbs' => '000001',
            'ibs_cbs_source' => 'category', 'valid_from' => '2027-01-01', 'is_active' => true,
            'rtc_base_policy' => ['basis' => 'Exemplo fictício conferido para teste', 'sn' => []]]);
        $rule->replicate()->fill(['is_custom_manufacturing' => true, 'cfop' => '5101'])->save();
        $product = Product::create(['company_id' => $company->id, 'created_by' => $user->id,
            'product_code' => 'RTC', 'name' => 'Produto RTC', 'unit' => 'UN', 'origin_sale_price' => 'free', 'sale_price_value' => 100]);
        ProductTax::create(['product_id' => $product->id, 'created_by' => $user->id, 'product_origin' => '0', 'ncm_code' => '84821010']);
        $production = ProductionOrder::create(['company_id' => $company->id, 'created_by' => $user->id,
            'customer_id' => $customer->id, 'status' => 'queued', 'destination_type' => 'direct_delivery']);
        $origins = [];
        foreach ([1, 2] as $number) {
            $req = Requisition::create(['company_id' => $company->id, 'created_by' => $user->id, 'customer_id' => $customer->id,
                'invoice_id' => $invoice->id, 'number' => 'RTC-'.$number, 'sale_date' => today(), 'status' => 'closed',
                'stock_consumed' => false, 'production_order_id' => $number === 2 ? $production->id : null]);
            $origins[] = RequisitionItem::create(['requisition_id' => $req->id, 'product_id' => $product->id, 'quantity' => $number,
                'unit_price' => 100, 'discount_amount' => 5 * $number, 'unit_of_measure' => 'UN', 'created_by' => $user->id])->id;
        }
        $this->applyClosingDiscount($invoice, $user, 30);
        $before = $invoice->fresh()->getRawOriginal();
        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), [
            'document_type' => 'nfe', 'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO->value,
            'operation_type' => '1', 'issue_purpose' => '1', 'is_final_consumer' => true,
            'buyer_presence_indicator' => BuyerPresenceIndicator::OUTROS->value,
            'freight_data' => ['modalidade_frete' => '9'], 'issued_at' => '2027-01-10', 'movement_at' => '2027-01-10',
        ], $user->id, false);
        if (! $configured) {
            $this->assertNull($document);
            $this->assertTrue($service->hasError());
            $this->assertSame(0, $invoice->fiscalDocuments()->count());
            $this->assertSame($before, $invoice->fresh()->getRawOriginal());
            $this->assertSame(0, $invoice->accountReceivables()->count());

            return;
        }
        $this->assertNotNull($document, (string) $service->getMessage());
        $items = $document->items()->orderBy('item_number')->get();
        $this->assertCount(2, $items);
        $this->assertSame($origins, $items->pluck('requisition_item_id')->all());
        $this->assertSame(['5102', '5101'], $items->pluck('cfop_code')->all());
        $this->assertSame(['resale', 'manufacturing'], $items->map(fn ($item) => $item->fiscal_snapshot['metadata']['rtc']['activity'])->all());
        $this->assertSame(['85.00', '170.00'], $items->map(fn ($item) => $item->fiscal_snapshot['metadata']['rtc']['taxes']['cbs']['base'])->all());
        $this->assertSame(300.0, (float) $items->sum('total_price'));
        $this->assertSame(45.0, (float) $items->sum('discount_amount'));
        $this->assertSame(255.0, (float) $invoice->fresh()->total_amount);
    }

    private function createInvoiceContext(User $user): array
    {
        $company = Company::query()->create([
            'name' => 'Empresa Invoice',
            'document_number' => '12345678000199',
            'address' => ['city' => 'Sao Paulo', 'state' => 'SP'],
            'created_by' => $user->id,
        ]);

        FiscalProfile::query()->create([
            'company_id' => $company->id,
            'tax_regime' => TaxRegime::LUCRO_PRESUMIDO->value,
            'cfop_rules' => [
                OperationNature::VENDA_DENTRO_ESTADO->value => [
                    'default_cfop' => '5102',
                    'exceptions' => [],
                ],
            ],
            'iss_rate_default' => 5,
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $customer = Partner::query()->create([
            'name' => 'Cliente Invoice',
            'document_type' => 'CNPJ',
            'document_number' => '22345678000188',
            'created_by' => $user->id,
        ]);
        $customer->companies()->attach($company, ['is_active' => true, 'type' => '["customer"]']);

        $invoice = Invoice::query()->create([
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'invoice_number' => 'INV-001',
            'invoice_date' => now()->toDateString(),
            'status' => InvoiceStatus::PENDING->value,
            'pending' => true,
            'confirmed' => false,
            'canceled' => false,
            'created_by' => $user->id,
        ]);

        return [$company, $customer, $invoice];
    }
}
