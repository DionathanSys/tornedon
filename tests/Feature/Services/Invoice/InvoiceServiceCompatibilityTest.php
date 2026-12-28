<?php

namespace Tests\Feature\Services\Invoice;

use App\Enum\Payment\Condition;
use App\Enum\Payment\Method;
use App\Enum\ServiceOrder\Priority;
use App\Enum\ServiceOrder\State;
use App\Enum\ServiceOrder\Type;
use App\Enum\Tax\TaxRegime;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\FiscalEffectiveRate;
use App\Models\FiscalProfile;
use App\Models\FiscalRegimePeriod;
use App\Models\FiscalRevenueCategory;
use App\Models\FiscalRule;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderItem;
use App\Models\User;
use App\Services\FiscalDocument\Actions\SendNfeAction;
use App\Services\FiscalDocument\Actions\SendNfseAction;
use App\Services\FiscalDocument\FiscalEmissionPreflightService;
use App\Services\Invoice\Actions\ConfirmInvoiceAction;
use App\Services\Invoice\InvoiceService;
use App\Services\Invoice\InvoiceServiceCompatibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceServiceCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Company $company;

    private FiscalProfile $profile;

    private Invoice $invoice;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->actor = User::factory()->create();
        $this->company = Company::create(['name' => 'Empresa', 'address' => ['state' => 'SP', 'city_code' => '3550308'], 'created_by' => $this->actor->id]);
        $this->actor->companies()->attach($this->company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->actor);
        $this->profile = $this->company->fiscalProfile()->create(['tax_regime' => TaxRegime::LUCRO_PRESUMIDO,
            'iss_rate_default' => 5, 'iss_withheld_default' => false, 'is_active' => true,
            'default_municipal_tax_code' => '14.01', 'default_nbs_code' => '123456789',
            'default_service_city_code' => '3550308', 'allow_unconditional_discount_nfse' => true]);
        $customer = Partner::create(['name' => 'Cliente', 'document_type' => 'CPF', 'document_number' => '12345678909', 'created_by' => $this->actor->id]);
        $customer->companies()->attach($this->company, ['is_active' => true, 'type' => '["customer"]']);
        $this->invoice = Invoice::create(['company_id' => $this->company->id, 'customer_id' => $customer->id,
            'invoice_number' => 'F-01', 'invoice_date' => '2026-12-27', 'status' => 'pending', 'pending' => true,
            'confirmed' => false, 'canceled' => false, 'financial_policy' => 'fiscal_only', 'created_by' => $this->actor->id]);
    }

    private function service(array $extra = []): Service
    {
        $this->sequence++;

        return Service::create($extra + ['company_id' => $this->company->id, 'created_by' => $this->actor->id,
            'service_code' => 'S-'.$this->sequence, 'name' => 'Serviço '.$this->sequence, 'price' => 100, 'tax_rate' => 5,
            'nbs_code' => '123456789', 'municipal_tax_code' => '14.01', 'cnae_code' => '6201500',
            'iss_exigibility' => '1', 'is_active' => true]);
    }

    private function order(Service $service, ?ServiceOrder $order = null, array $extra = []): ServiceOrder
    {
        $order ??= ServiceOrder::create($extra + ['number' => 'OS-'.$service->service_code, 'company_id' => $this->company->id,
            'customer_id' => $this->invoice->customer_id, 'invoice_id' => $this->invoice->id, 'order_date' => '2026-12-27',
            'status' => State::CLOSED, 'priority' => Priority::NORMAL, 'type' => Type::MAINTENANCE, 'created_by' => $this->actor->id,
            'service_provided_at' => $this->invoice->invoice_date->year >= 2027 ? $this->invoice->invoice_date : null,
            'competence_at' => $this->invoice->invoice_date->year >= 2027 ? $this->invoice->invoice_date : null]);
        $order->items()->create(['service_id' => $service->id, 'quantity' => 1, 'unit_price' => 100, 'discount_amount' => 10, 'created_by' => $this->actor->id]);

        return $order;
    }

    private function payment(): array
    {
        return ['payment_method' => Method::PIX->value, 'payment_condition' => Condition::CASH->value];
    }

    private function generate(?Service $selected = null): ?FiscalDocument
    {
        return app(InvoiceService::class)->createFiscalDocument($this->invoice->fresh(), [
            'document_type' => 'nfse', 'nfse_model' => 'nacional', 'issued_at' => $this->invoice->invoice_date->toDateString(),
            'nfse_service_id' => $selected?->id,
        ], $this->actor->id, false);
    }

    public function test_missing_service_lc_is_not_filled_from_profile_when_generating_nfse(): void
    {
        $this->profile->update(['default_service_code' => '140101', 'service_cnae_code' => '6201500']);
        $this->order($this->service(['municipal_tax_code' => null, 'cnae_code' => null]));

        $service = app(InvoiceService::class);
        $document = $service->createFiscalDocument($this->invoice->fresh(), [
            'document_type' => 'nfse', 'nfse_model' => 'nacional', 'issued_at' => '2026-12-27',
        ], $this->actor->id, false);

        $this->assertNotNull($document, (string) $service->getMessage());
        $item = $document->items()->sole();
        $this->assertNull($item->municipal_tax_code);
        $this->assertNull($item->cnae_code);
    }

    public function test_rtc_compatibility_ignores_legacy_national_cst_changes(): void
    {
        $this->rtc();
        $this->order($this->rtcService());
        $this->profile->update(['nfse_nacional_cst_default' => '06']);
        $resolver = app(InvoiceServiceCompatibilityService::class);
        $before = $resolver->ensureCompatible($this->invoice->fresh(), '2027-01-10', 'nacional');

        $this->profile->update(['nfse_nacional_cst_default' => '01']);
        $after = $resolver->ensureCompatible($this->invoice->fresh(), '2027-01-10', 'nacional');

        $this->assertArrayNotHasKey('national_cst', $before['signature']);
        $this->assertSame('000', $before['signature']['cst']);
        $this->assertSame($before, $after);
    }

    public function test_legacy_compatibility_still_uses_national_cst(): void
    {
        $this->order($this->service());
        $this->profile->update(['nfse_nacional_cst_default' => '06']);

        $compatibility = app(InvoiceServiceCompatibilityService::class)
            ->ensureCompatible($this->invoice->fresh(), '2026-12-27', 'nacional');

        $this->assertSame('06', $compatibility['signature']['national_cst']);
    }

    private function rtc(): FiscalEffectiveRate
    {
        $this->invoice->update(['invoice_date' => '2027-01-10']);
        $this->profile->update(['tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'nfse_nacional_regime_apuracao' => '1']);
        $category = new FiscalRevenueCategory(['code' => 'S', 'name' => 'Serviços', 'item_type' => 'service', 'activity_type' => 'Manutenção',
            'activity_scope' => 'service', 'simples_activity_code' => '07', 'is_active' => true]);
        $category->forceFill(['company_id' => $this->company->id])->save();
        $this->profile->update(['default_service_category_id' => $category->id]);
        $period = FiscalRegimePeriod::create(['company_id' => $this->company->id, 'fiscal_profile_id' => $this->profile->id,
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'ibs_cbs_regime' => 'simples_das', 'valid_from' => '2027-01-01']);
        FiscalRule::create(['document_type' => 'nfse', 'company_id' => $this->company->id, 'fiscal_profile_id' => $this->profile->id,
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'cst_ibs_cbs' => '000', 'classificacao_tributaria_ibs_cbs' => '000001',
            'ibs_cbs_source' => 'category', 'valid_from' => '2027-01-01', 'is_active' => true,
            'rtc_base_policy' => ['basis' => 'Teste fictício', 'contributions' => 'omit_2027',
                'nfse' => ['adjustments' => 'none', 'bases' => 'nt009_2027', 'travel' => 'service', 'authority' => 'provider']]]);

        return FiscalEffectiveRate::create(['company_id' => $this->company->id, 'fiscal_revenue_category_id' => $category->id,
            'fiscal_regime_period_id' => $period->id, 'valid_from' => '2027-01-01', 'valid_until' => '2027-01-31',
            'ibs_rate' => '0.0000', 'cbs_rate' => '1.0000']);
    }

    private function rtcService(array $extra = []): Service
    {
        return $this->service($extra + ['ibs_cbs_classification_code' => '000001', 'ibs_cbs_operation_code' => '000001', 'ibs_cbs_personal_use' => false]);
    }

    public static function emissionModes(): array
    {
        return ['sem emissão' => [false], 'com emissão' => [true]];
    }

    #[DataProvider('emissionModes')]
    public function test_three_orders_block_confirmation_before_any_effect_when_the_last_is_incompatible(bool $emit): void
    {
        $this->order($this->service());
        $this->order($this->service());
        $bad = $this->order($this->service(['iss_withheld' => true]));
        $before = $this->invoice->fresh()->getRawOriginal();
        $items = ServiceOrderItem::all()->map->getRawOriginal()->all();
        $action = new ConfirmInvoiceAction($this->invoice, $this->actor->id);
        $this->assertNull($action->execute($this->payment() + ['auto_pix_charge_issuance' => true, 'financial_account_id' => 999], $emit));
        $this->assertTrue($action->hasError());
        $this->assertStringContainsString($bad->number, $action->getMessage());
        $this->assertStringContainsString('retenção ISS', $action->getMessage());
        $this->assertStringContainsString('faturas distintas', $action->getMessage());
        $this->assertSame($before, $this->invoice->fresh()->getRawOriginal());
        $this->assertSame($items, ServiceOrderItem::all()->map->getRawOriginal()->all());
        foreach (['fiscal_documents', 'account_receivables', 'account_receivable_installments', 'cash_movements', 'pix_charges', 'invoice_confirmations'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame(3, $this->invoice->serviceOrders()->count());
        Bus::assertNothingDispatched();
    }

    public function test_internal_conflict_in_a_non_reference_order_points_to_the_source_order(): void
    {
        $this->order($this->service());
        $order = $this->order($this->service());
        $this->order($this->service(['tax_rate' => 3]), $order);
        try {
            app(InvoiceServiceCompatibilityService::class)->ensureCompatible($this->invoice);
            $this->fail('Itens incompatíveis na mesma OS não podem ser consolidados.');
        } catch (ValidationException $exception) {
            $message = implode(' ', $exception->validator->errors()->all());
            $this->assertStringContainsString($order->number, $message);
            $this->assertStringContainsString('alíquota ISS', $message);
            $this->assertStringContainsString('Corrija os itens na OS', $message);
        }
    }

    public function test_distinct_compatible_services_can_confirm_without_emission_preserving_prices_and_discounts(): void
    {
        $this->order($this->service());
        $this->order($this->service(['municipal_tax_code' => '1401']));
        $before = $this->invoice->fresh()->total_amount;
        $action = new ConfirmInvoiceAction($this->invoice, $this->actor->id);
        $this->assertNotNull($action->execute($this->payment(), false), (string) $action->getMessage());
        $this->assertTrue($this->invoice->fresh()->confirmed);
        $this->assertSame($before, $this->invoice->fresh()->total_amount);
        $this->assertSame(180.0, (float) $before);
        $this->assertDatabaseCount('fiscal_documents', 0);
        $this->assertDatabaseCount('account_receivables', 0);
    }

    public function test_representative_choice_does_not_bypass_compatibility_even_when_generating_only_nfe(): void
    {
        $good = $this->service();
        $this->order($good);
        $this->order($this->service(['municipal_tax_code' => '08.02']));
        foreach (['nfse', 'nfe'] as $type) {
            $service = app(InvoiceService::class);
            $document = $service->createFiscalDocument($this->invoice, ['document_type' => $type,
                'nfse_service_id' => $good->id, 'issued_at' => '2026-12-27'], $this->actor->id);
            $this->assertNull($document);
            $this->assertStringContainsString('código fiscal do serviço', $service->getMessage());
        }
        $this->assertFalse($this->invoice->fresh()->confirmed);
        $this->assertDatabaseCount('fiscal_documents', 0);
    }

    public function test_manual_municipalities_are_compared_without_parsing_location_text(): void
    {
        $this->order($this->service(), extra: ['service_city_code' => '3550308', 'location' => 'Local A']);
        $this->order($this->service(), extra: ['service_city_code' => '3509502', 'location' => 'Local A']);
        $this->assertNull($this->generate());
        // The domain guard must identify the fiscal municipality, despite equal free-text locations.
        $this->expectException(ValidationException::class);
        app(InvoiceServiceCompatibilityService::class)->ensureCompatible($this->invoice);
    }

    public function test_one_nfse_preserves_compatibility_memory_and_does_not_allow_another_active_note(): void
    {
        $first = $this->service(['iss_withheld' => true]);
        $second = $this->service(['iss_withheld' => true]);
        $this->order($first, extra: ['service_city_code' => '3509502']);
        $this->order($second, extra: ['service_city_code' => '3509502']);
        $document = $this->generate($second);
        $this->assertNotNull($document);
        $item = $document->items()->sole();
        $this->assertTrue($item->iss_withheld);
        $this->assertSame('3509502', $item->fiscal_snapshot['service_city_code']);
        $this->assertCount(2, $item->fiscal_snapshot['service_compatibility']['sources']);
        $this->assertCount(2, $item->fiscal_snapshot['service_order_ids']);
        $this->assertSame(200.0, (float) $item->total_price);
        $this->assertSame(20.0, (float) $item->discount_amount);
        app(InvoiceServiceCompatibilityService::class)->ensureForDocument($document);
        $this->assertNull($this->generate($second));
        $this->assertDatabaseCount('fiscal_documents', 1);
    }

    public static function rtcRegimes(): array
    {
        return [['simples_das'], ['regular'], ['ibs_regular_cbs_das']];
    }

    #[DataProvider('rtcRegimes')]
    public function test_rtc_compatibility_accepts_zero_rates_and_equal_parameters_from_different_categories_without_emission(string $regime): void
    {
        $rate = $this->rtc();
        FiscalRegimePeriod::findOrFail($rate->fiscal_regime_period_id)->update(['ibs_cbs_regime' => $regime]);
        if ($regime === 'regular') {
            FiscalRule::where('document_type', 'nfse')->firstOrFail()->update(['ibs_cbs_source' => 'regular']);
        }
        if ($regime !== 'simples_das') {
            $rate->update(['ibs_rate' => null, 'ibs_state_rate' => '0.0000', 'ibs_city_rate' => '0.0000']);
        }
        $first = $this->rtcService();
        $otherCategory = $rate->category->replicate();
        $otherCategory->code = 'S2';
        $otherCategory->save();
        $rate->replicate()->fill(['fiscal_revenue_category_id' => $otherCategory->id])->save();
        $second = $this->rtcService(['fiscal_revenue_category_id' => $otherCategory->id]);
        $this->order($first);
        $this->order($second);
        $memory = app(InvoiceServiceCompatibilityService::class)->ensureCompatible($this->invoice);
        $this->assertSame('0.0000', $memory['signature'][$regime === 'simples_das' ? 'ibs_rate' : 'ibs_state_rate']);
        $this->assertFalse($memory['signature']['personal_use']);
        $this->assertNotSame($memory['sources'][0]['origin']['category_id'], $memory['sources'][1]['origin']['category_id']);
        $action = new ConfirmInvoiceAction($this->invoice, $this->actor->id);
        $this->assertNotNull($action->execute($this->payment(), false), (string) $action->getMessage());
        $this->assertTrue($this->invoice->fresh()->confirmed);
        $this->assertDatabaseCount('fiscal_documents', 0);
        // Compatibility does not claim that the RTC provider contract is ready.
        $service = app(InvoiceService::class);
        $note = $service->createFiscalDocument($this->invoice->fresh(), ['document_type' => 'nfse', 'nfse_model' => 'nacional',
            'issued_at' => '2027-01-10', 'nfse_service_id' => $first->id], $this->actor->id, false);
        $this->assertNotNull($note, (string) $service->getMessage());
        $send = new SendNfseAction($this->actor->id);
        $this->assertFalse($send->execute($note));
        $this->assertStringContainsString('pendente de contrato', $send->getMessage());
        $this->assertDatabaseCount('fiscal_documents', 1);
    }

    public static function missingRtc(): array
    {
        return array_map(fn ($value) => [$value], ['regime', 'category', 'classification', 'operation', 'personal', 'iss', 'rate', 'expired', 'special', 'foreign']);
    }

    public static function rtcDifferences(): array
    {
        return ['cbs' => ['cbs', 'alíquota CBS'], 'activity' => ['activity', 'atividade SN'],
            'operation' => ['operation', 'cIndOp'], 'personal' => ['personal', 'uso pessoal']];
    }

    #[DataProvider('rtcDifferences')]
    public function test_manual_rtc_differences_are_compared_per_item(string $field, string $label): void
    {
        $rate = $this->rtc();
        $this->order($this->rtcService());
        $category = $rate->category->replicate();
        $category->code = 'S2';
        if ($field === 'activity') {
            $category->simples_activity_code = '14';
        }
        $category->save();
        $otherRate = $rate->replicate();
        $otherRate->fiscal_revenue_category_id = $category->id;
        if ($field === 'cbs') {
            $otherRate->cbs_rate = '0.0000';
        }
        $otherRate->save();
        $service = $this->rtcService(['fiscal_revenue_category_id' => $category->id,
            'ibs_cbs_operation_code' => $field === 'operation' ? '000002' : '000001',
            'ibs_cbs_personal_use' => $field === 'personal']);
        $this->order($service);
        $action = new ConfirmInvoiceAction($this->invoice, $this->actor->id);
        $this->assertNull($action->execute($this->payment(), false));
        $this->assertStringContainsString($label, $action->getMessage());
        $this->assertStringContainsString('faturas distintas', $action->getMessage());
        $this->assertFalse($this->invoice->fresh()->confirmed);
    }

    #[DataProvider('missingRtc')]
    public function test_missing_decisive_rtc_parameters_block_even_a_single_service_without_emission(string $case): void
    {
        $rate = $this->rtc();
        $service = $this->rtcService();
        $this->order($service);
        match ($case) {
            'regime' => FiscalRegimePeriod::whereKey($rate->fiscal_regime_period_id)->update(['valid_from' => '2027-02-01']),
            'category' => $rate->category->update(['is_active' => false]),
            'classification' => $service->update(['ibs_cbs_classification_code' => '400001']),
            'operation' => $service->update(['ibs_cbs_operation_code' => null]),
            'personal' => $service->update(['ibs_cbs_personal_use' => null]),
            'iss' => $service->update(['iss_exigibility' => null]),
            'rate' => $rate->update(['ibs_rate' => null]),
            'expired' => (function () {
                $this->invoice->update(['invoice_date' => '2027-02-01']);
                $this->invoice->serviceOrders()->update(['service_provided_at' => '2027-02-01', 'competence_at' => '2027-02-01']);
            })(),
            'special' => $service->update(['ibs_cbs_classification_code' => '200004']),
            'foreign' => DB::table('services')->where('id', $service->id)->update(['company_id' => Company::create(['name' => 'Outra', 'address' => [], 'created_by' => $this->actor->id])->id]),
        };
        $before = $this->invoice->fresh()->getRawOriginal();
        $action = new ConfirmInvoiceAction($this->invoice, $this->actor->id);
        $this->assertNull($action->execute($this->payment(), false));
        $this->assertTrue($action->hasError());
        $this->assertStringContainsString('OS-', $action->getMessage());
        $this->assertStringContainsString('item #', $action->getMessage());
        $this->assertSame($before, $this->invoice->fresh()->getRawOriginal());
        $this->assertDatabaseCount('account_receivables', 0);
        Bus::assertNothingDispatched();
    }

    public function test_queue_and_actual_send_revalidate_fresh_sources_before_reserving_numbers(): void
    {
        $first = $this->service();
        $second = $this->service();
        $this->order($first);
        $this->order($second);
        $document = $this->generate($second);
        $this->assertNotNull($document);
        $document->update(['rps_number' => '88', 'rps_series' => '1']);
        $document->load('invoice.serviceOrders.items.service');
        $second->update(['iss_withheld' => true]);
        $before = $document->fresh()->getRawOriginal();
        $preflight = app(FiscalEmissionPreflightService::class);
        $this->assertNull($preflight->validateForQueue($document));
        $this->assertStringContainsString('retenção ISS', $preflight->getMessage());
        $this->assertNull($preflight->validateForSend($document));
        $send = new SendNfseAction($this->actor->id);
        $this->assertFalse($send->execute($document));
        $this->assertStringContainsString('retenção ISS', $send->getMessage());
        $this->assertSame($before, $document->fresh()->getRawOriginal());
        $nfe = $document->replicate();
        $nfe->fill(['document_type' => 'nfe', 'document_number' => '99', 'document_series' => '1'])->save();
        $sendNfe = new SendNfeAction($this->actor->id);
        $this->assertFalse($sendNfe->execute($nfe));
        $this->assertSame('99', $nfe->fresh()->document_number);
        $this->assertStringContainsString('retenção ISS', $sendNfe->getMessage());
        $this->assertDatabaseCount('nfse_sequences', 0);
        $this->assertDatabaseCount('nfe_sequences', 0);
    }

    public function test_equal_current_parameters_still_cannot_replace_the_document_snapshot_and_authorized_notes_are_preserved(): void
    {
        $service = $this->service();
        $this->order($service);
        $document = $this->generate();
        $this->assertNotNull($document);
        $snapshot = $document->items()->sole()->fiscal_snapshot;
        $service->update(['tax_rate' => 4]);
        try {
            app(InvoiceServiceCompatibilityService::class)->ensureForDocument($document);
            $this->fail('Um rascunho com parâmetros antigos exige revisão.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('mudaram após gerar', $exception->getMessage());
        }
        $document->update(['authorized_at' => '2026-12-27 12:00:00']);
        app(InvoiceServiceCompatibilityService::class)->ensureForDocument($document);
        $this->assertSame($snapshot, $document->items()->sole()->fiscal_snapshot);
    }

    public function test_editing_the_consolidated_tax_does_not_override_the_service_sources(): void
    {
        $this->order($this->service());
        $document = $this->generate();
        $this->assertNotNull($document);
        $document->items()->sole()->update(['iss_rate' => 9]);
        $send = new SendNfseAction($this->actor->id);
        $this->assertFalse($send->execute($document));
        $this->assertStringContainsString('diverge das OS em alíquota ISS', $send->getMessage());
        $this->assertNull($document->fresh()->rps_number);
        $this->assertDatabaseCount('nfse_sequences', 0);
    }

    public function test_foreign_order_link_is_rejected_even_when_old_relations_are_loaded(): void
    {
        $order = $this->order($this->service());
        $this->invoice->load('serviceOrders.items.service');
        $other = Company::create(['name' => 'Outra', 'address' => [], 'created_by' => $this->actor->id]);
        DB::table('service_orders')->where('id', $order->id)->update(['company_id' => $other->id]);
        $action = new ConfirmInvoiceAction($this->invoice, $this->actor->id);
        $this->assertNull($action->execute($this->payment(), false));
        $this->assertStringContainsString('outra empresa ou cliente', $action->getMessage());
        $this->assertFalse($this->invoice->fresh()->confirmed);
        $this->assertDatabaseCount('fiscal_documents', 0);
    }

    public function test_parameter_queries_are_batched_for_many_distinct_services(): void
    {
        $this->rtc();
        $this->order($this->rtcService());
        $guard = app(InvoiceServiceCompatibilityService::class);
        DB::enableQueryLog();
        $guard->ensureCompatible($this->invoice);
        $one = count(DB::getQueryLog());
        DB::disableQueryLog();
        for ($index = 2; $index <= 25; $index++) {
            $this->order($this->rtcService());
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $memory = $guard->ensureCompatible($this->invoice);
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertCount(25, $memory['sources']);
        $this->assertLessThanOrEqual($one + 1, $many);
    }
}
