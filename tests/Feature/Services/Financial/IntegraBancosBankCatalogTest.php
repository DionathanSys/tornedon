<?php

namespace Tests\Feature\Services\Financial;

use App\Filament\Clusters\Financial\Resources\BankAccountConnections\Pages\ListBankAccountConnections;
use App\Filament\Management\Resources\Banks\Pages\EditBank;
use App\Filament\Management\Resources\Banks\Pages\ListBanks;
use App\Models\Bank;
use App\Models\BankAccountConnection;
use App\Models\BillingProvider;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\IntegraBancosIntegration;
use App\Models\IntegraBancosIssuer;
use App\Models\User;
use App\Services\Financial\Banking\IntegraBancosAuthSchema;
use App\Services\Financial\Banking\IntegraBancosBankCatalogService;
use App\Services\Financial\Banking\IntegraBancosProvisioningService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use IntegraBancos\SdkPHP\Crypto;
use Livewire\Livewire;
use Tests\TestCase;

class IntegraBancosBankCatalogTest extends TestCase
{
    use RefreshDatabase;

    private array $document;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->document = require base_path('tests/Fixtures/integrabancos-catalog.php');
        $this->user = User::factory()->create(['is_admin' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('management'));
        Filament::setTenant(null);
    }

    private function synchronize(): void
    {
        Http::fake([IntegraBancosBankCatalogService::DOCUMENTATION_URL => Http::response($this->document)]);
        app(IntegraBancosBankCatalogService::class)->synchronize();
    }

    private function enable(Bank $bank): void
    {
        Livewire::test(EditBank::class, ['record' => $bank->id])->fillForm(['integrabancos_enabled' => true])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($bank->fresh()->supportsIntegraBancosCredentials());
    }

