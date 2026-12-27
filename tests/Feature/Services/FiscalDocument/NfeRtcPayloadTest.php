<?php

namespace Tests\Feature\Services\FiscalDocument;

use App\Enum\FiscalDocument\OperationNature;
use App\Enum\Tax\TaxRegime;
use App\Jobs\ProcessQueuedNfeEmissionJob;
use App\Models\Address;
use App\Models\Company;
use App\Models\CompanyPartner;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Models\FiscalEffectiveRate;
use App\Models\FiscalProfile;
use App\Models\FiscalRegimePeriod;
use App\Models\FiscalRevenueCategory;
use App\Models\FiscalRule;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\Product;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Models\User;
use App\Services\Fiscal\Actions\PersistFiscalSnapshotAction;
use App\Services\Fiscal\Actions\ResolveFiscalContextAction;
use App\Services\Fiscal\NfeConfigService;
use App\Services\FiscalDocument\Actions\BuildNfePayloadAction;
use App\Services\FiscalDocument\Actions\SendNfeAction;
use App\Services\FiscalDocument\FiscalEmissionPreflightService;
use App\Services\FiscalDocument\NfeDocumentService;
use App\Services\FiscalDocument\Validators\Items\NfeItemValidator;
use App\Services\Invoice\InvoiceDiscountService;
use App\Services\Invoice\InvoiceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class NfeRtcPayloadTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Company $company;

    private Partner $customer;

    private FiscalProfile $profile;

    private FiscalRegimePeriod $period;

    private FiscalEffectiveRate $rate;

    private FiscalRule $rule;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-01-10 10:00:00'));
        Bus::fake();
        $this->actor = User::factory()->create();
        $this->company = Company::create(['name' => 'Emitente RTC', 'document_number' => '12345678000199',
            'address' => ['state' => 'SP', 'city_code' => '3550308'], 'created_by' => $this->actor->id]);
        $this->actor->companies()->attach($this->company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->actor);
        $this->profile = $this->company->fiscalProfile()->create(['tax_regime' => TaxRegime::SIMPLES_NACIONAL,
            'icms_csosn_default' => '102', 'is_active' => true]);
        $this->period = FiscalRegimePeriod::create(['company_id' => $this->company->id, 'fiscal_profile_id' => $this->profile->id,
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'ibs_cbs_regime' => 'simples_das', 'valid_from' => '2027-01-01']);
        $category = FiscalRevenueCategory::make(['code' => 'R', 'name' => 'Revenda', 'item_type' => 'product', 'activity_type' => 'Revenda', 'is_active' => true]);
        $category->forceFill(['company_id' => $this->company->id])->save();
        $this->profile->update(['default_resale_category_id' => $category->id]);
        $this->rate = FiscalEffectiveRate::create(['company_id' => $this->company->id, 'fiscal_revenue_category_id' => $category->id,
            'fiscal_regime_period_id' => $this->period->id, 'valid_from' => '2027-01-01', 'valid_until' => '2027-01-31',
            'ibs_rate' => '0.1000', 'cbs_rate' => '1.0000']);
        $this->rule = FiscalRule::create(['company_id' => $this->company->id, 'fiscal_profile_id' => $this->profile->id,
            'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO, 'tax_regime' => TaxRegime::SIMPLES_NACIONAL,
            'cfop' => '5102', 'csosn' => '102', 'cst_ibs_cbs' => '000', 'classificacao_tributaria_ibs_cbs' => '000001',
            'ibs_cbs_source' => 'category', 'valid_from' => '2027-01-01', 'is_active' => true,
            'rtc_base_policy' => ['basis' => 'Exemplo fictício de teste, parâmetros manuais', 'sn' => [], 'regular' => ['icms'], 'icms' => [],
                'contributions' => 'omit_2027', 'ipi' => 'not_applicable', 'totalization' => 'commercial']]);
        $this->product = Product::create(['company_id' => $this->company->id, 'created_by' => $this->actor->id,
            'product_code' => 'P1', 'name' => 'Produto RTC', 'unit' => 'UN', 'origin_sale_price' => 'free', 'sale_price_value' => 100,
            'ibs_cbs_classification_code' => '000001']);
        $this->customer = Partner::create(['name' => 'Cliente', 'document_type' => 'CPF', 'document_number' => '12345678909', 'created_by' => $this->actor->id]);
        $pivot = CompanyPartner::create(['company_id' => $this->company->id, 'partner_id' => $this->customer->id, 'type' => ['customer'], 'is_active' => true]);
        Address::create(['company_partner_id' => $pivot->id, 'street' => 'Rua de teste', 'number' => '1', 'neighborhood' => 'Centro',
            'city' => 'São Paulo', 'city_code' => '3550308', 'state' => 'SP', 'postal_code' => '01001000', 'created_by' => $this->actor->id]);
    }

    private function document(array $extra = []): FiscalDocument
    {
        $document = FiscalDocument::create($extra + ['company_id' => $this->company->id, 'customer_id' => $this->customer->id,
            'document_type' => 'nfe', 'operation_type' => '1', 'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO,
            'issue_purpose' => '1', 'buyer_presence_indicator' => '1', 'status' => 'pending', 'nfe_status' => 'pending',
            'issued_at' => '2027-01-10', 'movement_at' => '2027-01-10', 'freight_data' => ['modalidade_frete' => '9'], 'created_by' => $this->actor->id]);
        $document->taxDetail()->create(['company_id' => $this->company->id, 'freight_data' => ['modalidade_frete' => '9'],
            'payment_data' => ['formas_pagamento' => [['meio_pagamento' => '90', 'valor' => '0.00']]]]);

        return $document;
    }

    private function item(FiscalDocument $document, array $extra = []): FiscalDocumentItem
    {
        return $document->items()->create($extra + ['product_id' => $this->product->id, 'product_code' => 'P1', 'description' => 'Produto RTC',
            'item_number' => 1, 'product_origin' => '0', 'ncm_code' => '84821010', 'unit_of_measure' => 'UN', 'included_in_total' => true,
            'quantity' => '1.5000', 'unit_price' => '100.00', 'total_price' => '150.00', 'discount_amount' => '15.00',
            'freight_amount' => '5.00', 'insurance_amount' => '2.00', 'other_expenses_amount' => '3.00', 'created_by' => $this->actor->id]);
    }

    private function calculate(FiscalDocument $document): void
    {
        $resolver = app(ResolveFiscalContextAction::class);
        $decisions = $resolver->execute($document, $document->items()->get()->all());
        $this->assertFalse($resolver->hasError(), (string) $resolver->getMessage());
        $persist = app(PersistFiscalSnapshotAction::class);
        $this->assertTrue($persist->execute($document, $decisions), (string) $persist->getMessage());
        $document->refresh();
    }

    private function build(FiscalDocument $document): array
    {
        $builder = new BuildNfePayloadAction;
        $payload = $builder->execute($document);
        $this->assertNotNull($payload, (string) $builder->getMessage());

        return $payload;
    }

    public function test_sn_payload_uses_total_ibs_and_verified_sn_totals_without_adding_highlights_to_price(): void
    {
        $document = $this->document();
        $item = $this->item($document);
        $commercial = $item->fresh()->only(['unit_price', 'total_price', 'discount_amount']);
        $this->calculate($document);
        $payload = $this->build($document);
        $group = $payload['itens'][0]['imposto']['ibs_cbs'];
        $this->assertSame(['aliquota_ibs' => '0.1000', 'valor_ibs' => '0.15', 'aliquota_cbs' => '1.0000', 'valor_cbs' => '1.45'], $group['simples_nacional']);
        $this->assertArrayNotHasKey('grupo_ibs_cbs', $group);
        $this->assertArrayNotHasKey('pis', $payload['itens'][0]['imposto']);
        $this->assertArrayNotHasKey('cofins', $payload['itens'][0]['imposto']);
        $this->assertSame(['situacao_tributaria' => '102'], $payload['itens'][0]['imposto']['icms']);
        $this->assertSame('145.00', $payload['totais']['icms']['valor_total']);
        $this->assertSame('145.00', $payload['totais']['valor_total_rtc']);
        $this->assertSame('145.00', $payload['itens'][0]['valor_total_item']);
        $this->assertSame(['ibs_simples_nacional_total' => '0.15', 'cbs_simples_nacional_total' => '1.45'], $payload['totais']['ibs_cbs']);
        $this->assertSame('1.5000', $payload['itens'][0]['quantidade_comercial']);
        $this->assertSame('100.0000000000', $payload['itens'][0]['valor_unitario_comercial']);
        $this->assertSame($commercial, $item->fresh()->only(['unit_price', 'total_price', 'discount_amount']));
        $preflight = app(FiscalEmissionPreflightService::class);
        $this->assertNotNull($preflight->validateForQueue($document), $preflight->getMessage().' '.json_encode($preflight->getErrors()));
        NfeItemValidator::validate(['issued_at' => '2027-01-10', 'items' => $document->items()->get()->map->toArray()->all()]);
    }

    public function test_zero_sn_and_a_non_incident_product_share_the_note_without_fictitious_regular_groups(): void
    {
        $this->rate->update(['ibs_rate' => '0', 'cbs_rate' => '0']);
        $none = $this->product->replicate();
        $none->fill(['product_code' => 'P2', 'ibs_cbs_classification_code' => '410001'])->save();
        $this->rule->replicate()->fill(['cst_ibs_cbs' => '410', 'classificacao_tributaria_ibs_cbs' => '410001', 'ibs_cbs_source' => 'none'])->save();
        $document = $this->document();
        $this->item($document);
        $this->item($document, ['item_number' => 2, 'product_id' => $none->id, 'product_code' => 'P2']);
        $this->calculate($document);
        $payload = $this->build($document);
        $this->assertSame('0.00', $payload['itens'][0]['imposto']['ibs_cbs']['simples_nacional']['valor_ibs']);
        $this->assertSame(['situacao_tributaria' => '410', 'classificacao_tributaria' => '410001'], $payload['itens'][1]['imposto']['ibs_cbs']);
        $this->assertSame('290.00', $payload['totais']['valor_total_rtc']);
        $this->assertSame('0.00', $payload['totais']['ibs_cbs']['ibs_simples_nacional_total']);
    }

    public function test_regular_standalone_note_requires_explicit_outside_totalization_and_uses_distinct_icms_base(): void
    {
        $this->profile->update(['tax_regime' => TaxRegime::LUCRO_PRESUMIDO, 'icms_csosn_default' => null, 'icms_cst_default' => '00',
            'icms_modalidade_base_calculo' => '3', 'icms_aliquota_interna' => 10]);
        $this->period->update(['tax_regime' => TaxRegime::LUCRO_PRESUMIDO, 'ibs_cbs_regime' => 'regular']);
        $this->rate->update(['ibs_rate' => null, 'ibs_state_rate' => '0.0500', 'ibs_city_rate' => '0.0500']);
        $policy = $this->rule->rtc_base_policy;
        $policy['totalization'] = 'add_regular';
        $this->rule->update(['tax_regime' => TaxRegime::LUCRO_PRESUMIDO, 'ibs_cbs_source' => 'regular', 'csosn' => null, 'cst_icms' => '00', 'rtc_base_policy' => $policy]);
        $document = $this->document();
        $this->item($document);
        $this->calculate($document);
        $payload = $this->build($document);
        $tax = $payload['itens'][0]['imposto'];
        $this->assertSame('145.00', $tax['icms']['valor_base_calculo']);
        $this->assertSame('14.50', $tax['icms']['valor']);
        $this->assertSame('130.50', $tax['ibs_cbs']['grupo_ibs_cbs']['valor_base_calculo']);
        $this->assertSame('0.14', $tax['ibs_cbs']['grupo_ibs_cbs']['valor_total_ibs']);
        $this->assertSame('1.31', $tax['ibs_cbs']['grupo_ibs_cbs']['cbs']['valor']);
        $this->assertSame('145.00', $payload['totais']['icms']['valor_total']);
        $this->assertSame('146.45', $payload['totais']['valor_total_rtc']);
        $this->assertSame('146.45', $payload['itens'][0]['valor_total_item']);
    }

    private function invoice(): Invoice
    {
        $invoice = Invoice::create(['company_id' => $this->company->id, 'customer_id' => $this->customer->id,
            'invoice_number' => 'F-RTC', 'invoice_date' => '2027-01-10', 'status' => 'pending', 'pending' => true,
            'confirmed' => false, 'canceled' => false, 'created_by' => $this->actor->id]);
        $this->product->tax()->create(['product_origin' => '0', 'ncm_code' => '84821010', 'created_by' => $this->actor->id]);
        foreach ([1, 2] as $number) {
            $requisition = Requisition::create(['company_id' => $this->company->id, 'customer_id' => $this->customer->id,
                'invoice_id' => $invoice->id, 'number' => 'R-'.$number, 'sale_date' => '2027-01-10', 'status' => 'closed',
                'stock_control_enabled' => false, 'stock_consumed' => false, 'created_by' => $this->actor->id]);
            RequisitionItem::create(['requisition_id' => $requisition->id, 'product_id' => $this->product->id,
                'quantity' => $number, 'unit_price' => 100, 'unit_of_measure' => 'UN', 'created_by' => $this->actor->id]);
        }
        $discounts = app(InvoiceDiscountService::class);
        $weights = array_map(fn ($row) => $row['base'], $discounts->rows($invoice));
        $shares = array_map(fn ($value) => $value / 1000000, $discounts->allocate(100000000, $weights));
        $discounts->apply($invoice, 30, $shares, 'Desconto fictício de teste', $this->actor->id);

        return $invoice->fresh();
    }

    private function invoiceDocument(Invoice $invoice): FiscalDocument
    {
        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice, ['document_type' => 'nfe', 'operation_type' => '1',
            'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO->value, 'issue_purpose' => '1', 'is_final_consumer' => true,
            'buyer_presence_indicator' => '1', 'issued_at' => '2027-01-10', 'movement_at' => '2027-01-10',
            'freight_data' => ['modalidade_frete' => '9']], $this->actor->id, false);
        $this->assertNotNull($document, (string) $service->getMessage());
        $document->taxDetail()->update(['payment_data' => ['formas_pagamento' => [['meio_pagamento' => '90', 'valor' => '0.00']]]]);

        return $document;
    }

    public function test_invoice_payload_preserves_two_requisition_lines_and_allocated_discounts(): void
    {
        $invoice = $this->invoice();
        $document = $this->invoiceDocument($invoice);
        $ids = $invoice->requisitions->flatMap->items->pluck('id')->all();
        $payload = $this->build($document);
        $this->assertCount(2, $payload['itens']);
        $this->assertSame($ids, $document->items->pluck('requisition_item_id')->all());
        $this->assertSame('300.00', $payload['totais']['icms']['valor_produtos_total']);
        $this->assertSame('30.00', $payload['totais']['icms']['valor_desconto_total']);
        $this->assertSame('270.00', $payload['totais']['valor_total_rtc']);
        $this->assertSame('0.27', $payload['totais']['ibs_cbs']['ibs_simples_nacional_total']);
        $this->assertSame('2.70', $payload['totais']['ibs_cbs']['cbs_simples_nacional_total']);
        $this->assertSame(270.0, (float) $invoice->fresh()->total_amount);
        $this->assertDatabaseCount('account_receivables', 0);
    }

    public function test_positive_regular_taxes_cannot_silently_increase_the_billed_commercial_portion(): void
    {
        $this->period->update(['ibs_cbs_regime' => 'regular']);
        $this->rate->update(['ibs_rate' => null, 'ibs_state_rate' => '0.1000', 'ibs_city_rate' => '0.0000']);
        $policy = $this->rule->rtc_base_policy;
        $policy['totalization'] = 'add_regular';
        $policy['regular'] = [];
        $this->rule->update(['ibs_cbs_source' => 'regular', 'rtc_base_policy' => $policy]);
        $invoice = $this->invoice();
        $document = $this->invoiceDocument($invoice);
        $send = new SendNfeAction($this->actor->id);
        $this->assertFalse($send->execute($document));
        $this->assertStringContainsString('parcela comercial faturada', $send->getMessage());
        $this->assertSame(270.0, (float) $invoice->fresh()->total_amount);
        $this->assertDatabaseCount('nfe_sequences', 0);
        $this->assertDatabaseCount('account_receivables', 0);
    }

    public function test_partial_return_serializes_original_rounded_amounts_and_keeps_the_reference(): void
    {
        $original = $this->document(['operation_type' => '0']);
        $originItem = $this->item($original);
        $this->calculate($original);
        $original->update(['authorized_at' => now(), 'document_key' => str_repeat('1', 44)]);
        $this->rule->replicate()->fill(['operation_nature' => OperationNature::DEVOLUCAO_COMPRA, 'ibs_cbs_source' => 'original', 'cfop' => '5202'])->save();
        $this->rate->update(['ibs_rate' => '20', 'cbs_rate' => '30']);
        $return = $this->document(['operation_nature' => OperationNature::DEVOLUCAO_COMPRA, 'issue_purpose' => '4']);
        $item = $this->item($return, ['quantity' => '0.5000', 'total_price' => '50.00', 'discount_amount' => '5.00',
            'freight_amount' => '1.67', 'insurance_amount' => '0.67', 'other_expenses_amount' => '1.00']);
        $item->originItems()->attach($originItem->id, ['origin_fiscal_document_id' => $original->id, 'return_fiscal_document_id' => $return->id,
            'linked_quantity' => '0.5000', 'linked_value' => 50, 'origin_document_key' => $original->document_key]);
        $this->calculate($return);
        $payload = $this->build($return);
        $this->assertSame('0.05', $payload['itens'][0]['imposto']['ibs_cbs']['simples_nacional']['valor_ibs']);
        $this->assertSame('0.48', $payload['itens'][0]['imposto']['ibs_cbs']['simples_nacional']['valor_cbs']);
        $this->assertSame('0.1000', $payload['itens'][0]['imposto']['ibs_cbs']['simples_nacional']['aliquota_ibs']);
        $this->assertSame($original->document_key, $payload['notas_referenciadas'][0]['nfe']['chave']);
        $this->assertSame('48.33', $item->fresh()->fiscal_snapshot['metadata']['rtc']['taxes']['cbs']['base']);
    }

    public static function missingEmissionParameters(): array
    {
        return array_map(fn ($case) => [$case], ['contributions', 'ipi', 'totalization', 'icms', 'own_icms', 'pis', 'payment', 'unknown_group']);
    }

    #[DataProvider('missingEmissionParameters')]
    public function test_missing_or_contradictory_transition_data_never_uses_legacy_defaults(string $case): void
    {
        $policy = $this->rule->rtc_base_policy;
        if (in_array($case, ['contributions', 'ipi', 'totalization'], true)) {
            unset($policy[$case]);
            $this->rule->update(['rtc_base_policy' => $policy]);
        }
        if ($case === 'icms') {
            $this->rule->update(['csosn' => null]);
            $this->profile->update(['icms_csosn_default' => null]);
        }
        $document = $this->document();
        $taxData = match ($case) {
            'own_icms' => ['imposto' => ['icms' => ['situacao_tributaria' => '102', 'valor_base_calculo' => '150.00', 'aliquota' => '18.0000', 'valor' => '27.00']]],
            'pis' => ['imposto' => ['pis' => ['situacao_tributaria' => '49', 'aliquota' => '0.6500', 'valor' => '0.98']]],
            'unknown_group' => ['imposto_devolvido' => ['valor' => '10.00']],
            default => [],
        };
        $this->item($document, ['tax_data' => $taxData]);
        if ($case === 'payment') {
            $document->taxDetail()->update(['payment_data' => []]);
        }
        $service = app(NfeDocumentService::class);
        $this->assertFalse($service->emitir($document, $this->actor->id));
        $this->assertNotEmpty($service->getMessage());
        $this->assertNotSame('queued', $document->fresh()->nfe_status?->value);
        $this->assertDatabaseCount('nfe_sequences', 0);
        Bus::assertNotDispatched(ProcessQueuedNfeEmissionJob::class);
    }

    public function test_manual_icms_money_cannot_be_rounded_into_a_different_tax_base(): void
    {
        $this->profile->update(['tax_regime' => TaxRegime::LUCRO_PRESUMIDO, 'icms_csosn_default' => null]);
        $this->period->update(['tax_regime' => TaxRegime::LUCRO_PRESUMIDO, 'ibs_cbs_regime' => 'regular']);
        $this->rule->update(['tax_regime' => TaxRegime::LUCRO_PRESUMIDO, 'ibs_cbs_source' => 'regular', 'csosn' => null, 'cst_icms' => '00']);
        $document = $this->document();
        $this->item($document, ['tax_data' => ['imposto' => ['icms' => ['situacao_tributaria' => '00', 'modalidade_base_calculo' => '3',
            'valor_base_calculo' => '1.005', 'aliquota' => '50.0000', 'valor' => '0.50']]]]);
        $service = app(NfeDocumentService::class);
        $this->assertFalse($service->emitir($document, $this->actor->id));
        $this->assertStringContainsString('valor_base_calculo', $service->getMessage());
        $this->assertDatabaseCount('nfe_sequences', 0);
        Bus::assertNotDispatched(ProcessQueuedNfeEmissionJob::class);
    }

    public function test_fractional_quantity_and_half_up_rounding_are_kept_in_decimal_payload(): void
    {
        $this->rate->update(['ibs_rate' => '0', 'cbs_rate' => '1']);
        $document = $this->document();
        $this->item($document, ['quantity' => '0.0050', 'total_price' => '0.50', 'discount_amount' => '0', 'freight_amount' => '0',
            'insurance_amount' => '0', 'other_expenses_amount' => '0']);
        $this->calculate($document);
        $payload = $this->build($document);
        $this->assertSame('0.0050', $payload['itens'][0]['quantidade_comercial']);
        $this->assertSame('0.50', $payload['itens'][0]['valor_bruto']);
        $this->assertSame('0.01', $payload['itens'][0]['imposto']['ibs_cbs']['simples_nacional']['valor_cbs']);
        $this->assertSame('0.50', $payload['totais']['valor_total_rtc']);
    }

    public static function alterations(): array
    {
        return array_map(fn ($case) => [$case], ['rate', 'rule', 'price', 'discount', 'quantity', 'ncm', 'cfop', 'date', 'recipient', 'tax_data', 'tenant']);
    }

    #[DataProvider('alterations')]
    public function test_stale_drafts_block_before_numbering_without_changing_commercial_values(string $case): void
    {
        $document = $this->document();
        $item = $this->item($document);
        $this->calculate($document);
        match ($case) {
            'rate' => $this->rate->update(['cbs_rate' => '2.0000']),
            'rule' => $this->rule->update(['cfop' => '5101']),
            'price' => $item->update(['unit_price' => 90]),
            'discount' => $item->update(['discount_amount' => 10]),
            'quantity' => $item->update(['quantity' => '1.4000']),
            'ncm' => $item->update(['ncm_code' => '84821011']),
            'cfop' => $item->update(['cfop_code' => '5101']),
            'date' => $document->update(['issued_at' => '2027-02-01', 'movement_at' => '2027-02-01']),
            'recipient' => $document->update(['is_final_consumer' => false]),
            'tax_data' => $item->update(['tax_data' => ['imposto' => ['icms' => ['situacao_tributaria' => '900']]]]),
            'tenant' => $document->update(['company_id' => Company::create(['name' => 'Outra', 'address' => [], 'created_by' => $this->actor->id])->id]),
        };
        $before = $document->fresh()->getRawOriginal();
        $send = new SendNfeAction($this->actor->id);
        $this->assertFalse($send->execute($document->fresh()));
        $this->assertNotEmpty($send->getErrors());
        $this->assertSame($before, $document->fresh()->getRawOriginal());
        $this->assertDatabaseCount('nfe_sequences', 0);
        $this->assertDatabaseCount('account_receivables', 0);
    }

    public function test_manual_draft_is_calculated_once_before_queue_and_dates_are_not_replaced_on_retry(): void
    {
        $document = $this->document();
        $this->item($document);
        $service = app(NfeDocumentService::class);
        $this->assertTrue($service->emitir($document, $this->actor->id), $service->getMessage().' '.json_encode($service->getErrors()));
        Bus::assertDispatched(ProcessQueuedNfeEmissionJob::class);
        $snapshot = $document->items()->sole()->fiscal_snapshot;
        $this->travelTo(Carbon::parse('2027-02-01 11:00:00'));
        $payload = $this->build($document->fresh());
        $this->assertStringStartsWith('2027-01-10T', $payload['data_emissao']);
        $this->assertStringStartsWith('2027-01-10T', $payload['data_entrada_saida']);
        $this->assertSame('1.0000', $payload['itens'][0]['imposto']['ibs_cbs']['simples_nacional']['aliquota_cbs']);
        $this->assertSame($snapshot, $document->items()->sole()->fiscal_snapshot);
    }

    public function test_2026_draft_cannot_silently_use_2027_clock_without_new_determination(): void
    {
        $document = $this->document(['issued_at' => '2026-12-31', 'movement_at' => '2026-12-31']);
        $this->item($document);
        $send = new SendNfeAction($this->actor->id);
        $this->assertFalse($send->execute($document));
        $this->assertStringContainsString('Rascunho anterior a 2027', $send->getMessage());
        $this->assertSame('2026-12-31', $document->fresh()->issued_at->toDateString());
        $this->assertDatabaseCount('nfe_sequences', 0);
    }

    public function test_preview_number_is_preserved_in_payload_without_persisting_or_recalculating_the_note(): void
    {
        $document = $this->document();
        $this->item($document);
        $this->calculate($document);
        $snapshot = $document->items()->sole()->fiscal_snapshot;
        $document->document_number = '999';
        $document->document_series = '7';
        $payload = $this->build($document);
        $this->assertSame(999, $payload['numero']);
        $this->assertSame('7', $payload['serie']);
        $this->assertNull($document->fresh()->document_number);
        $this->assertSame($snapshot, $document->items()->sole()->fiscal_snapshot);
    }

    public function test_recipient_context_uses_the_address_of_the_document_company(): void
    {
        $own = CompanyPartner::where('company_id', $this->company->id)->where('partner_id', $this->customer->id)->sole();
        $address = $own->addresses()->sole();
        $other = Company::create(['name' => 'Outra', 'address' => ['state' => 'SC'], 'created_by' => $this->actor->id]);
        $foreign = CompanyPartner::create(['company_id' => $other->id, 'partner_id' => $this->customer->id, 'type' => ['customer'], 'is_active' => true]);
        $address->update(['company_partner_id' => $foreign->id, 'state' => 'SC']);
        $address->replicate()->fill(['company_partner_id' => $own->id, 'state' => 'SP'])->save();
        $document = $this->document();
        $item = $this->item($document);
        $this->calculate($document);
        $payload = $this->build($document);
        $this->assertSame('5102', $payload['itens'][0]['cfop']);
        $this->assertSame('SP', $payload['destinatario']['endereco']['uf']);
        $this->assertSame('SP', $item->fresh()->fiscal_snapshot['metadata']['rtc']['context']['recipient_uf']);
    }

    public function test_mixed_regime_and_missing_transition_policy_are_explicit_contract_pending_cases(): void
    {
        $document = $this->document();
        $this->item($document);
        $this->period->update(['ibs_cbs_regime' => 'ibs_regular_cbs_das']);
        $policy = $this->rule->rtc_base_policy;
        $policy['regular'] = [];
        $this->rule->update(['rtc_base_policy' => $policy]);
        $this->rate->update(['ibs_rate' => null, 'ibs_state_rate' => '0.1000', 'ibs_city_rate' => '0']);
        // The mixed calculation is still supported internally; its provider representation is not invented.
        $this->calculate($document);
        $send = new SendNfeAction($this->actor->id);
        $this->assertFalse($send->execute($document));
        $this->assertStringContainsString('Regime misto', $send->getMessage());
        $this->assertDatabaseCount('nfe_sequences', 0);
    }

    public function test_authorized_memory_never_changes_after_configuration_updates(): void
    {
        $document = $this->document();
        $item = $this->item($document);
        $this->calculate($document);
        $before = $item->fresh()->fiscal_snapshot;
        $document->update(['authorized_at' => now(), 'nfe_status' => 'authorized']);
        $this->rate->update(['cbs_rate' => '2']);
        $this->assertFalse((new SendNfeAction($this->actor->id))->execute($document));
        $builder = new BuildNfePayloadAction;
        $this->assertNull($builder->execute($document));
        $this->assertSame($before, $item->fresh()->fiscal_snapshot);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_verified_sn_payload_reaches_existing_sdk_and_acceptance_is_not_authorization(): void
    {
        $document = $this->document();
        $this->item($document);
        $this->calculate($document);
        $config = Mockery::mock(NfeConfigService::class);
        $config->shouldReceive('resolveSerie')->andReturn('1');
        $config->shouldReceive('resolveAmbiente')->andReturn(2);
        $config->shouldReceive('resolveToken')->andReturn('fake-token');
        $config->shouldReceive('buildSdkParams')->andReturn(['token' => 'fake-token', 'ambiente' => 2, 'options' => []]);
        $this->app->instance(NfeConfigService::class, $config);
        $sdk = Mockery::mock('overload:CloudDfe\\SdkPHP\\Nfe');
        $sdk->shouldReceive('cria')->once()->withArgs(function (array $payload): bool {
            return $payload['totais']['valor_total_rtc'] === '145.00'
                && $payload['itens'][0]['imposto']['ibs_cbs']['simples_nacional']['valor_cbs'] === '1.45'
                && ! isset($payload['itens'][0]['imposto']['pis']);
        })->andReturn((object) ['sucesso' => true, 'codigo' => 5023, 'chave' => str_repeat('1', 44)]);
        $send = new SendNfeAction($this->actor->id);
        $this->assertTrue($send->execute($document), (string) $send->getMessage());
        $this->assertSame('in_processing', $document->fresh()->nfe_status->value);
        $this->assertNull($document->fresh()->authorized_at);
        $this->assertDatabaseCount('account_receivables', 0);
    }
}
