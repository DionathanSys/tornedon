<?php

namespace Tests\Feature\Filament\Settings;

use App\Filament\Clusters\Settings\Pages\CompanySettings;
use App\Models\Company;
use App\Models\CompanyPreference;
use App\Models\CompanyRole;
use App\Models\CompanyRoleAssignment;
use App\Models\User;
use App\Services\Fiscal\Certificates\DigitalCertificateAccess;
use App\Services\Fiscal\IntegranotasRateLimiter;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\CreatesDigitalCertificates;
use Tests\TestCase;

class CompanyDigitalCertificateTest extends TestCase
{
    use CreatesDigitalCertificates;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->cleanCertificateFixtures();
        parent::tearDown();
    }

    public function test_owner_can_update_certificate_through_dedicated_action_and_action_state_is_cleared(): void
    {
        config(['digital-certificates.enabled' => true, 'digital-certificates.keys.v1' => base64_encode(random_bytes(32)),
            'filesystems.disks.r2.endpoint' => 'https://r2.example.test']);
        Storage::fake('r2');
        Storage::fake('private-uploads');
        $fixture = $this->certificateFixture();
        $company = Company::factory()->create(['document_number' => '12345678000199']);
        $user = User::factory()->create(['password' => Hash::make('login-secret')]);
        $user->companies()->attach($company, ['role' => 'owner', 'is_active' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($company);
        CompanyPreference::set('integranotas.ambiente', 1, $company->id);
        CompanyPreference::set('integranotas.token_producao', 'provider-token', $company->id);
        $this->mock(IntegranotasRateLimiter::class, fn ($mock) => $mock->shouldReceive('run')->andReturnUsing(fn ($t, $b, $k, $cb) => $cb()));
        Http::fake(['*' => Http::response(['sucesso' => true, 'codigo' => 200])]);
        Livewire::test(CompanySettings::class)
            ->assertSee('Certificado Digital')
            ->assertSee('Atualizar certificado digital')
            ->assertSee('no topo desta página')
            ->mountAction('updateDigitalCertificate')
            ->setActionData([
                'environment' => 1,
                'a1' => UploadedFile::fake()->createWithContent('certificate.pfx', $fixture['pfx']),
                'a1_password' => 'test-password',
                'current_password' => 'login-secret',
            ])
            ->callMountedAction()->assertHasNoActionErrors()
            ->assertSet('mountedActions', []);
        $this->assertNotNull($company->fresh()->active_digital_certificate_id);
        Http::assertSentCount(1);
    }

    public function test_legacy_non_owner_cannot_access_digital_certificate_actions_and_tenant_membership_is_mandatory(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create();
        $user->companies()->attach($company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($company);
        $this->assertFalse(app(DigitalCertificateAccess::class)->allows());
        Livewire::test(CompanySettings::class)
            ->assertSee('Certificado Digital')
            ->assertSee('restrita ao proprietário (owner)')
            ->assertDontSee('Nenhum certificado disponível para DF-e')
            ->assertActionHidden('updateDigitalCertificate');
        Filament::setTenant(Company::factory()->create());
        $this->assertFalse(app(DigitalCertificateAccess::class)->allows());
    }

    public function test_certificate_view_permission_does_not_allow_general_company_edit_and_revocation_is_immediate(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create();
        $user->companies()->attach($company, ['role' => 'admin', 'is_active' => true, 'access_mode' => 'roles']);
        $role = CompanyRole::create(['company_id' => $company->id, 'name' => 'Certificate reader', 'permissions' => ['digital_certificate.view' => 'company'], 'panels' => ['admin']]);
        $assignment = CompanyRoleAssignment::create(['company_id' => $company->id, 'user_id' => $user->id,
            'company_role_id' => $role->id, 'granted_by' => $user->id, 'is_active' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($company);
        $this->assertTrue(CompanySettings::canAccess());
        Livewire::test(CompanySettings::class)
            ->assertSee('Seu usuário pode consultar o certificado')
            ->assertActionHidden('updateDigitalCertificate')->call('save')->assertForbidden();
        $component = Livewire::test(CompanySettings::class);
        $assignment->update(['is_active' => false]);
        $this->assertFalse(CompanySettings::canAccess());
        $component->call('save')->assertForbidden();
    }
}
