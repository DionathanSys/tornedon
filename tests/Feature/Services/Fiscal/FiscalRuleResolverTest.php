<?php

namespace Tests\Feature\Services\Fiscal;

use App\Domain\DTO\Fiscal\FiscalContextDTO;
use App\Enum\FiscalDocument\OperationNature;
use App\Enum\Tax\FiscalOperationType;
use App\Enum\Tax\TaxRegime;
use App\Models\Company;
use App\Models\FiscalProfile;
use App\Models\FiscalRule;
use App\Models\User;
use App\Services\Fiscal\FiscalRegimePeriodService;
use App\Services\Fiscal\FiscalRevenueService;
use App\Services\Fiscal\FiscalRuleResolver;
use App\Services\Fiscal\IbsCbsCatalog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FiscalRuleResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_filters_model_dates_and_sources(): void
    {
        $catalog = app(IbsCbsCatalog::class);
        $this->assertArrayHasKey('000001', $catalog->options('000', '2027-01-01'));
        $this->assertArrayNotHasKey('000003', $catalog->options('000', '2027-01-01', 'nfse'));
        $this->assertArrayNotHasKey('000001', $catalog->options('000', '2025-01-01'));
        $this->assertSame(['original'], array_keys($catalog->sources('000001', OperationNature::DEVOLUCAO_COMPRA->value, 'simples_nacional')));
        $this->assertSame(['none'], array_keys($catalog->sources('410001', OperationNature::BONIFICACAO->value, 'simples_nacional')));
        $this->assertSame([], $catalog->sources('620001', null, 'simples_nacional'));
        $this->assertSame([], $catalog->sources('410005', null, 'simples_nacional'));
        $this->expectException(ValidationException::class);
        $catalog->validate(new FiscalRule(['valid_from' => '2027-01-01', 'cst_ibs_cbs' => '410', 'classificacao_tributaria_ibs_cbs' => '000001']));
    }

    public function test_it_prefers_rule_for_custom_manufacturing_products(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $company = Company::query()->create([
            'name' => 'Empresa Fiscal',
            'document_number' => '12345678000155',
            'address' => ['city' => 'Sao Paulo', 'state' => 'SP'],
            'email' => 'fiscal@example.com',
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $profile = FiscalProfile::query()->create([
            'company_id' => $company->id,
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL->value,
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        FiscalRule::query()->create([
            'company_id' => $company->id,
            'fiscal_profile_id' => $profile->id,
            'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO->value,
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL->value,
            'is_interestadual' => false,
            'cfop' => '5102',
            'priority' => 0,
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $manufacturingRule = FiscalRule::query()->create([
            'company_id' => $company->id,
            'fiscal_profile_id' => $profile->id,
            'operation_nature' => OperationNature::VENDA_DENTRO_ESTADO->value,
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL->value,
            'is_interestadual' => false,
            'is_custom_manufacturing' => true,
            'cfop' => '5101',
            'priority' => 0,
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $context = new FiscalContextDTO(
            companyId: $company->id,
            documentType: 'nfe',
            operationType: FiscalOperationType::SALE,
            movementDirection: 'out',
            issuerUf: 'SP',
            recipientUf: 'SP',
            recipientTaxpayerType: null,
            recipientFinalConsumer: true,
            productId: null,
            productNcm: '94036000',
            productCest: null,
            productOrigin: null,
            operationNature: OperationNature::VENDA_DENTRO_ESTADO->value,
            issuedAt: Carbon::parse('2026-05-12'),
            isCustomManufacturing: true,
            productHasSt: false,
        );

        $resolvedRule = app(FiscalRuleResolver::class)->resolve($context, $profile);

        $this->assertNotNull($resolvedRule);
        $this->assertTrue($resolvedRule->is($manufacturingRule));
        $this->assertSame('5101', $resolvedRule->cfop);

        $user->companies()->attach($company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $period = app(FiscalRegimePeriodService::class)->save($company, $user, ['valid_from' => '2027-01-01', 'ibs_cbs_regime' => 'simples_das']);
        $context->issuedAt->setDate(2027, 1, 10);
        $rtc = $manufacturingRule->replicate();
        $rtc->fill(['valid_from' => '2027-01-10', 'cst_ibs_cbs' => '000', 'classificacao_tributaria_ibs_cbs' => '000001', 'ibs_cbs_source' => 'category'])->save();
        $other = $rtc->replicate();
        $other->priority = 1;
        $other->save();
        $resolver = app(FiscalRuleResolver::class);
        $this->assertTrue($resolver->resolve($context, $profile)->is($manufacturingRule));
        $this->assertTrue($resolver->resolveRtc($context, $profile)->is($other));
        $revenue = app(FiscalRevenueService::class);
        $category = $revenue->saveCategory($company, $user, ['code' => '01', 'name' => 'Produção', 'item_type' => 'product', 'activity_type' => 'Fabricação', 'is_active' => true]);
        $revenue->saveRate($company, $user, $category->id, [
            'fiscal_regime_period_id' => $period->id, 'valid_from' => '2027-01-01', 'valid_until' => '2027-01-31',
            'ibs_rate' => '0', 'cbs_rate' => '1.2345',
        ]);
        $parameters = $resolver->rtcParameters($context, $profile, $category->id);
        $this->assertSame(['ibs_rate' => '0.0000', 'cbs_rate' => '1.2345'], $parameters['rates']);
        $context->issuedAt->setDate(2027, 2, 1);
        try {
            $resolver->rtcParameters($context, $profile, $category->id);
            $this->fail('Não pode reaproveitar alíquotas vencidas.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('category', $exception->errors());
        }
        $rtc->update(['priority' => 1]);
        $this->expectException(ValidationException::class);
        $resolver->resolveRtc($context, $profile);
    }
}
