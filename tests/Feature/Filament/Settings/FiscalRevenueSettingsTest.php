<?php

namespace Tests\Feature\Filament\Settings;

use App\Enum\Tax\TaxRegime;
use App\Filament\Clusters\Settings\Pages\FiscalRevenueSettingsPage;
use App\Models\Company;
use App\Models\FiscalEffectiveRate;
use App\Models\FiscalRegimePeriod;
use App\Models\FiscalRevenueCategory;
use App\Models\User;
use App\Services\Fiscal\FiscalEffectiveRateResolver;
use App\Services\Fiscal\FiscalRegimePeriodService;
use App\Services\Fiscal\FiscalRevenueService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FiscalRevenueSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Company $company;

    private FiscalRegimePeriod $period;

    private FiscalRevenueService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = User::factory()->create();
        $this->company = $this->tenant('12345678000199');
        $this->actingAs($this->actor);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
        $this->service = app(FiscalRevenueService::class);
        $this->period = app(FiscalRegimePeriodService::class)->save($this->company, $this->actor, [
            'valid_from' => '2027-01-01', 'valid_until' => '2027-06-30', 'ibs_cbs_regime' => 'simples_das',
        ]);
    }

    private function tenant(string $number): Company
    {
        $company = Company::create(['name' => 'Loja '.$number, 'document_number' => $number, 'address' => ['state' => 'SC'],
            'created_by' => $this->actor->id, 'is_active' => true]);
        $this->actor->companies()->attach($company, ['role' => 'admin', 'is_active' => true]);
        $company->fiscalProfile()->create(['tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'created_by' => $this->actor->id, 'is_active' => true]);

        return $company;
    }

    private function category(string $code = '01'): FiscalRevenueCategory
    {
        return $this->service->saveCategory($this->company, $this->actor, [
            'code' => $code, 'name' => 'Produtos '.$code, 'item_type' => 'product', 'activity_type' => 'Revenda', 'is_active' => true,
        ]);
    }

    private function january(): array
    {
        return ['fiscal_regime_period_id' => $this->period->id, 'valid_from' => '2027-01-01', 'valid_until' => '2027-01-31',
            'ibs_rate' => '0', 'cbs_rate' => '1,2345'];
    }

    public function test_service_rates_are_manually_confirmed_and_copied_without_reusing_dates(): void
    {
        $page = Livewire::test(FiscalRevenueSettingsPage::class)->call('editCategory')
            ->set('categoryData.code', '001')->set('categoryData.name', 'Manutenção')
            ->set('categoryData.item_type', 'service')->set('categoryData.activity_type', 'Manutenção industrial')
            ->set('categoryData.simples_annex', 'III')->set('categoryData.simples_activity_code', '07')
            ->call('save')->assertHasNoErrors()->assertSee('Sem alíquotas');
        $category = FiscalRevenueCategory::sole();
        $this->assertSame('07', $category->simples_activity_code);
        $page->call('editRate', $category->id);
        foreach ($this->january() as $field => $value) {
            $page->set('rateData.'.$field, $value);
        }
        $page->set('rateData.iss_rate', '2,5')->set('rateData.reference_period', '2026-12')
            ->call('save')->assertHasNoErrors()->assertSee('1,2345%');
        $first = FiscalEffectiveRate::sole();
        $this->assertSame('0.0000', $first->ibs_rate);
        $this->assertNull($first->ibs_city_rate);
        $page->call('editRate', $category->id, $first->id, true)
            ->assertSet('rateData.valid_from', null)->assertSet('rateData.reference_period', null)
            ->set('rateData.fiscal_regime_period_id', $this->period->id)
            ->assertSet('rateData.iss_rate', '2.5000')->set('rateData.cbs_rate', '1.3')
            ->set('rateData.valid_from', '2027-01-31')->set('rateData.valid_until', '2027-02-28')
            ->call('save')->assertHasErrors('rateData.valid_from');
        $this->assertDatabaseCount('fiscal_effective_rates', 1);
        $page->set('rateData.valid_from', '2027-02-01')->call('save')->assertHasNoErrors();
        $resolver = app(FiscalEffectiveRateResolver::class);
        $this->assertSame('1.2345', $resolver->resolve($this->company, $category->id, CarbonImmutable::parse('2027-01-31'))->cbs_rate);
        $this->assertSame('1.3000', $resolver->resolve($this->company, $category->id, CarbonImmutable::parse('2027-02-01'))->cbs_rate);
        $this->assertNull($resolver->resolve($this->company, $category->id, CarbonImmutable::parse('2027-03-01')));
        $page->call('editRate', $category->id, $first->id)->set('rateData.notes', 'Conferido')->call('save')->assertHasNoErrors();
        $this->assertDatabaseHas('audit_entries', ['event' => 'fiscal_effective_rate.updated', 'actor_user_id' => $this->actor->id]);
        $page->call('editCategory', $category->id)->set('categoryData.is_active', false)->call('save')->assertHasNoErrors()->assertSee('Inativo');
        $this->assertNull($resolver->resolve($this->company, $category->id, CarbonImmutable::parse('2027-01-31')));
        $this->assertDatabaseCount('fiscal_effective_rates', 2);
    }

    public static function invalidRates(): array
    {
        return [
            'missing' => [['ibs_rate' => null], 'ibs_rate'],
            'precision' => [['cbs_rate' => '1.23456'], 'cbs_rate'],
            'negative' => [['cbs_rate' => '-1'], 'cbs_rate'],
            'wrong group' => [['ibs_city_rate' => '0.01'], 'ibs_city_rate'],
            'unbounded' => [['valid_until' => null], 'valid_from'],
            'outside' => [['valid_until' => '2027-07-01'], 'valid_from'],
        ];
    }

    #[DataProvider('invalidRates')]
    public function test_rejects_invalid_parameters(array $changes, string $field): void
    {
        try {
            $this->service->saveRate($this->company, $this->actor, $this->category()->id, $changes + $this->january());
            $this->fail('A configuração deveria ser rejeitada.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
            $this->assertDatabaseCount('fiscal_effective_rates', 0);
        }
    }

    public function test_rate_history_prevents_the_parent_regime_from_becoming_incompatible(): void
    {
        $this->service->saveRate($this->company, $this->actor, $this->category()->id, $this->january());
        $this->expectException(ValidationException::class);
        app(FiscalRegimePeriodService::class)->save($this->company, $this->actor, [
            'ibs_cbs_regime' => 'regular', 'valid_from' => '2027-01-01',
        ], $this->period->id);
    }

    public function test_independent_categories_and_mixed_regime(): void
    {
        $category = $this->category();
        $other = $this->category('02');
        $this->service->saveRate($this->company, $this->actor, $category->id, $this->january());
        $this->service->saveRate($this->company, $this->actor, $other->id, ['cbs_rate' => '2'] + $this->january());
        $period = app(FiscalRegimePeriodService::class)->save($this->company, $this->actor, [
            'ibs_cbs_regime' => 'ibs_regular_cbs_das', 'valid_from' => '2027-07-01', 'notes' => 'Sublimite',
        ]);
        $this->service->saveRate($this->company, $this->actor, $category->id, [
            'fiscal_regime_period_id' => $period->id, 'valid_from' => '2027-07-01',
            'ibs_state_rate' => '0.05', 'ibs_city_rate' => '0.05', 'cbs_rate' => '1.1',
        ]);
        $resolver = app(FiscalEffectiveRateResolver::class);
        $july = $resolver->resolve($this->company, $category->id, CarbonImmutable::parse('2027-07-01'));
        $this->assertNull($july->ibs_rate);
        $this->assertSame('0.0500', $july->ibs_state_rate);
        $this->assertSame('2.0000', $resolver->resolve($this->company, $other->id, CarbonImmutable::parse('2027-01-01'))->cbs_rate);
    }

    public function test_cannot_link_another_company_category_even_as_a_member_of_both(): void
    {
        $other = $this->tenant('12345678000299');
        $category = $this->service->saveCategory($other, $this->actor, [
            'code' => '001', 'name' => 'Outra empresa', 'item_type' => 'product', 'activity_type' => 'Revenda', 'is_active' => true,
        ]);
        Livewire::test(FiscalRevenueSettingsPage::class)->assertDontSee('Outra empresa');
        $this->expectException(ModelNotFoundException::class);
        $this->service->saveRate($this->company, $this->actor, $category->id, $this->january());
    }

    public function test_requires_settings_permission(): void
    {
        $this->actor->companies()->updateExistingPivot($this->company->id, ['access_mode' => 'roles']);
        Livewire::test(FiscalRevenueSettingsPage::class)->assertForbidden();
    }
}