    private function connection(Bank $bank): BankAccountConnection
    {
        $company = Company::factory()->create();
        $this->user->companies()->attach($company, ['role' => 'owner', 'is_active' => true]);
        $integration = IntegraBancosIntegration::create(['environment' => 'sandbox', 'credentials' => [
            'access_token' => 'partner-token', 'access_token_expires_at' => now()->addMinutes(10)->toIso8601String(), 'secret_key' => str_repeat('k', 32),
        ]]);
        $issuer = IntegraBancosIssuer::create(['company_id' => $company->id, 'integra_bancos_integration_id' => $integration->id,
            'status' => 'registered', 'registration' => [], 'credentials' => ['x_api_key' => 'issuer-key']]);
        $account = FinancialAccount::create(['company_id' => $company->id, 'name' => 'Banco', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        return BankAccountConnection::create(['company_id' => $company->id, 'bank_id' => $bank->id, 'financial_account_id' => $account->id,
            'billing_provider_id' => BillingProvider::where('key', 'integrabancos')->sole()->id, 'integra_bancos_issuer_id' => $issuer->id,
            'environment' => 'sandbox', 'status' => 'inactive']);
    }

    public function test_management_synchronizes_existing_banks_without_changing_ids_names_or_other_metadata(): void
    {
        $bradesco = Bank::firstOrCreate(['code' => '237'], ['name' => 'Bradesco local']);
        $bradesco->update(['name' => 'Bradesco local', 'is_active' => false, 'metadata' => ['other_provider' => ['keep' => true]]]);
        $bb = Bank::firstOrCreate(['code' => '001'], ['name' => 'BB local']);
        // The original migration does not seed BB; avoid a duplicate if fixtures change.
        Bank::where('code', '1')->whereKeyNot($bb->id)->delete();
        Http::fake([IntegraBancosBankCatalogService::DOCUMENTATION_URL => Http::response($this->document)]);
        Livewire::test(ListBanks::class)->callAction(TestAction::make('sync_integrabancos')->table())->assertHasNoActionErrors();
        $this->assertSame('Bradesco local', $bradesco->fresh()->name);
        $this->assertFalse($bradesco->fresh()->is_active);
        $this->assertTrue($bradesco->fresh()->metadata['other_provider']['keep']);
        $this->assertFalse($bradesco->fresh()->metadata['integrabancos']['enabled']);
        $this->assertTrue($bradesco->fresh()->metadata['integrabancos']['available']);
        $this->assertArrayHasKey('certificado_senha', $bradesco->fresh()->integraBancosAuthSchema('boleto')['properties']['autenticacao']['properties']);
        $this->assertSame(1, Bank::whereIn('code', ['1', '001'])->count());
        $this->assertSame('001', $bb->fresh()->code);
    }

    public function test_bradesco_is_enabled_in_management_and_its_credentials_are_submitted_in_admin(): void
    {
        $this->synchronize();
        $bank = Bank::where('code', '237')->sole();
        $this->enable($bank);
        $this->assertArrayNotHasKey('auth_overrides', $bank->fresh()->metadata['integrabancos']);
        $connection = $this->connection($bank->fresh());
        Http::fake(['*/credenciais' => Http::response(['sucesso' => true, 'codigo' => 10])]);
        Livewire::test(ListBankAccountConnections::class)->callAction(TestAction::make('credentials_boleto')->table($connection), data: [
            'client_id' => 'bradesco-client', 'client_secret' => 'bradesco-secret',
            'certificado' => UploadedFile::fake()->createWithContent('certificate.pfx', 'bradesco-certificate'), 'certificado_senha' => 'certificate-password',
        ])->assertHasNoActionErrors();
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/cobranca/credenciais')) {
                return false;
            }
            $payload = json_decode((new Crypto)->decrypt($request['payload'], str_repeat('k', 32)), true);

            return $payload['codigo_banco'] === '237' && $payload['autenticacao']['certificado_senha'] === 'certificate-password'
                && $payload['autenticacao']['certificado'] === base64_encode('bradesco-certificate');
        });
        $this->assertSame('accepted', $connection->fresh()->settings['banking_auth']['boleto']['status']);
    }

    public function test_fields_edited_in_management_are_required_and_validated_in_admin(): void
    {
        $this->synchronize();
        $bank = Bank::where('code', '461')->sole();
        $fields = app(IntegraBancosAuthSchema::class)->editorFields($bank->integraBancosAuthSchema('boleto'));
        $fields[] = ['name' => 'agency_code', 'label' => 'Código da agência', 'type' => 'string', 'required' => true, 'file' => false,
            'max_length' => 3, 'pattern' => '^[0-9]{3}$', 'description' => 'Informe três dígitos.'];
        Livewire::test(EditBank::class, ['record' => $bank->id])->fillForm(['integrabancos_enabled' => true, 'auth_fields_boleto' => $fields])
            ->call('save')->assertHasNoFormErrors();
        $this->assertArrayHasKey('agency_code', $bank->fresh()->integraBancosAuthSchema('boleto')['properties']['autenticacao']['properties']);
        $connection = $this->connection($bank->fresh());
        Http::fake(['*/credenciais' => Http::response(['sucesso' => true, 'codigo' => 10])]);
        Livewire::test(ListBankAccountConnections::class)->callAction(TestAction::make('credentials_boleto')->table($connection), data: ['client_secret' => 'secret'])
            ->assertHasActionErrors(['agency_code']);
        Livewire::test(ListBankAccountConnections::class)->callAction(TestAction::make('credentials_boleto')->table($connection), data: ['client_secret' => 'secret', 'agency_code' => 'abc'])
            ->assertHasActionErrors(['agency_code']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/credenciais'));
        try {
            app(IntegraBancosProvisioningService::class)->submitCredentials($connection, 'boleto', ['client_secret' => 'secret']);
            $this->fail('The backend must also enforce the requirements configured in Management.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('agency_code', $exception->errors());
        }
        Livewire::test(ListBankAccountConnections::class)->callAction(TestAction::make('credentials_boleto')->table($connection), data: ['client_secret' => 'secret', 'agency_code' => '123'])
            ->assertHasNoActionErrors();
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/credenciais')) {
                return false;
            }

            return json_decode((new Crypto)->decrypt($request['payload'], str_repeat('k', 32)), true)['autenticacao']['agency_code'] === '123';
        });
    }

    public function test_new_provider_banks_and_optional_fields_do_not_require_php_changes(): void
    {
        $bank = $this->document['banks'][10]; // Banrisul: certificates optional for boleto.
        $bank['data'] = ['id' => 999, 'name' => 'Banco novo', 'status' => 1];
        $this->document['banks'][] = $bank;
        $this->synchronize();
        $bank = Bank::where('code', '999')->sole();
        $this->enable($bank);
        $connection = $this->connection($bank->fresh());
        Http::fake(['*/credenciais' => Http::response(['sucesso' => true, 'codigo' => 10])]);
        Livewire::test(ListBankAccountConnections::class)->callAction(TestAction::make('credentials_boleto')->table($connection), data: ['client_id' => 'id', 'client_secret' => 'secret'])
            ->assertHasNoActionErrors();
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/credenciais')) {
                return false;
            }
            $payload = json_decode((new Crypto)->decrypt($request['payload'], str_repeat('k', 32)), true);

            return $payload['codigo_banco'] === '999' && $payload['autenticacao'] === ['client_id' => 'id', 'client_secret' => 'secret'];
        });
    }

    public function test_sync_preserves_manual_changes_and_missing_banks_and_reports_schema_changes(): void
    {
        $second = $this->document;
        $second['banks'][0]['schemas']['cobranca']['auth']['properties']['autenticacao']['properties']['new_token'] = ['type' => 'string', 'required' => true];
        array_pop($second['banks']);
        Http::fake([IntegraBancosBankCatalogService::DOCUMENTATION_URL => Http::sequence()->push($this->document)->push($second)]);
        $service = app(IntegraBancosBankCatalogService::class);
        $service->synchronize();
        $bank = Bank::where('code', '461')->sole();
        $this->enable($bank);
        $fields = app(IntegraBancosAuthSchema::class)->editorFields($bank->fresh()->integraBancosAuthSchema('boleto'));
        $fields[0]['label'] = 'Minha chave bancária';
        Livewire::test(EditBank::class, ['record' => $bank->id])->fillForm(['auth_fields_boleto' => $fields])->call('save')->assertHasNoFormErrors();
        $result = $service->synchronize();
        $this->assertContains('461', $result['changed']);
        $this->assertTrue($bank->fresh()->metadata['integrabancos']['enabled']);
        $this->assertSame('Minha chave bancária', $bank->fresh()->integraBancosAuthSchema('boleto')['properties']['autenticacao']['properties']['client_secret']['title']);
        $this->assertArrayHasKey('new_token', $bank->fresh()->metadata['integrabancos']['auth_schemas']['boleto']['properties']['autenticacao']['properties']);
        $this->assertNotEmpty(Bank::where('code', '41')->sole()->metadata['integrabancos']['auth_schemas']);
        Livewire::test(ListBanks::class)->callAction(TestAction::make('restore_auth')->table($bank))->assertHasNoActionErrors();
        $this->assertArrayHasKey('new_token', $bank->fresh()->integraBancosAuthSchema('boleto')['properties']['autenticacao']['properties']);
    }

    public function test_invalid_catalog_does_not_change_existing_records(): void
    {
        $bank = Bank::firstOrCreate(['code' => '237'], ['name' => 'Bradesco']);
        $bank->update(['metadata' => ['keep' => true]]);
        $count = Bank::count();
        $this->document['banks'][] = ['data' => ['id' => 'invalid']];
        Http::fake([IntegraBancosBankCatalogService::DOCUMENTATION_URL => Http::response($this->document)]);
        try {
            app(IntegraBancosBankCatalogService::class)->synchronize();
            $this->fail('An invalid catalog must not be imported.');
        } catch (ValidationException) {
            $this->assertSame($count, Bank::count());
            $this->assertSame(['keep' => true], $bank->fresh()->metadata);
        }
    }

    public function test_disabled_bank_cannot_send_credentials_even_through_service(): void
    {
        $this->synchronize();
        $bank = Bank::where('code', '237')->sole();
        $connection = $this->connection($bank);
        Livewire::test(ListBankAccountConnections::class)->assertActionHidden(TestAction::make('credentials_boleto')->table($connection));
        try {
            app(IntegraBancosProvisioningService::class)->submitCredentials($connection, 'boleto', []);
            $this->fail('A bank disabled in Management must not accept credentials.');
        } catch (ValidationException) {
            Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/credenciais'));
        }
    }

    public function test_company_user_cannot_change_management_bank_requirements(): void
    {
        $this->user->update(['is_admin' => false]);
        Livewire::test(ListBanks::class)->assertForbidden();
    }
}
