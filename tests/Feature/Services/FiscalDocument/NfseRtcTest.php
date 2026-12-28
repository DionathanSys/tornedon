<?php

namespace Tests\Feature\Services\FiscalDocument;

use App\Enum\ServiceOrder\Priority;
use App\Enum\ServiceOrder\State;
use App\Enum\ServiceOrder\Type;
use App\Enum\Tax\TaxRegime;
use App\Filament\Clusters\Settings\Resources\FiscalRules\Pages\CreateFiscalRule;
use App\Models\Address;
use App\Models\Company;
use App\Models\CompanyPartner;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Models\FiscalEffectiveRate;
use App\Models\FiscalRegimePeriod;
use App\Models\FiscalRevenueCategory;
use App\Models\FiscalRule;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Services\Fiscal\Actions\PersistFiscalSnapshotAction;
use App\Services\Fiscal\Actions\ResolveFiscalContextAction;
use App\Services\Fiscal\NfseRtcResultComparison;
use App\Services\FiscalDocument\Actions\BuildNfseNacionalPayloadAction;
use App\Services\FiscalDocument\Actions\SendNfseAction;
use App\Services\FiscalDocument\FiscalEmissionPreflightService;
use App\Services\Invoice\InvoiceDiscountService;
use App\Services\Invoice\InvoiceService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NfseRtcTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Company $company;

    private Partner $customer;

    private FiscalRegimePeriod $period;

    private FiscalEffectiveRate $rate;

    private FiscalRule $rule;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-01-20 10:00:00'));
        Bus::fake();
        $this->actor = User::factory()->create();
        $this->company = Company::create(['name' => 'RTC NFS-e', 'document_number' => '12345678000199',
            'address' => ['state' => 'SP', 'city_code' => '3550308'], 'created_by' => $this->actor->id]);
        $this->actor->companies()->attach($this->company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->actor);
        $profile = $this->company->fiscalProfile()->create(['tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'is_active' => true,
            'iss_rate_default' => 5, 'iss_withheld_default' => false, 'default_service_city_code' => '3550308', 'allow_unconditional_discount_nfse' => true]);
        $this->period = FiscalRegimePeriod::create(['company_id' => $this->company->id, 'fiscal_profile_id' => $profile->id,
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'ibs_cbs_regime' => 'simples_das', 'valid_from' => '2027-01-01']);
        $category = FiscalRevenueCategory::make(['code' => 'S', 'name' => 'Serviços', 'item_type' => 'service', 'activity_type' => 'Manutenção',
            'simples_activity_code' => '07', 'is_active' => true]);
        $category->forceFill(['company_id' => $this->company->id])->save();
        $profile->update(['default_service_category_id' => $category->id]);
        $this->rate = FiscalEffectiveRate::create(['company_id' => $this->company->id, 'fiscal_revenue_category_id' => $category->id,
            'fiscal_regime_period_id' => $this->period->id, 'valid_from' => '2027-01-01', 'valid_until' => '2027-01-31',
            'ibs_rate' => '0.1000', 'cbs_rate' => '1.0000']);
        $this->rule = FiscalRule::create(['company_id' => $this->company->id, 'fiscal_profile_id' => $profile->id, 'document_type' => 'nfse',
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'cst_ibs_cbs' => '000', 'classificacao_tributaria_ibs_cbs' => '000001',
            'ibs_cbs_source' => 'category', 'nfse_operation_code' => '000001', 'nfse_personal_use' => false,
            'valid_from' => '2027-01-01', 'is_active' => true, 'rtc_base_policy' => ['basis' => 'Parâmetros fictícios conferidos para teste',
                'contributions' => 'omit_2027', 'nfse' => ['bases' => 'nt009_2027', 'adjustments' => 'none', 'travel' => 'service', 'authority' => 'provider']]]);
        $this->service = Service::create(['company_id' => $this->company->id, 'created_by' => $this->actor->id, 'service_code' => 'S1',
            'name' => 'Manutenção', 'price' => 100, 'tax_rate' => 5, 'iss_exigibility' => '1', 'municipal_tax_code' => '14.01',
            'nbs_code' => '123456789', 'cnae_code' => '6201500', 'is_active' => true]);
        $this->customer = Partner::create(['name' => 'Cliente', 'document_type' => 'CPF', 'document_number' => '12345678909', 'created_by' => $this->actor->id]);
        $pivot = CompanyPartner::create(['company_id' => $this->company->id, 'partner_id' => $this->customer->id, 'type' => ['customer'], 'is_active' => true]);
        Address::create(['company_partner_id' => $pivot->id, 'street' => 'Rua teste', 'number' => '1', 'neighborhood' => 'Centro',
            'city' => 'São Paulo', 'state' => 'SP', 'city_code' => '3550308', 'postal_code' => '01001000', 'created_by' => $this->actor->id]);
    }

    private function regular(): void
    {
        $this->company->fiscalProfile()->update(['tax_regime' => TaxRegime::LUCRO_PRESUMIDO]);
        $this->period->update(['tax_regime' => TaxRegime::LUCRO_PRESUMIDO, 'ibs_cbs_regime' => 'regular']);
        $this->rate->update(['ibs_rate' => null, 'ibs_state_rate' => '0.0500', 'ibs_city_rate' => '0.0500']);
        $this->rule->update(['tax_regime' => TaxRegime::LUCRO_PRESUMIDO, 'ibs_cbs_source' => 'regular']);
    }

    private function document(array $extra = []): FiscalDocument
    {
        return FiscalDocument::create($extra + ['company_id' => $this->company->id, 'customer_id' => $this->customer->id,
            'document_type' => 'nfse', 'nfse_model' => 'nacional', 'status' => 'pending', 'nfse_status' => 'pending', 'operation_type' => '1',
            'issued_at' => '2027-01-20', 'movement_at' => '2027-01-20', 'service_provided_at' => '2027-01-10', 'competence_at' => '2027-01-10',
            'rps_number' => '1', 'rps_series' => '1', 'created_by' => $this->actor->id]);
    }

    private function item(FiscalDocument $document, array $extra = []): FiscalDocumentItem
    {
        return $document->items()->create($extra + ['service_id' => $this->service->id, 'item_number' => 1, 'description' => 'Manutenção',
            'unit_of_measure' => 'UN', 'quantity' => 1, 'unit_price' => 100, 'total_price' => 100, 'discount_amount' => 10,
            'municipal_tax_code' => '14.01', 'nbs_code' => '123456789', 'cnae_code' => '6201500', 'created_by' => $this->actor->id]);
    }

    private function calculate(FiscalDocument $document): array
    {
        $action = app(ResolveFiscalContextAction::class);
        $decisions = $action->execute($document, $document->items()->get()->all());
        $this->assertFalse($action->hasError(), (string) $action->getMessage());
        $persist = app(PersistFiscalSnapshotAction::class);
        $this->assertTrue($persist->execute($document, $decisions), (string) $persist->getMessage());
        $document->refresh();

        return $document->items()->sole()->fiscal_snapshot['metadata']['rtc_nfse'];
    }

    public function test_sn_calculates_manual_expectations_but_does_not_invent_provider_fields(): void
    {
        $document = $this->document();
        $this->item($document);
        $memory = $this->calculate($document);
        $this->assertSame('90.00', $memory['base_calculation']['bases']['sn']['amount']);
        $this->assertSame('4.50', $memory['taxes']['iss']['amount']);
        $this->assertSame('0.09', $memory['taxes']['ibs']['amount']);
        $this->assertSame('0.90', $memory['taxes']['cbs']['amount']);
        $this->assertFalse($memory['signature']['personal_use']);
        $send = new SendNfseAction($this->actor->id);
        $this->assertFalse($send->execute($document));
        $this->assertStringContainsString('regApIBSCBSSN/cAtvSN/gTribSN', $send->getMessage());
        $this->assertDatabaseCount('nfse_sequences', 0);
    }

    public function test_regular_dps_contains_only_verified_inputs_and_uses_competence_not_movement(): void
    {
        $this->regular();
        $this->service->update(['iss_withheld' => true]);
        $document = $this->document();
        $this->item($document);
        $memory = $this->calculate($document);
        $this->assertSame('85.50', $memory['base_calculation']['bases']['regular']['amount']);
        $this->assertSame('0.86', $memory['taxes']['cbs']['amount']);
        $builder = new BuildNfseNacionalPayloadAction;
        $payload = $builder->build($document);
        $this->assertNotNull($payload, (string) $builder->getMessage());
        $this->assertSame(['consumidor_final' => '0', 'codigo_fornecimento' => '000001', 'situacao_tributaria' => '000',
            'classificacao_tributaria' => '000001'], $payload['servico']['ibs_cbs']);
        $this->assertSame('2', $payload['servico']['tributos_municipais']['responsavel_retencao']);
        $this->assertArrayNotHasKey('valor_base_calculo_iss', $payload['servico']['tributos_municipais']);
        $this->assertArrayNotHasKey('tributos_nacionais', $payload['servico']);
        $this->assertStringStartsWith('2027-01-10', $payload['data_competencia']);
        $this->assertStringStartsWith('2027-01-20', $payload['data_emissao']);
        $preflight = app(FiscalEmissionPreflightService::class);
        $this->assertNotNull($preflight->validateForQueue($document), $preflight->getMessage().' '.json_encode($preflight->getErrors()));
    }

    public static function invoiceModes(): array
    {
        return [['simples_das', true], ['ibs_regular_cbs_das', true], ['regular', true], ['simples_das', false]];
    }

    #[DataProvider('invoiceModes')]
    public function test_invoice_includes_travel_once_and_keeps_combined_discounts(string $regime, bool $grossRepresentation): void
    {
        $this->period->update(['ibs_cbs_regime' => $regime]);
        if ($regime !== 'simples_das') {
            $this->rate->update(['ibs_rate' => null, 'ibs_state_rate' => '0.0500', 'ibs_city_rate' => '0.0500']);
        }
        if ($regime === 'regular') {
            $this->rule->update(['ibs_cbs_source' => 'regular']);
        }
        $this->company->fiscalProfile()->update(['allow_unconditional_discount_nfse' => $grossRepresentation]);
        $invoice = Invoice::create(['company_id' => $this->company->id, 'customer_id' => $this->customer->id, 'invoice_number' => 'F1',
            'invoice_date' => '2027-01-20', 'status' => 'pending', 'pending' => true, 'confirmed' => false, 'canceled' => false, 'created_by' => $this->actor->id]);
        foreach ([1, 2] as $number) {
            $order = ServiceOrder::create(['company_id' => $this->company->id, 'customer_id' => $this->customer->id, 'invoice_id' => $invoice->id,
                'number' => 'OS-'.$number, 'order_date' => '2027-01-01', 'status' => State::CLOSED,
                'priority' => Priority::NORMAL, 'type' => Type::MAINTENANCE,
                'service_provided_at' => '2027-01-10', 'competence_at' => '2027-01-10', 'travel_value' => $number === 1 ? '12.34' : '7.66', 'created_by' => $this->actor->id]);
            $order->items()->create(['service_id' => $this->service->id, 'quantity' => $number, 'unit_price' => 100,
                'discount_amount' => $number === 1 ? 15 : 20, 'created_by' => $this->actor->id]);
        }
        $discounts = app(InvoiceDiscountService::class);
        $weights = array_map(fn ($row) => $row['base'], $discounts->rows($invoice));
        $shares = array_map(fn ($value) => $value / 1000000, $discounts->allocate(100000000, $weights));
        $discounts->apply($invoice, 30, $shares, 'Teste', $this->actor->id);
        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($invoice->fresh(), ['document_type' => 'nfse', 'nfse_model' => 'nacional', 'issued_at' => '2027-01-20'], $this->actor->id, false);
        $this->assertNotNull($document, (string) $service->getMessage());
        $item = $document->items()->sole();
        $memory = $item->fiscal_snapshot['metadata']['rtc_nfse'];
        $this->assertSame('320.00', $memory['composition']['gross']);
        $this->assertSame('65.00', $memory['composition']['discount']);
        $this->assertSame('20.00', $memory['composition']['travel']);
        $this->assertSame('255.00', $memory['composition']['net']);
        $this->assertSame('12.75', $memory['taxes']['iss']['amount']);
        $this->assertSame($regime === 'regular' ? '2.42' : '2.55', $memory['taxes']['cbs']['amount']);
        $this->assertCount(2, $item->fiscal_snapshot['service_order_ids']);
        $this->assertSame(255.0, (float) $invoice->fresh()->total_amount);
        $this->assertSame($grossRepresentation ? 320.0 : 255.0, (float) $item->total_price);
        $this->assertSame($grossRepresentation ? 65.0 : 0.0, (float) $item->discount_amount);
    }

    public static function changedData(): array
    {
        return array_map(fn ($case) => [$case], ['rate', 'rule', 'date', 'value', 'issuer', 'iss', 'city']);
    }

    #[DataProvider('changedData')]
    public function test_stale_notes_are_blocked_before_rps_numbering(string $case): void
    {
        $this->regular();
        $document = $this->document();
        $item = $this->item($document);
        $this->calculate($document);
        match ($case) {
            'rate' => $this->rate->update(['cbs_rate' => '2']),
            'rule' => $this->rule->update(['nfse_operation_code' => '000002']),
            'date' => $document->update(['service_provided_at' => '2027-02-01', 'competence_at' => '2027-02-01']),
            'value' => $item->update(['discount_amount' => 20]),
            'issuer' => $document->update(['company_id' => Company::create(['name' => 'Outra', 'address' => [], 'created_by' => $this->actor->id])->id]),
            'iss' => $item->update(['iss_rate' => 9]),
            'city' => $this->company->fiscalProfile()->update(['default_service_city_code' => '3509502']),
        };
        $send = new SendNfseAction($this->actor->id);
        $this->assertFalse($send->execute($document));
        $this->assertNotEmpty($send->getErrors());
        $this->assertDatabaseCount('nfse_sequences', 0);
        $this->assertDatabaseCount('account_receivables', 0);
    }

    public function test_xml_comparison_never_updates_manual_rates_or_authorized_memory(): void
    {
        $document = $this->document();
        $item = $this->item($document);
        $memory = $this->calculate($document);
        $document->update(['authorized_at' => now(), 'nfse_status' => 'authorized']);
        $xml = $this->comparisonXml();
        $comparison = app(NfseRtcResultComparison::class);
        $comparison->record($document, base64_encode($xml));
        $this->assertSame('matched', $document->fresh()->logs['rtc_nfse_comparison']['status']);
        $comparison->record($document, str_replace('<vCBSSN>0.90', '<vCBSSN>9.00', $xml));
        $this->assertSame('different', $document->fresh()->logs['rtc_nfse_comparison']['status']);
        $comparison->record($document, null);
        $this->assertSame('pending', $document->fresh()->logs['rtc_nfse_comparison']['status']);
        $this->assertSame($memory, $item->fresh()->fiscal_snapshot['metadata']['rtc_nfse']);
        $this->assertSame('1.0000', $this->rate->fresh()->cbs_rate);
        $this->assertSame('authorized', $document->fresh()->nfse_status->value);
    }

    /** Synthetic parser fixture, not a signed or homologated fiscal document. */
    private function comparisonXml(): string
    {
        return '<NFSe><infNFSe><DPS><infDPS><serie>1</serie><nDPS>1</nDPS><prest><CNPJ>12345678000199</CNPJ></prest></infDPS></DPS><valores><vBC>90.00</vBC><vISSQN>4.50</vISSQN></valores><IBSCBS><valores><vReceitaBrutaSN>90.00</vReceitaBrutaSN></valores><totCIBS><gTribSN><pIBSSN>0.10</pIBSSN><vIBSSN>0.09</vIBSSN><pCBSSN>1.00</pCBSSN><vCBSSN>0.90</vCBSSN></gTribSN></totCIBS></IBSCBS></infNFSe></NFSe>';
    }

    public static function comparisonEvidenceCases(): array
    {
        return [
            'namespace and numeric padding' => ['namespace', 'matched'],
            'missing DPS number' => ['missing_number', 'pending'],
            'another DPS of the same issuer' => ['another_number', 'different'],
            'another series' => ['another_series', 'different'],
            'unknown local RPS' => ['unknown_rps', 'pending'],
            'another issuer' => ['another_issuer', 'pending'],
            'multiple notes' => ['multiple_notes', 'pending'],
            'ambiguous DPS number' => ['duplicate_number', 'pending'],
            'missing amount is not zero' => ['missing_amount', 'pending'],
            'money exceeds XML precision' => ['invalid_precision', 'pending'],
            'invalid base64' => ['invalid_base64', 'pending'],
            'DOCTYPE is not comparison evidence' => ['doctype', 'pending'],
        ];
    }

    #[DataProvider('comparisonEvidenceCases')]
    public function test_xml_comparison_requires_unambiguous_document_identity_and_valid_decimal_fields(string $case, string $status): void
    {
        $document = $this->document();
        $item = $this->item($document);
        $memory = $this->calculate($document);
        $document->update(['authorized_at' => now(), 'nfse_status' => 'authorized', 'logs' => ['existing' => 'preserved']]);
        if ($case === 'unknown_rps') {
            $document->update(['rps_number' => null]);
        }
        $xml = $this->comparisonXml();
        $xml = match ($case) {
            'namespace' => str_replace(['<NFSe>', '<nDPS>1</nDPS>', '<serie>1</serie>'],
                ['<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse">', '<nDPS>0001</nDPS>', '<serie>00001</serie>'], $xml),
            'missing_number' => str_replace('<nDPS>1</nDPS>', '', $xml),
            'another_number' => str_replace('<nDPS>1</nDPS>', '<nDPS>2</nDPS>', $xml),
            'another_series' => str_replace('<serie>1</serie>', '<serie>2</serie>', $xml),
            'another_issuer' => str_replace('12345678000199', '12345678000299', $xml),
            'multiple_notes' => '<batch>'.$xml.$xml.'</batch>',
            'duplicate_number' => str_replace('<nDPS>1</nDPS>', '<nDPS>1</nDPS><nDPS>2</nDPS>', $xml),
            'missing_amount' => str_replace('<vIBSSN>0.09</vIBSSN>', '', $xml),
            'invalid_precision' => str_replace('<vISSQN>4.50</vISSQN>', '<vISSQN>4.509</vISSQN>', $xml),
            'invalid_base64' => '@not-base64@',
            'doctype' => '<!DOCTYPE NFSe [<!ENTITY amount "4.50">]>'.$xml,
            default => $xml,
        };
        app(NfseRtcResultComparison::class)->record($document, $xml);
        $report = $document->fresh()->logs['rtc_nfse_comparison'];
        $this->assertSame($status, $report['status']);
        $this->assertSame(2, $report['comparison_version']);
        $this->assertSame('local_expectations_only', $report['scope']);
        $this->assertSame('preserved', $document->fresh()->logs['existing']);
        $this->assertSame($memory, $item->fresh()->fiscal_snapshot['metadata']['rtc_nfse']);
        $this->assertSame('authorized', $document->fresh()->nfse_status->value);
        $this->assertSame('1.0000', $this->rate->fresh()->cbs_rate);
        $this->assertDatabaseCount('nfse_sequences', 0);
        $this->assertDatabaseCount('account_receivables', 0);
    }

    public function test_matching_regular_bases_and_iss_do_not_certify_unverified_provider_totals(): void
    {
        $this->regular();
        $document = $this->document();
        $item = $this->item($document);
        $memory = $this->calculate($document);
        $document->update(['authorized_at' => now(), 'nfse_status' => 'authorized']);
        $xml = str_replace('<vReceitaBrutaSN>90.00</vReceitaBrutaSN>', '<vBC>85.50</vBC>', $this->comparisonXml());
        app(NfseRtcResultComparison::class)->record($document, $xml);
        $report = $document->fresh()->logs['rtc_nfse_comparison'];
        $this->assertSame('pending', $report['status']);
        $this->assertSame('matched', $report['fields']['IBSCBS/valores/vBC']['status']);
        $this->assertSame('matched', $report['fields']['valores/vISSQN']['status']);
        $this->assertStringContainsString('totais regulares exigem confronto completo', $report['message']);
        $this->assertSame($memory, $item->fresh()->fiscal_snapshot['metadata']['rtc_nfse']);
    }

    public function test_nfse_rule_screen_saves_service_defaults_without_fabricating_cfop_or_product_criteria(): void
    {
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
        Livewire::test(CreateFiscalRule::class)->fillForm([
            'document_type' => 'nfse', 'fiscal_profile_id' => $this->rule->fiscal_profile_id, 'tax_regime' => TaxRegime::SIMPLES_NACIONAL->value,
            'rtc' => true, 'cst_ibs_cbs' => '000', 'classificacao_tributaria_ibs_cbs' => '000001', 'ibs_cbs_source' => 'category',
            'service_id' => $this->service->id, 'nfse_operation_code' => '000002', 'nfse_personal_use' => '0',
            'valid_from' => '2027-01-01', 'is_active' => true, 'priority' => 5, 'rtc_base_policy' => $this->rule->rtc_base_policy,
        ])->call('create')->assertHasNoFormErrors();
        $rule = FiscalRule::latest('id')->first();
        $this->assertSame('nfse', $rule->document_type);
        $this->assertSame($this->service->id, $rule->service_id);
        $this->assertNull($rule->cfop);
        $this->assertNull($rule->operation_nature);
        $this->assertNull($rule->is_interestadual);
        $this->assertFalse($rule->nfse_personal_use);
    }

    public static function pendingParameters(): array
    {
        return array_map(fn ($case) => [$case], ['dates', 'rule', 'activity', 'expired', 'policy', 'incoming']);
    }

    #[DataProvider('pendingParameters')]
    public function test_missing_or_invalid_service_parameters_are_pending_without_zero_fallback(string $case): void
    {
        $document = $this->document();
        $item = $this->item($document);
        match ($case) {
            'dates' => $document->update(['service_provided_at' => null]),
            'rule' => $this->rule->update(['is_active' => false]),
            'activity' => $this->rate->category->update(['simples_activity_code' => '01']),
            'expired' => $document->update(['issued_at' => '2027-02-10', 'service_provided_at' => '2027-02-01', 'competence_at' => '2027-02-01']),
            'policy' => $this->rule->update(['rtc_base_policy' => null]),
            'incoming' => $document->update(['operation_type' => '0']),
        };
        $resolve = app(ResolveFiscalContextAction::class);
        $this->assertSame([], $resolve->execute($document, [$item]));
        $this->assertTrue($resolve->hasError());
        $this->assertNotEmpty($resolve->getErrors());
        $this->assertNull($item->fresh()->tax_data);
        $this->assertDatabaseCount('nfse_sequences', 0);
    }
}
