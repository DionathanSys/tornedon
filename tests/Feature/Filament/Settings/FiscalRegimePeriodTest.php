<?php

namespace Tests\Feature\Filament\Settings;

use App\Enum\Tax\IbsCbsRegime;
use App\Enum\Tax\TaxRegime;
use App\Filament\Clusters\Settings\Pages\FiscalProfileSettingsPage;
use App\Models\Company;
use App\Models\User;
use App\Services\Fiscal\FiscalRegimePeriodService;
use App\Services\Fiscal\FiscalRegimeResolver;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class FiscalRegimePeriodTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = User::factory()->create();
        $this->company = $this->makeCompany('12345678000199');
        $this->actingAs($this->actor);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
    }

    private function makeCompany(string $number): Company
    {
        $company = Company::create(['name' => 'Empresa '.$number, 'document_number' => $number, 'address' => ['state' => 'SC'],
            'created_by' => $this->actor->id, 'is_active' => true]);
        $this->actor->companies()->attach($company, ['role' => 'admin', 'is_active' => true]);
        $company->fiscalProfile()->create(['tax_regime' => TaxRegime::SIMPLES_NACIONAL,
            'created_by' => $this->actor->id, 'is_active' => true, 'nfse_nacional_regime_apuracao' => '2']);

        return $company;
    }

    public function test_history_can_close_an_open_period_and_schedule_a_change_without_overwriting_iss(): void
    {
        $page = Livewire::test(FiscalProfileSettingsPage::class)
            ->set('periodData.ibs_cbs_regime', 'simples_das')->set('periodData.valid_from', '2027-01-01')
            ->call('savePeriod')->assertHasNoErrors()->assertSee('01/01/2027');
        $first = $this->company->fiscalProfile->regimePeriods()->sole();
        $page->call('editPeriod', $first->id)->set('periodData.valid_until', '2027-06-30')
            ->call('savePeriod')->assertHasNoErrors()
            ->set('periodData.ibs_cbs_regime', 'regular')->set('periodData.valid_from', '2027-06-30')
            ->call('savePeriod')->assertHasErrors('periodData.valid_from')
            ->set('periodData.valid_from', '2027-07-01')->call('savePeriod')->assertHasNoErrors();

        $resolver = app(FiscalRegimeResolver::class);
        $this->assertNull($resolver->resolve($this->company, CarbonImmutable::parse('2026-12-31')));
        $this->assertSame(IbsCbsRegime::SIMPLES_DAS, $resolver->resolve($this->company, CarbonImmutable::parse('2027-06-30 23:59'))->ibs_cbs_regime);
        $this->assertSame(IbsCbsRegime::REGULAR, $resolver->resolve($this->company, CarbonImmutable::parse('2027-07-01'))->ibs_cbs_regime);
        $this->assertSame('2', $this->company->fiscalProfile->fresh()->nfse_nacional_regime_apuracao);
        $this->assertDatabaseHas('audit_entries', ['event' => 'fiscal_regime_period.updated', 'actor_user_id' => $this->actor->id, 'auditable_id' => $first->id]);
    }

    public function test_mixed_regime_requires_justification_and_cannot_overlap_an_open_period(): void
    {
        Livewire::test(FiscalProfileSettingsPage::class)
            ->set('periodData.ibs_cbs_regime', 'ibs_regular_cbs_das')->set('periodData.valid_from', '2027-01-01')
            ->call('savePeriod')->assertHasErrors('periodData.notes')
            ->set('periodData.notes', 'Sublimite confirmado pela contabilidade')->call('savePeriod')->assertHasNoErrors()
            ->set('periodData.ibs_cbs_regime', 'regular')->set('periodData.valid_from', '2028-01-01')
            ->call('savePeriod')->assertHasErrors('periodData.valid_from');
        $this->assertDatabaseCount('fiscal_regime_periods', 1);
    }

    public function test_non_simples_profile_cannot_register_das(): void
    {
        $this->company->fiscalProfile->update(['tax_regime' => TaxRegime::LUCRO_REAL]);
        $this->expectException(ValidationException::class);
        app(FiscalRegimePeriodService::class)->save($this->company, $this->actor, ['valid_from' => '2027-01-01', 'ibs_cbs_regime' => 'simples_das']);
    }

    public function test_period_from_another_tenant_is_not_resolved_or_editable(): void
    {
        $other = $this->makeCompany('12345678000299');
        $period = app(FiscalRegimePeriodService::class)->save($other, $this->actor, ['valid_from' => '2027-01-01', 'ibs_cbs_regime' => 'regular']);
        $this->assertNull(app(FiscalRegimeResolver::class)->resolve($this->company, CarbonImmutable::parse('2027-01-01')));
        $page = Livewire::test(FiscalProfileSettingsPage::class)->assertDontSee('01/01/2027');
        $this->expectException(ModelNotFoundException::class);
        $page->call('editPeriod', $period->id);
    }

    public function test_managed_member_without_settings_permission_is_denied(): void
    {
        $this->actor->companies()->updateExistingPivot($this->company->id, ['access_mode' => 'roles']);
        Livewire::test(FiscalProfileSettingsPage::class)->assertForbidden();
    }
}
