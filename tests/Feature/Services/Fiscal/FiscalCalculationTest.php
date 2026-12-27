<?php

namespace Tests\Feature\Services\Fiscal;

use App\Enum\FiscalDocument\OperationNature;
use App\Enum\Tax\TaxRegime;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Models\FiscalEffectiveRate;
use App\Models\FiscalProfile;
use App\Models\FiscalRegimePeriod;
use App\Models\FiscalRevenueCategory;
use App\Models\FiscalRule;
use App\Models\Partner;
use App\Models\Product;
use App\Models\User;
use App\Services\Fiscal\Actions\PersistFiscalSnapshotAction;
use App\Services\Fiscal\Actions\ResolveFiscalContextAction;
use App\Services\Fiscal\FiscalDecimal;
use App\Services\FiscalDocument\PurchaseReturnFiscalDocumentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FiscalCalculationTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Company $company;

    private FiscalProfile $profile;

    private FiscalRegimePeriod $period;

    private FiscalRevenueCategory $category;

    private FiscalRule $rule;

    private Product $product;

    private FiscalEffectiveRate $rate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = User::factory()->create();
        $this->company = Company::create(['name' => 'Fiscal', 'address' => ['state' => 'SC'], 'created_by' => $this->actor->id]);
        $this->profile = $this->company->fiscalProfile()->create(['tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'is_active' => true, 'created_by' => $this->actor->id]);
        $this->period = FiscalRegimePeriod::create(['company_id' => $this->company->id, 'fiscal_profile_id' => $this->profile->id,
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'ibs_cbs_regime' => 'simples_das', 'valid_from' => '2027-01-01']);
        $this->category = FiscalRevenueCategory::create(['company_id' => $this->company->id, 'code' => '01', 'name' => 'Revenda',
            'item_type' => 'product', 'activity_type' => 'Revenda', 'activity_scope' => 'resale', 'is_active' => true]);
        $this->profile->update(['default_resale_category_id' => $this->category->id]);
        $this->rate = FiscalEffectiveRate::create(['company_id' => $this->company->id, 'fiscal_revenue_category_id' => $this->category->id,
            'fiscal_regime_period_id' => $this->period->id, 'valid_from' => '2027-01-01', 'valid_until' => '2027-01-31',
            'ibs_rate' => '0.1000', 'cbs_rate' => '1.0000']);
        $this->rule = FiscalRule::create(['company_id' => $this->company->id, 'fiscal_profile_id' => $this->profile->id,
            'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO, 'tax_regime' => TaxRegime::SIMPLES_NACIONAL,
            'cfop' => '5102', 'cst_ibs_cbs' => '000', 'classificacao_tributaria_ibs_cbs' => '000001',
            'ibs_cbs_source' => 'category', 'valid_from' => '2027-01-01', 'is_active' => true,
            'rtc_base_policy' => ['basis' => 'Exemplo fictício validado pelo contador para teste', 'sn' => [], 'regular' => ['icms']]]);
        $this->product = Product::create(['company_id' => $this->company->id, 'created_by' => $this->actor->id,
            'product_code' => 'P1', 'name' => 'Produto', 'unit' => 'UN', 'origin_sale_price' => 'free', 'sale_price_value' => 100]);
    }

    private function document(array $attributes = []): FiscalDocument
    {
        $customer = Partner::firstOrCreate(['document_number' => '12345678909'], ['name' => 'Cliente', 'document_type' => 'CPF', 'created_by' => $this->actor->id]);

        return FiscalDocument::create($attributes + ['company_id' => $this->company->id, 'document_type' => 'nfe',
            'customer_id' => $customer->id, 'movement_at' => '2027-01-10',
            'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO, 'operation_type' => '1', 'issued_at' => '2027-01-10',
            'created_by' => $this->actor->id, 'status' => 'pending']);
    }

    private function item(FiscalDocument $document, array $attributes = []): FiscalDocumentItem
    {
        return $document->items()->create($attributes + ['product_id' => $this->product->id, 'item_number' => 1,
            'quantity' => '1.5000', 'unit_of_measure' => 'UN', 'unit_price' => '100.00', 'total_price' => '150.00',
            'discount_amount' => '15.00', 'freight_amount' => '5.00', 'insurance_amount' => '2.00', 'other_expenses_amount' => '3.00',
            'tax_data' => ['imposto' => ['icms' => ['valor' => '10.00']]],
            'fiscal_snapshot' => ['service_order_ids' => [10, 11], 'composition' => ['untouched' => true]],
            'created_by' => $this->actor->id]);
    }

    private function resolve(FiscalDocument $document): array
    {
        $action = app(ResolveFiscalContextAction::class);
        $decisions = $action->execute($document, $document->items->all());
        $this->assertFalse($action->hasError(), (string) $action->getMessage());

        return $decisions;
    }

    public static function regimes(): array
    {
        return ['SN' => ['simples_das', '0.15', '1.45'], 'regular' => ['regular', '0.14', '1.35'], 'misto' => ['ibs_regular_cbs_das', '0.14', '1.45']];
    }

    #[DataProvider('regimes')]
    public function test_exact_calculation_uses_distinct_confirmed_bases_and_preserves_composition(string $regime, string $ibs, string $cbs): void
    {
        $this->period->update(['ibs_cbs_regime' => $regime]);
        $this->rate->update(['ibs_state_rate' => '0.0500', 'ibs_city_rate' => '0.0500']);
        if ($regime === 'regular') {
            $this->rule->update(['ibs_cbs_source' => 'regular']);
        }
        $document = $this->document();
        $item = $this->item($document);
        $decisions = $this->resolve($document);
        $rtc = $decisions[1]->metadata['rtc'];
        $this->assertSame('145.00', $rtc['base_calculation']['operation_amount']);
        $this->assertSame($ibs, $rtc['ibs_total']);
        $this->assertSame($cbs, $rtc['taxes']['cbs']['amount']);
        $this->assertSame('profile', $rtc['category_source']);
        $this->assertSame($this->rate->id, $rtc['parameters']['rate_id']);
        $this->assertSame($regime === 'simples_das' ? 'not_applicable' : 'calculated', $rtc['taxes']['ibs_state']['status']);
        $before = $item->fresh()->getAttributes();
        $persist = app(PersistFiscalSnapshotAction::class);
        $this->assertTrue($persist->execute($document, $decisions), (string) $persist->getMessage());
        $item->refresh();
        $this->assertSame([10, 11], $item->fiscal_snapshot['service_order_ids']);
        $this->assertSame(['untouched' => true], $item->fiscal_snapshot['composition']);
        foreach (['total_price', 'discount_amount', 'freight_amount', 'quantity', 'unit_price', 'tax_data'] as $field) {
            $this->assertSame($before[$field], $item->getAttributes()[$field]);
        }
        $this->assertSame($rtc, $item->fiscal_snapshot['metadata']['rtc']);
    }

    public function test_zero_is_explicit_and_not_applicable_has_no_rate_or_value(): void
    {
        $this->rate->update(['ibs_rate' => '0']);
        $document = $this->document();
        $this->item($document);
        $rtc = $this->resolve($document)[1]->metadata['rtc'];
        $this->assertSame('0.0000', $rtc['taxes']['ibs']['rate']);
        $this->assertSame('0.00', $rtc['taxes']['ibs']['amount']);
        $this->assertNull($rtc['taxes']['ibs_state']['rate']);
        $this->rule->update(['cst_ibs_cbs' => '410', 'classificacao_tributaria_ibs_cbs' => '410001', 'ibs_cbs_source' => 'none', 'rtc_base_policy' => null]);
        $rtc = $this->resolve($document)[1]->metadata['rtc'];
        $this->assertSame('not_applicable', $rtc['status']);
        $this->assertNull($rtc['taxes']['cbs']['amount']);
    }

    public function test_specific_regular_rates_do_not_fall_back_to_category_or_product_tax(): void
    {
        $this->period->update(['ibs_cbs_regime' => 'regular']);
        $this->rate->delete();
        $this->rule->update(['ibs_cbs_source' => 'specific', 'aliquota_ibs_estadual' => '0.0500',
            'aliquota_ibs_municipal' => '0.0500', 'aliquota_cbs' => '1.2345']);
        $document = $this->document(['issued_at' => '2027-01-31']);
        $this->item($document, ['quantity' => '0.3333', 'total_price' => '100.00', 'discount_amount' => '15.00',
            'freight_amount' => '0', 'insurance_amount' => '0', 'other_expenses_amount' => '0', 'tax_data' => ['imposto' => ['icms' => ['valor' => '0.00']]]]);
        $rtc = $this->resolve($document)[1]->metadata['rtc'];
        $this->assertSame('0.08', $rtc['ibs_total']);
        $this->assertSame('1.05', $rtc['taxes']['cbs']['amount']);
        $this->assertSame('0.3333', $rtc['quantity']);
        $this->assertArrayNotHasKey('rate_id', $rtc['parameters']);
    }

    public function test_snapshot_refuses_changed_amounts_or_a_decision_from_another_document(): void
    {
        $document = $this->document();
        $item = $this->item($document);
        $decisions = $this->resolve($document);
        $item->update(['discount_amount' => '20.00']);
        $persister = app(PersistFiscalSnapshotAction::class);
        $this->assertFalse($persister->execute($document, $decisions));
        $this->assertArrayNotHasKey('metadata', $item->fresh()->fiscal_snapshot);
        $other = $this->document();
        $otherItem = $this->item($other);
        $this->assertFalse($persister->execute($other, $decisions));
        $this->assertArrayNotHasKey('metadata', $otherItem->fresh()->fiscal_snapshot);
    }

    public function test_item_classification_selects_a_compatible_rule_before_priority_and_reports_its_origin(): void
    {
        $this->product->update(['ibs_cbs_classification_code' => '410001', 'fiscal_revenue_category_id' => $this->category->id]);
        $exception = $this->rule->replicate();
        $exception->fill(['cst_ibs_cbs' => '410', 'classificacao_tributaria_ibs_cbs' => '410001', 'ibs_cbs_source' => 'none'])->save();
        $this->rule->update(['priority' => 100]);
        $document = $this->document();
        $this->item($document);
        $rtc = $this->resolve($document)[1]->metadata['rtc'];
        $this->assertSame($exception->id, $rtc['parameters']['rule_id']);
        $this->assertSame('item', $rtc['category_source']);
        $this->assertSame('not_applicable', $rtc['status']);
        $this->assertSame('410001', $rtc['context']['ibs_cbs_classification']);
    }

    public static function missingConfiguration(): array
    {
        return ['regime' => ['regime'], 'rule' => ['rule'], 'category' => ['category'], 'rate' => ['rate'],
            'null rate' => ['null'], 'base policy' => ['policy'], 'exclusion value' => ['exclusion'],
            'expired' => ['expired'], 'special' => ['special'], 'conflict' => ['conflict'], 'other company' => ['tenant']];
    }

    #[DataProvider('missingConfiguration')]
    public function test_missing_or_unverified_configuration_never_becomes_zero(string $case): void
    {
        $document = $this->document();
        $item = $this->item($document);
        match ($case) {
            'regime' => $this->period->update(['valid_from' => '2027-02-01']),
            'rule' => $this->rule->update(['is_active' => false]),
            'category' => $this->category->update(['is_active' => false]),
            'rate' => $this->rate->delete(),
            'null' => $this->rate->update(['ibs_rate' => null]),
            'policy' => $this->rule->update(['rtc_base_policy' => null]),
            'exclusion' => $this->rule->update(['rtc_base_policy' => ['basis' => 'Teste', 'sn' => ['iss']]]),
            'expired' => $document->update(['issued_at' => '2027-02-01']),
            'special' => $this->rule->update(['cst_ibs_cbs' => '200', 'classificacao_tributaria_ibs_cbs' => '200003']),
            'conflict' => $this->rule->replicate()->save(),
            'tenant' => $this->product->update(['company_id' => Company::create(['name' => 'Outra', 'address' => [], 'created_by' => $this->actor->id])->id]),
        };
        $action = app(ResolveFiscalContextAction::class);
        $this->assertSame([], $action->execute($document->fresh(), [$item]));
        $this->assertTrue($action->hasError());
        $this->assertNotEmpty($action->getErrors());
        $this->assertArrayNotHasKey('metadata', $item->fresh()->fiscal_snapshot);
    }

    public function test_authorized_document_is_immutable_even_after_rate_change(): void
    {
        $document = $this->document();
        $item = $this->item($document);
        $decisions = $this->resolve($document);
        $persist = app(PersistFiscalSnapshotAction::class);
        $this->assertTrue($persist->execute($document, $decisions));
        $document->update(['authorized_at' => '2027-01-10 12:00:00']);
        $before = $item->fresh()->fiscal_snapshot;
        $this->rate->update(['ibs_rate' => '20']);
        $this->assertFalse($persist->execute($document, $decisions));
        $resolve = app(ResolveFiscalContextAction::class);
        $this->assertSame([], $resolve->execute($document, [$item]));
        $this->assertTrue($resolve->hasError());
        $this->assertSame($before, $item->fresh()->fiscal_snapshot);
    }

    public static function returnTreatments(): array
    {
        return ['tributada' => [false], 'inaplicável' => [true]];
    }

    #[DataProvider('returnTreatments')]
    public function test_return_prorates_original_rounded_amounts_not_current_rates(bool $exempt): void
    {
        if ($exempt) {
            $this->rule->update(['cst_ibs_cbs' => '410', 'classificacao_tributaria_ibs_cbs' => '410001', 'ibs_cbs_source' => 'none']);
        }
        $original = $this->document();
        $originItem = $this->item($original);
        $decisions = $this->resolve($original);
        $this->assertTrue(app(PersistFiscalSnapshotAction::class)->execute($original, $decisions));
        $original->update(['authorized_at' => '2027-01-10 12:00:00', 'document_key' => str_repeat('1', 44)]);
        $this->rate->update(['ibs_rate' => '20', 'cbs_rate' => '30']);
        $return = $this->document(['operation_nature' => OperationNature::DEVOLUCAO_COMPRA, 'issue_purpose' => '4']);
        $item = $this->item($return, ['quantity' => '0.5000', 'total_price' => '50.00']);
        $item->originItems()->attach($originItem->id, ['origin_fiscal_document_id' => $original->id,
            'return_fiscal_document_id' => $return->id, 'linked_quantity' => '0.5000', 'linked_value' => '5000', 'origin_document_key' => $original->document_key]);
        $this->rule->replicate()->fill(['operation_nature' => OperationNature::DEVOLUCAO_COMPRA, 'ibs_cbs_source' => 'original'])->save();
        $this->category->update(['is_active' => false]);
        $rtc = $this->resolve($return)[1]->metadata['rtc'];
        $this->assertSame($exempt ? null : '0.05', $rtc['taxes']['ibs']['amount']);
        $this->assertSame($exempt ? null : '0.48', $rtc['taxes']['cbs']['amount']);
        $this->assertSame($exempt ? null : '0.1000', $rtc['taxes']['ibs']['rate']);
        $this->assertSame($originItem->id, $rtc['origin_item_id']);
        $this->assertSame($exempt ? null : '48.33', $rtc['taxes']['cbs']['base']);
        $otherReturn = $this->document(['operation_nature' => OperationNature::DEVOLUCAO_COMPRA, 'issue_purpose' => '4']);
        $otherItem = $this->item($otherReturn);
        $otherItem->originItems()->attach($originItem->id, ['origin_fiscal_document_id' => $original->id,
            'return_fiscal_document_id' => $otherReturn->id, 'linked_quantity' => '1.5000', 'linked_value' => '15000', 'origin_document_key' => $original->document_key]);
        $action = app(ResolveFiscalContextAction::class);
        $this->assertSame([], $action->execute($return, [$item]));
        $this->assertArrayHasKey('origin', $action->getErrors());
        $otherItem->originItems()->detach();
        $item->originItems()->updateExistingPivot($originItem->id, ['linked_quantity' => '2.0000']);
        $this->assertSame([], $action->execute($return, [$item]));
        $this->assertArrayHasKey('origin', $action->getErrors());
        $item->originItems()->detach();
        $this->assertSame([], $action->execute($return, [$item]));
        $this->assertArrayHasKey('origin', $action->getErrors());
    }

    public function test_configuration_queries_do_not_grow_with_number_of_items(): void
    {
        $document = $this->document();
        $this->item($document);
        DB::enableQueryLog();
        $this->resolve($document->fresh());
        $one = count(DB::getQueryLog());
        DB::disableQueryLog();
        for ($i = 2; $i <= 25; $i++) {
            $product = $this->product->replicate();
            $product->product_code = 'P'.$i;
            $product->save();
            $this->item($document, ['item_number' => $i, 'product_id' => $product->id]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $decisions = $this->resolve($document->fresh());
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertCount(25, $decisions);
        $this->assertLessThanOrEqual($one + 1, $many);
    }

    public function test_purchase_return_generation_connects_the_engine_after_origin_links_are_created(): void
    {
        $this->travelTo(Carbon::parse('2027-01-20'));
        $original = $this->document(['operation_type' => '0', 'buyer_presence_indicator' => '9']);
        $original->customer->companies()->attach($this->company, ['is_active' => true, 'type' => '["supplier"]']);
        $item = $this->item($original, ['description' => 'Produto RTC', 'product_code' => 'P1', 'product_origin' => '0', 'ncm_code' => '84821010']);
        $this->assertTrue(app(PersistFiscalSnapshotAction::class)->execute($original, $this->resolve($original)));
        $original->update(['authorized_at' => '2027-01-10 12:00:00', 'document_key' => str_repeat('1', 44)]);
        $this->rule->replicate()->fill(['operation_nature' => OperationNature::DEVOLUCAO_COMPRA, 'ibs_cbs_source' => 'original', 'cfop' => '5202'])->save();
        $service = app(PurchaseReturnFiscalDocumentService::class);
        $return = $service->generateFromEntry($original, $this->actor->id);
        $this->assertNotNull($return, $service->getMessage().' '.json_encode($service->getErrors()));
        $returnItem = $return->items()->sole();
        $this->assertSame($item->id, $returnItem->fiscal_snapshot['metadata']['rtc']['origin_item_id']);
        $this->assertSame('0.15', $returnItem->fiscal_snapshot['metadata']['rtc']['taxes']['ibs']['amount']);
        $this->assertSame('5202', $returnItem->cfop_code);
        $this->assertSame('2027-01-20', $returnItem->fiscal_snapshot['metadata']['rtc']['issued_at']);
    }

    public function test_decimal_rounding_is_half_up_without_binary_float_arithmetic(): void
    {
        $this->assertSame('0.01', FiscalDecimal::percent('0.50', '1.0000'));
        $this->assertSame('0.04', FiscalDecimal::percent('85.00', '0.0500'));
        $this->assertSame('1234567890123.45', FiscalDecimal::cents('123456789012345'));
        $this->assertSame('150.00', FiscalDecimal::cents('15000.0000'));
    }

    public function test_incomplete_decisions_are_atomic_and_nfse_contract_gap_is_explicit(): void
    {
        $document = $this->document();
        $item = $this->item($document);
        $decisions = $this->resolve($document);
        $this->item($document, ['item_number' => 2]);
        $this->assertFalse(app(PersistFiscalSnapshotAction::class)->execute($document, $decisions));
        $this->assertArrayNotHasKey('metadata', $item->fresh()->fiscal_snapshot);
        $document->update(['document_type' => 'nfse']);
        $action = app(ResolveFiscalContextAction::class);
        $this->assertSame([], $action->execute($document, [$item]));
        $this->assertArrayHasKey('rtc', $action->getErrors());
    }
}
