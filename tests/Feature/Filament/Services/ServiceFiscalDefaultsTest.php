<?php

namespace Tests\Feature\Filament\Services;

use App\Enum\Tax\TaxRegime;
use App\Filament\Clusters\Sales\Resources\Services\Pages\CreateService;
use App\Filament\Clusters\Sales\Resources\Services\Pages\EditService;
use App\Filament\Mobile\Resources\Services\Pages\CreateService as MobileCreateService;
use App\Filament\Mobile\Resources\Services\Pages\EditService as MobileEditService;
use App\Models\Company;
use App\Models\Service;
use App\Models\User;
use App\Services\FiscalDocumentItem\FiscalDocumentItemResolverService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServiceFiscalDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->company = Company::create([
            'name' => 'Empresa de serviços', 'address' => ['state' => 'SP'],
            'created_by' => $this->user->id, 'is_active' => true,
        ]);
        $this->user->companies()->attach($this->company, ['role' => 'admin', 'is_active' => true]);
        $this->company->fiscalProfile()->create([
            'tax_regime' => TaxRegime::SIMPLES_NACIONAL, 'is_active' => true,
            'default_service_code' => '140101', 'service_cnae_code' => '6201500',
            'default_municipal_tax_code' => '999999', 'default_nbs_code' => '123456789',
        ]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
    }

    public static function panels(): array
    {
        return [
            'admin' => ['admin', CreateService::class, EditService::class],
            'mobile' => ['mobile', MobileCreateService::class, MobileEditService::class],
        ];
    }

    #[DataProvider('panels')]
    public function test_new_service_receives_editable_defaults_and_keeps_its_own_values(string $panel, string $create, string $edit): void
    {
        Filament::setCurrentPanel($panel);
        Livewire::test($create)
            ->assertSet('data.municipal_tax_code', '140101')
            ->assertSet('data.cnae_code', '6201500')
            ->fillForm([
                'name' => 'Serviço personalizado', 'price' => 100, 'cost' => 0,
                'is_active' => true, 'requires_approval' => false,
                'municipal_tax_code' => '140102', 'cnae_code' => '4321500',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $service = Service::where('company_id', $this->company->id)->sole();
        $this->assertSame('140102', $service->municipal_tax_code);
        $this->assertSame('4321500', $service->cnae_code);
        $this->company->fiscalProfile()->update(['default_service_code' => '010101', 'service_cnae_code' => '8599604']);

        Livewire::test($edit, ['record' => $service->getRouteKey()])
            ->assertSet('data.municipal_tax_code', '140102')
            ->assertSet('data.cnae_code', '4321500');
    }

    #[DataProvider('panels')]
    public function test_editing_an_existing_service_does_not_fill_missing_codes_from_the_profile(string $panel, string $create, string $edit): void
    {
        $service = $this->service();
        Filament::setCurrentPanel($panel);

        Livewire::test($edit, ['record' => $service->getRouteKey()])
            ->assertSet('data.municipal_tax_code', null)
            ->assertSet('data.cnae_code', null)
            ->fillForm(['name' => 'Nome atualizado'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($service->fresh()->municipal_tax_code);
        $this->assertNull($service->fresh()->cnae_code);
    }

    public function test_fiscal_item_resolution_does_not_use_profile_lc_or_cnae(): void
    {
        $service = $this->service();
        $source = app(FiscalDocumentItemResolverService::class)->resolveForService($service->id, $this->company->id);

        $this->assertNull($source->serviceCode);
        $this->assertNull($source->cnaeCode);
        $this->assertSame('123456789', $source->nbsCode);
    }

    private function service(): Service
    {
        return Service::create([
            'company_id' => $this->company->id, 'service_code' => 'S1', 'name' => 'Serviço existente',
            'price' => 100, 'cost' => 0, 'is_active' => true, 'requires_approval' => false,
            'created_by' => $this->user->id, 'municipal_tax_code' => null, 'cnae_code' => null,
        ]);
    }
}
