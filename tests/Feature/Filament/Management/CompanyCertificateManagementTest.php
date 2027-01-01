<?php

namespace Tests\Feature\Filament\Management;

use App\Enum\User\ManagementRole;
use App\Filament\Management\Resources\Companies\CompanyResource;
use App\Filament\Management\Resources\Companies\Pages\CreateCompany;
use App\Filament\Management\Resources\Companies\Pages\EditCompany;
use App\Filament\Management\Resources\Companies\Pages\ListCompanies;
use App\Filament\Management\Resources\Companies\Support\CompanyCertificateOverview;
use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class CompanyCertificateManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00:00'));
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel('management');
        Filament::setTenant(null);
        Http::preventStrayRequests();
    }

    private function certificate(Company $company, array $attributes = [], bool $activate = true): CompanyDigitalCertificate
    {
        $certificate = CompanyDigitalCertificate::create([
            'company_id' => $company->id,
            'uuid' => (string) Str::uuid(),
            'storage_key' => 'SECRET_STORAGE_REFERENCE',
            'encrypted_data_key' => 'SECRET_WRAPPED_KEY',
            'key_version' => 'v1',
            'token_hash' => 'SECRET_TOKEN_HASH',
            'fingerprint_sha256' => str_repeat('a', 64),
            'holder_document' => $company->document_number ?? '12345678000199',
            'holder_name' => 'TITULAR EMPRESA '.$company->id,
            'issuer' => 'AC DE TESTE',
            'valid_from' => now()->subDays(10),
            'valid_until' => now()->addDays(365),
            'status' => 'active',
            'activated_at' => now()->subHour(),
            'integranotas_environment' => 1,
            'integranotas_synced_at' => now()->subHour(),
            ...$attributes,
        ]);
        if ($activate) {
            $company->forceFill(['active_digital_certificate_id' => $certificate->id])->save();
        }

        return $certificate;
    }

    public function test_company_list_shows_validity_and_badges_without_loading_private_material(): void
    {
        $valid = Company::factory()->create(['document_number' => '12345678000199']);
        $this->certificate($valid);
        $expiring = Company::factory()->create(['document_number' => '12345678000270']);
        $this->certificate($expiring, ['valid_until' => now()->addDays(20)]);
        $expired = Company::factory()->create(['document_number' => '12345678000350']);
        $this->certificate($expired, ['valid_until' => now()->subDay()]);
        $missing = Company::factory()->create(['document_number' => '12345678000430']);

        Storage::shouldReceive('disk')->never();
        Livewire::test(ListCompanies::class)
            ->assertCanSeeTableRecords([$valid, $expiring, $expired, $missing])
            ->assertSee('Certificado A1')->assertSee('Validade do A1')
            ->assertSee('Válido')->assertSee('Vencido')->assertSee('Vence em até 60 dias')
            ->assertSee('Sem certificado ativo')
            ->assertDontSee('SECRET_STORAGE_REFERENCE')->assertDontSee('SECRET_WRAPPED_KEY')
            ->assertDontSee('SECRET_TOKEN_HASH')
            ->sortTable('activeDigitalCertificate.valid_until', 'asc')
            ->assertCanSeeTableRecords([$missing, $expired, $expiring, $valid], inOrder: true);
        Http::assertNothingSent();

        $record = CompanyResource::getEloquentQuery()->findOrFail($valid->id);
        $this->assertTrue($record->relationLoaded('activeDigitalCertificate'));
        $this->assertArrayNotHasKey('encrypted_data_key', $record->activeDigitalCertificate->getAttributes());
        $this->assertArrayNotHasKey('token_hash', $record->activeDigitalCertificate->getAttributes());
    }

    public function test_filters_select_the_correct_validity_window_and_pending_operations(): void
    {
        $valid = Company::factory()->create();
        $this->certificate($valid, ['valid_until' => now()->addDays(61)]);
        $expiring = Company::factory()->create();
        $this->certificate($expiring, ['valid_until' => now()->addDays(60)]);
        $expired = Company::factory()->create();
        $this->certificate($expired, ['valid_until' => now()]);
        $future = Company::factory()->create();
        $this->certificate($future, ['valid_from' => now()->addDay()]);
        $missing = Company::factory()->create();
        $pending = Company::factory()->create();
        $this->certificate($pending, ['status' => 'reconciliation_required'], activate: false);

        $all = collect([$valid, $expiring, $expired, $future, $missing, $pending]);
        $page = Livewire::test(ListCompanies::class);
        foreach (['valid' => [$valid], 'expiring' => [$expiring], 'expired' => [$expired],
            'future' => [$future], 'missing' => [$missing, $pending], 'pending' => [$pending]] as $filter => $expected) {
            $page->filterTable('digital_certificate_status', $filter)
                ->assertCanSeeTableRecords($expected)
                ->assertCanNotSeeTableRecords($all->reject(fn ($company) => in_array($company->id, array_map(fn ($record) => $record->id, $expected))));
        }
    }

    public function test_company_edit_shows_active_certificate_and_pending_attempt_separately(): void
    {
        $company = Company::factory()->create(['document_number' => '12345678000199']);
        $active = $this->certificate($company);
        $this->certificate($company, ['status' => 'reconciliation_required', 'holder_name' => 'PENDING HOLDER'], activate: false);
        $this->certificate($company, ['status' => 'failed', 'holder_name' => 'FAILED HOLDER'], activate: false);
        $other = Company::factory()->create();
        $this->certificate($other, ['holder_name' => 'OTHER COMPANY HOLDER']);

        Storage::shouldReceive('disk')->never();
        Livewire::test(EditCompany::class, ['record' => (string) $company->id])
            ->assertSee('Certificado digital A1')
            ->assertSee($active->holder_name)->assertSee('AC DE TESTE')
            ->assertSee('01/01/2028')
            ->assertSee('Resultado remoto incerto')->assertSee('Rejeitado')
            ->assertSee('envio confirmado em')
            ->assertDontSee('PENDING HOLDER')->assertDontSee('FAILED HOLDER')
            ->assertDontSee('OTHER COMPANY HOLDER')
            ->assertDontSee('SECRET_STORAGE_REFERENCE')->assertDontSee('SECRET_WRAPPED_KEY')
            ->assertDontSee('SECRET_TOKEN_HASH');
        $this->assertSame($active->id, $company->fresh()->active_digital_certificate_id);
        Http::assertNothingSent();
    }

    public function test_migration_without_remote_send_is_not_presented_as_synchronized(): void
    {
        $company = Company::factory()->create();
        $this->certificate($company, ['integranotas_synced_at' => null, 'integranotas_environment' => null]);
        Livewire::test(EditCompany::class, ['record' => (string) $company->id])
            ->assertSee('Sem registro de envio confirmado')
            ->assertDontSee('Produção — envio confirmado em');
    }

    public function test_active_pointer_cannot_expose_another_company_certificate(): void
    {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $otherCertificate = $this->certificate($other, ['holder_name' => 'FOREIGN HOLDER']);
        $company->forceFill(['active_digital_certificate_id' => $otherCertificate->id])->save();

        $record = CompanyResource::getEloquentQuery()->findOrFail($company->id);
        $this->assertNull($record->activeDigitalCertificate);
        $this->assertSame('missing', CompanyCertificateOverview::status($record));
        Livewire::test(EditCompany::class, ['record' => (string) $company->id])
            ->assertSee('Sem certificado ativo')->assertDontSee('FOREIGN HOLDER');
    }

    public function test_management_admin_can_monitor_metadata_without_tenant_membership(): void
    {
        $admin = User::factory()->create(['is_admin' => false, 'management_role' => ManagementRole::MANAGEMENT_ADMIN]);
        $company = Company::factory()->create();
        $certificate = $this->certificate($company);
        $this->actingAs($admin);
        $this->get(CompanyResource::getUrl('edit', ['record' => $company]))->assertOk()->assertSee($certificate->holder_name);
    }

    public function test_regular_user_cannot_access_management_certificate_metadata(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'management_role' => null]);
        $company = Company::factory()->create();
        $this->certificate($company);
        $this->actingAs($user);
        $this->get(CompanyResource::getUrl('index'))->assertForbidden();
        $this->get(CompanyResource::getUrl('edit', ['record' => $company]))->assertForbidden();
    }

    public function test_create_page_does_not_show_certificate_summary_before_company_exists(): void
    {
        Livewire::test(CreateCompany::class)->assertDontSee('Acompanhamento do certificado usado no DF-e');
    }
}
