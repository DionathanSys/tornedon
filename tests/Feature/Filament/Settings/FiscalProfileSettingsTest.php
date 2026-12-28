<?php

namespace Tests\Feature\Filament\Settings;

use App\Enum\FiscalDocument\OperationNature;
use App\Enum\Tax\TaxRegime;
use App\Filament\Clusters\Settings\Pages\FiscalProfileSettingsPage;
use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class FiscalProfileSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_saving_profile_hides_legacy_cfop_fields_and_preserves_existing_rules(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $company = Company::create([
            'name' => 'Empresa perfil fiscal',
            'document_number' => '12345678000199',
            'address' => ['state' => 'SC'],
            'created_by' => $user->id,
            'is_active' => true,
        ]);
        $user->companies()->attach($company, ['role' => 'admin', 'is_active' => true]);
        $rules = [
            OperationNature::VENDA_DENTRO_ESTADO->value => [
                'default_cfop' => '5102',
                'custom_manufacturing_cfop' => '5101',
                'exceptions' => ['2710' => '5405'],
            ],
        ];
        $profile = $company->fiscalProfile()->create([
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL,
            'cfop_rules' => $rules,
            'created_by' => $user->id,
            'is_active' => true,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($company);

        Livewire::test(FiscalProfileSettingsPage::class)
            ->assertDontSee('Regras de CFOP por Operação')
            ->set('data.cnae_principal', '4520-0/01')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('4520-0/01', $profile->fresh()->cnae_principal);
        $this->assertSame($rules, $profile->fresh()->cfop_rules);
    }

    public function test_unified_nfse_section_loads_and_saves_shared_national_and_legacy_settings(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $company = Company::create([
            'name' => 'Empresa NFS-e Nacional',
            'document_number' => '12345678000199',
            'address' => ['state' => 'SC'],
            'created_by' => $user->id,
            'is_active' => true,
        ]);
        $user->companies()->attach($company, ['role' => 'admin', 'is_active' => true]);
        $settings = [
            'iss_rate_default' => 5.0,
            'iss_withheld_default' => true,
            'allow_unconditional_discount_nfse' => true,
            'nfse_special_tax_regime' => '6',
            'nfse_nacional_regime_apuracao' => '2',
            'nfse_nacional_cst_default' => '06',
            'default_service_code' => '14.01',
            'service_cnae_code' => '6201500',
            'default_nbs_code' => '123456789',
            'default_municipal_tax_code' => '140101',
            'default_service_city_code' => '4204202',
            'default_nfse_additional_information' => 'Texto padrão da empresa.',
        ];
        $profile = $company->fiscalProfile()->create($settings + [
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL,
            'created_by' => $user->id,
            'is_active' => true,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($company);

        $page = Livewire::test(FiscalProfileSettingsPage::class)
            ->assertSee('NFS-e Nacional')
            ->assertDontSee('NFS-e / ISS');
        foreach ($settings as $field => $value) {
            $page->assertSet('data.'.$field, $value);
        }

        $page->set('data.iss_rate_default', 3.5)
            ->set('data.default_nfse_additional_information', 'Texto atualizado.')
            ->call('save')
            ->assertHasNoErrors();

        $settings['iss_rate_default'] = 3.5;
        $settings['default_nfse_additional_information'] = 'Texto atualizado.';
        $profile->refresh();
        foreach ($settings as $field => $value) {
            $this->assertSame($value, $profile->{$field}, $field);
        }
    }
}
