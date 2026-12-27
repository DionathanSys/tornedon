<?php

namespace Tests\Feature\Services\Fiscal;

use App\Enum\FiscalDocument\OperationNature;
use App\Enum\Tax\TaxRegime;
use App\Filament\Clusters\Sales\Resources\FiscalDocuments\Pages\EditFiscalDocument;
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
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Fiscal\FiscalDraftRecalculationService;
use App\Services\Fiscal\FiscalReadinessService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FiscalWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Company $company;

    private FiscalDocument $document;

    private FiscalDocumentItem $item;

    private FiscalRule $rule;

    private FiscalEffectiveRate $rate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-01-10 10:00:00'));
        Bus::fake();
        $this->actor = User::factory()->create();
        $this->company = Company::create(['name' => 'Fiscal', 'document_number' => '12345678000199', 'address' => ['state' => 'SP', 'city_code' => '3550308'], 'created_by' => $this->actor->id]);
        $this->actor->companies()->attach($this->company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->actor);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
        $profile = $this->company->fiscalProfile()->create(['tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'icms_csosn_default' => '102',
            'is_active' => true, 'iss_rate_default' => 5, 'iss_withheld_default' => false, 'default_service_city_code' => '3550308']);
        $period = FiscalRegimePeriod::create(['company_id' => $this->company->id, 'fiscal_profile_id' => $profile->id,
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'ibs_cbs_regime' => 'simples_das', 'valid_from' => '2027-01-01']);
        $category = FiscalRevenueCategory::make(['code' => 'P', 'name' => 'Revenda', 'item_type' => 'product', 'activity_type' => 'Revenda', 'is_active' => true]);
        $category->forceFill(['company_id' => $this->company->id])->save();
        $profile->update(['default_resale_category_id' => $category->id]);
        $this->rate = FiscalEffectiveRate::create(['company_id' => $this->company->id, 'fiscal_revenue_category_id' => $category->id,
            'fiscal_regime_period_id' => $period->id, 'valid_from' => '2027-01-01', 'ibs_rate' => '0.0000', 'cbs_rate' => '1.0000']);
        $this->rule = FiscalRule::create(['company_id' => $this->company->id, 'fiscal_profile_id' => $profile->id,
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO, 'cfop' => '5102', 'csosn' => '102',
            'cst_ibs_cbs' => '000', 'classificacao_tributaria_ibs_cbs' => '000001', 'ibs_cbs_source' => 'category',
            'valid_from' => '2027-01-01', 'is_active' => true, 'rtc_base_policy' => ['basis' => 'Exemplo fictício de teste', 'sn' => [],
                'contributions' => 'omit_2027', 'ipi' => 'not_applicable', 'totalization' => 'commercial']]);
        $customer = Partner::create(['name' => 'Cliente', 'document_type' => 'CPF', 'document_number' => '12345678909', 'created_by' => $this->actor->id]);
        $pivot = CompanyPartner::create(['company_id' => $this->company->id, 'partner_id' => $customer->id, 'type' => ['customer'], 'is_active' => true]);
        Address::create(['company_partner_id' => $pivot->id, 'street' => 'Rua teste', 'number' => '1', 'neighborhood' => 'Centro',
            'city' => 'São Paulo', 'city_code' => '3550308', 'state' => 'SP', 'postal_code' => '01001000', 'created_by' => $this->actor->id]);
        $product = Product::create(['company_id' => $this->company->id, 'created_by' => $this->actor->id, 'product_code' => 'P1',
            'name' => 'Produto', 'unit' => 'UN', 'origin_sale_price' => 'free', 'sale_price_value' => 100, 'ibs_cbs_classification_code' => '000001']);
        $this->document = FiscalDocument::create(['company_id' => $this->company->id, 'customer_id' => $customer->id,
            'document_type' => 'nfe', 'operation_type' => '1', 'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO,
            'issue_purpose' => '1', 'buyer_presence_indicator' => '1', 'issued_at' => '2027-01-10', 'movement_at' => '2027-01-10',
            'status' => 'pending', 'nfe_status' => 'pending', 'created_by' => $this->actor->id]);
        $this->document->taxDetail()->create(['company_id' => $this->company->id, 'freight_data' => ['modalidade_frete' => '9'],
            'payment_data' => ['formas_pagamento' => [['meio_pagamento' => '90', 'valor' => '0.00']]]]);
        $this->item = $this->document->items()->create(['product_id' => $product->id, 'product_code' => 'P1', 'description' => 'Produto', 'item_number' => 1,
            'product_origin' => '0', 'ncm_code' => '84821010', 'unit_of_measure' => 'UN', 'quantity' => 1, 'unit_price' => 100, 'total_price' => 100,
            'discount_amount' => 10, 'included_in_total' => true, 'created_by' => $this->actor->id, 'fiscal_snapshot' => ['source_marker' => 'preservar']]);
    }

    private function inspect(): array
    {
        return app(FiscalReadinessService::class)->document($this->actor, $this->company->id, $this->document->id);
    }

    private function recalculate(): array
    {
        return app(FiscalDraftRecalculationService::class)->recalculate($this->actor, $this->company->id, $this->document->id);
    }

    public function test_inspection_only_simulates_and_does_not_create_any_business_effect(): void
    {
        $document = $this->document->fresh()->getRawOriginal();
        $item = $this->item->fresh()->getRawOriginal();
        $audits = DB::table('audit_entries')->count();
        $report = $this->inspect();
        $this->assertSame('available', $report['calculation']);
        $this->assertSame('blocked', $report['payload']);
        $this->assertSame('not_verified', $report['homologation']);
        $this->assertSame('missing', $report['items'][1]['memory_state']);
        $this->assertSame('0.0000', $report['items'][1]['proposed_memory']['taxes']['ibs']['rate']);
        $this->assertSame($document, $this->document->fresh()->getRawOriginal());
        $this->assertSame($item, $this->item->fresh()->getRawOriginal());
        $this->assertSame($audits, DB::table('audit_entries')->count());
        foreach (['nfe_sequences', 'nfse_sequences', 'fiscal_stock_effects', 'account_receivables', 'stock_movements'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Bus::assertNothingDispatched();
    }

    public function test_explicit_recalculation_updates_tax_memory_atomically_without_repricing_and_keeps_an_audit(): void
    {
        $commercial = $this->item->fresh()->only(['product_id', 'quantity', 'unit_price', 'total_price', 'discount_amount']);
        $report = $this->recalculate();
        $this->assertSame('available', $report['payload']);
        $this->assertSame('0.90', $this->item->fresh()->tax_data['imposto']['ibs_cbs']['simples_nacional']['valor_cbs']);
        $this->rate->update(['cbs_rate' => '2']);
        $simulation = $this->inspect();
        $this->assertSame('stale', $simulation['items'][1]['memory_state']);
        $this->assertSame('1.80', $simulation['items'][1]['proposed_memory']['taxes']['cbs']['amount']);
        $this->assertSame('0.90', $this->item->fresh()->tax_data['imposto']['ibs_cbs']['simples_nacional']['valor_cbs']);
        $result = $this->recalculate();
        $this->assertSame('available', $result['payload']);
        $this->assertSame('1.80', $this->item->fresh()->tax_data['imposto']['ibs_cbs']['simples_nacional']['valor_cbs']);
        $this->assertSame($commercial, $this->item->fresh()->only(array_keys($commercial)));
        $this->assertSame('preservar', $this->item->fresh()->fiscal_snapshot['source_marker']);
        $this->assertDatabaseHas('audit_entries', ['event' => 'fiscal_document.rtc_recalculated', 'actor_user_id' => $this->actor->id, 'company_id' => $this->company->id]);
        $this->assertDatabaseCount('account_receivables', 0);
        $this->assertDatabaseCount('nfe_sequences', 0);
        $this->assertDatabaseCount('fiscal_stock_effects', 0);
        Bus::assertNothingDispatched();
    }

    public function test_one_invalid_line_prevents_replacing_any_snapshot(): void
    {
        $this->recalculate();
        $before = $this->item->fresh()->getRawOriginal();
        $product = Product::create(['company_id' => $this->company->id, 'created_by' => $this->actor->id, 'product_code' => 'P2',
            'name' => 'Especial', 'unit' => 'UN', 'origin_sale_price' => 'free', 'sale_price_value' => 100, 'ibs_cbs_classification_code' => '200003']);
        $this->item->replicate()->fill(['product_id' => $product->id, 'product_code' => 'P2', 'item_number' => 2, 'fiscal_snapshot' => null, 'tax_data' => null])->save();
        $this->rate->update(['cbs_rate' => '2']);
        try {
            $this->recalculate();
            $this->fail('Uma linha inválida deve reverter todo o recálculo.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Item 2', $exception->getMessage());
        }
        $this->assertSame($before, $this->item->fresh()->getRawOriginal());
    }

    public static function frozenStates(): array
    {
        return [['authorized'], ['queued'], ['in_processing'], ['canceled'], ['confirmed'], ['confirmed_status'], ['document_key']];
    }

    #[DataProvider('frozenStates')]
    public function test_non_drafts_cannot_be_recalculated_even_with_a_stale_client_model(string $state): void
    {
        $this->recalculate();
        $this->document->update(match ($state) {
            'confirmed' => ['confirmed' => true], 'confirmed_status' => ['status' => 'confirmed'], 'document_key' => ['document_key' => str_repeat('1', 44)], default => ['nfe_status' => $state],
        });
        $before = $this->item->fresh()->fiscal_snapshot;
        $this->rate->update(['cbs_rate' => '3']);
        DB::enableQueryLog();
        $report = $this->inspect();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertFalse($report['can_recalculate']);
        $this->assertSame('stored_only', $report['calculation']);
        $this->assertFalse(collect($queries)->contains(fn ($query) => str_contains($query['query'], 'fiscal_rules')));
        try {
            $this->recalculate();
            $this->fail('Documento não rascunho deve ser imutável.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->item->fresh()->fiscal_snapshot);
        }
    }

    public function test_view_only_user_can_inspect_but_cannot_recalculate(): void
    {
        $this->actor->companyAccesses()->create(['company_id' => $this->company->id, 'navigation' => [],
            'panels' => ['admin' => true], 'permissions' => ['fiscal_documents.view']]);
        $this->assertFalse($this->inspect()['can_recalculate']);
        $this->expectException(HttpException::class);
        $this->recalculate();
    }

    public function test_revoked_membership_is_rechecked_at_application_time(): void
    {
        $this->assertTrue($this->inspect()['can_recalculate']);
        $this->actor->companies()->updateExistingPivot($this->company->id, ['is_active' => false]);
        $this->expectException(HttpException::class);
        $this->recalculate();
    }

    public function test_document_from_another_company_cannot_be_loaded_even_by_a_shared_user(): void
    {
        $other = Company::create(['name' => 'Outra', 'address' => [], 'created_by' => $this->actor->id]);
        $this->actor->companies()->attach($other, ['role' => 'admin', 'is_active' => true]);
        $this->expectException(ModelNotFoundException::class);
        app(FiscalReadinessService::class)->document($this->actor, $other->id, $this->document->id);
    }

    public function test_header_actions_render_readiness_and_apply_explicit_recalculation(): void
    {
        Livewire::test(EditFiscalDocument::class, ['record' => $this->document->id])
            ->assertActionVisible('prontidao_fiscal')->mountAction('prontidao_fiscal')
            ->assertActionMounted('prontidao_fiscal')
            ->assertMountedActionModalSee('Cálculo local')->assertMountedActionModalSee('Não verificada por este diagnóstico')->assertMountedActionModalSee('ainda não persistido');
        Livewire::test(EditFiscalDocument::class, ['record' => $this->document->id])
            ->assertActionVisible('recalcular_tributos_rtc')->callAction('recalcular_tributos_rtc')->assertHasNoActionErrors();
        $this->assertNotNull(data_get($this->item->fresh()->fiscal_snapshot, 'metadata.rtc'));
    }

    public function test_memory_view_escapes_original_text_and_distinguishes_missing_zero_and_inapplicable(): void
    {
        $this->item->update(['description' => '<script>alert(1)</script>']);
        $report = $this->recalculate();
        $html = view('filament.fiscal.readiness', ['report' => $report, 'recalculating' => false])->render();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('0.0000', $html);
        $this->assertStringContainsString('Inaplicável', $html);
        $this->assertStringContainsString('Não informado', $html);
    }

    public function test_invoice_diagnostic_does_not_confirm_or_generate_documents(): void
    {
        $invoice = Invoice::create(['company_id' => $this->company->id, 'customer_id' => $this->document->customer_id,
            'invoice_number' => 'F1', 'invoice_date' => '2027-01-10', 'status' => 'pending', 'pending' => true, 'confirmed' => false, 'created_by' => $this->actor->id]);
        $report = app(FiscalReadinessService::class)->invoice($this->actor, $this->company->id, $invoice->id);
        $this->assertSame('no_services', $report['service_compatibility']);
        $this->assertSame([], $report['documents']);
        $this->assertFalse($invoice->fresh()->confirmed);
        $this->assertDatabaseCount('fiscal_documents', 1);
        $this->assertDatabaseCount('account_receivables', 0);
    }

    public function test_missing_recipient_address_is_reported_without_preparing_stock_or_numbering(): void
    {
        $this->recalculate();
        Address::query()->delete();
        $report = $this->inspect();
        $this->assertSame('available', $report['calculation']);
        $this->assertSame('blocked', $report['payload']);
        $this->assertStringContainsString('endereço', mb_strtolower(implode(' ', array_column($report['issues'], 'message'))));
        $this->assertDatabaseCount('fiscal_stock_effects', 0);
        $this->assertDatabaseCount('nfe_sequences', 0);
    }

    public function test_deactivated_user_cannot_reuse_a_previously_authorized_actor_object(): void
    {
        $this->inspect();
        DB::table('users')->where('id', $this->actor->id)->update(['is_active' => false]);
        $this->expectException(HttpException::class);
        $this->recalculate();
    }

    public function test_nfse_sn_can_recalculate_locally_without_unlocking_the_provider_contract(): void
    {
        $profile = $this->company->fiscalProfile;
        $category = FiscalRevenueCategory::make(['code' => 'S', 'name' => 'Serviços', 'item_type' => 'service',
            'activity_type' => 'Manutenção', 'simples_activity_code' => '07', 'is_active' => true]);
        $category->forceFill(['company_id' => $this->company->id])->save();
        $profile->update(['default_service_category_id' => $category->id]);
        $this->rate->replicate()->fill(['fiscal_revenue_category_id' => $category->id])->save();
        FiscalRule::create(['company_id' => $this->company->id, 'fiscal_profile_id' => $profile->id, 'document_type' => 'nfse',
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'cst_ibs_cbs' => '000', 'classificacao_tributaria_ibs_cbs' => '000001',
            'ibs_cbs_source' => 'category', 'valid_from' => '2027-01-01', 'is_active' => true, 'nfse_operation_code' => '000001', 'nfse_personal_use' => false,
            'rtc_base_policy' => ['basis' => 'Teste manual', 'contributions' => 'omit_2027',
                'nfse' => ['bases' => 'nt009_2027', 'adjustments' => 'none', 'travel' => 'none', 'authority' => 'provider']]]);
        $service = Service::create(['company_id' => $this->company->id, 'created_by' => $this->actor->id, 'service_code' => 'S1',
            'name' => 'Serviço', 'price' => 100, 'tax_rate' => 5, 'iss_exigibility' => '1', 'municipal_tax_code' => '14.01',
            'nbs_code' => '123456789', 'cnae_code' => '6201500', 'is_active' => true]);
        $this->document->update(['document_type' => 'nfse', 'nfse_model' => 'nacional', 'nfse_status' => 'pending',
            'service_provided_at' => '2027-01-10', 'competence_at' => '2027-01-10']);
        $this->item->update(['service_id' => $service->id, 'product_id' => null, 'municipal_tax_code' => '14.01', 'nbs_code' => '123456789', 'cnae_code' => '6201500']);
        $result = $this->recalculate();
        $this->assertSame('available', $result['calculation']);
        $this->assertSame('blocked', $result['payload']);
        $this->assertSame('not_verified', $result['homologation']);
        $this->assertStringContainsString('regApIBSCBSSN', implode(' ', array_column($result['issues'], 'message')));
        $this->assertSame('4.50', $this->item->fresh()->fiscal_snapshot['metadata']['rtc_nfse']['taxes']['iss']['amount']);
        $this->assertDatabaseCount('nfse_sequences', 0);
        $this->assertDatabaseCount('account_receivables', 0);
        Bus::assertNothingDispatched();
        Address::query()->delete();
        $pending = $this->inspect();
        $messages = implode(' ', array_column($pending['issues'], 'message'));
        $this->assertStringContainsString('regApIBSCBSSN', $messages);
        $this->assertStringContainsString('endereço', mb_strtolower($messages));
    }
}
