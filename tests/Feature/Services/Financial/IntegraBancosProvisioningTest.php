<?php

namespace Tests\Feature\Services\Financial;

use App\Filament\Clusters\Financial\Resources\BankAccountConnections\BankAccountConnectionResource;
use App\Filament\Clusters\Financial\Resources\BankAccountConnections\Pages\ListBankAccountConnections;
use App\Filament\Management\Resources\IntegraBancosIntegrations\Pages\ListIntegraBancosIntegrations;
use App\Filament\Management\Resources\IntegraBancosIssuers\Pages\ListIntegraBancosIssuers;
use App\Jobs\ProcessBankSlipWebhookJob;
use App\Models\Bank;
use App\Models\BankAccountConnection;
use App\Models\BankSlip;
use App\Models\BillingProvider;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\IntegraBancosIntegration;
use App\Models\IntegraBancosIssuer;
use App\Models\Partner;
use App\Models\User;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Services\Financial\Banking\IntegraBancosProvisioningService;
use App\Services\Financial\Banking\Providers\IntegraBancosOAuthClient;
use App\Services\Financial\Banking\Providers\IntegraBancosSdkTransport;
use App\Services\Financial\Banking\Providers\IntegraBancosTokenManager;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use IntegraBancos\SdkPHP\Boleto;
use IntegraBancos\SdkPHP\Crypto;
use Livewire\Livewire;
use Tests\TestCase;

class IntegraBancosProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private IntegraBancosIntegration $integration;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $catalog = require base_path('tests/Fixtures/integrabancos-catalog.php');
        foreach ($catalog['banks'] as $entry) {
            $bank = Bank::firstOrCreate(['code' => (string) $entry['data']['id']], ['name' => $entry['data']['name'], 'is_active' => true]);
            $bank->update(['metadata' => ['integrabancos' => ['enabled' => true, 'available' => true, 'provider_code' => (string) $entry['data']['id'],
                'auth_schemas' => ['boleto' => $entry['schemas']['cobranca']['auth'], 'pix' => $entry['schemas']['pix']['auth']]]]]);
        }
        $this->user = User::factory()->create(['is_admin' => true]);
        $this->company = Company::factory()->create(['document_number' => '12345678000188']);
        $this->user->companies()->attach($this->company, ['role' => 'owner', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('management'));
        Filament::setTenant(null);
        $this->integration = IntegraBancosIntegration::create(['environment' => 'sandbox', 'credentials' => [
            'client_id' => 'partner', 'client_secret' => 'partner-secret', 'username' => 'partner@example.com', 'password' => 'partner-password',
            'secret_key' => str_repeat('k', 32), 'access_token' => 'partner-token', 'access_token_expires_at' => now()->addMinutes(10)->toIso8601String(),
        ]]);
    }

    private function issuer(array $attributes = []): IntegraBancosIssuer
    {
        return IntegraBancosIssuer::create([...[
            'company_id' => $this->company->id, 'integra_bancos_integration_id' => $this->integration->id,
            'registration' => ['nome' => 'Empresa Exemplo', 'razao' => 'Empresa Exemplo LTDA', 'telefone' => '11999999999', 'email' => 'empresa@example.com',
                'rua' => 'Rua Exemplo', 'numero' => '10', 'bairro' => 'Centro', 'codigo_municipio' => '3550308', 'nome_municipio' => 'São Paulo', 'uf' => 'SP', 'cep' => '01001000'],
            'credentials' => ['webhook_token' => 'webhook-secret'], 'status' => 'pending',
        ], ...$attributes]);
    }

    private function connection(IntegraBancosIssuer $issuer, string $bankCode = '461'): BankAccountConnection
    {
        $bank = Bank::firstOrCreate(['code' => $bankCode], ['name' => 'Banco '.$bankCode, 'is_active' => true]);
        $account = FinancialAccount::create(['company_id' => $issuer->company_id, 'name' => 'Banco', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);

        return BankAccountConnection::create([
            'company_id' => $issuer->company_id, 'bank_id' => $bank->id, 'financial_account_id' => $account->id,
            'billing_provider_id' => BillingProvider::where('key', 'integrabancos')->firstOrFail()->id,
            'integra_bancos_issuer_id' => $issuer->id, 'environment' => $issuer->integration->environment, 'status' => 'inactive',
        ]);
    }

    public function test_management_creates_integration_and_keeps_secrets_out_of_edit_form(): void
    {
        Livewire::test(ListIntegraBancosIntegrations::class)->callAction(TestAction::make('create')->table(), data: [
            'environment' => 'production', 'credential_client_id' => 'prod-client', 'credential_client_secret' => 'prod-secret',
            'credential_username' => 'prod@example.com', 'credential_password' => 'prod-password', 'credential_secret_key' => str_repeat('p', 32),
        ])->assertHasNoActionErrors();
        $record = IntegraBancosIntegration::where('environment', 'production')->sole();
        $this->assertSame('prod-secret', $record->credentials['client_secret']);
        $this->assertStringNotContainsString('prod-secret', DB::table($record->getTable())->where('id', $record->id)->value('credentials'));
        $this->assertArrayNotHasKey('credentials', $record->toArray());
        $page = Livewire::test(ListIntegraBancosIntegrations::class)->mountAction(TestAction::make('edit')->table($record));
        $this->assertStringNotContainsString('prod-secret', json_encode($page->get('mountedActions')));
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('prod-secret', $record->fresh()->credentials['client_secret']);
    }

    public function test_management_creates_and_registers_issuer_with_company_document_and_webhook(): void
    {
        $registration = $this->issuer()->registration;
        IntegraBancosIssuer::query()->delete();
        Livewire::test(ListIntegraBancosIssuers::class)->callAction(TestAction::make('create')->table(), data: [
            'company_id' => $this->company->id, 'integra_bancos_integration_id' => $this->integration->id, 'registration' => $registration,
        ])->assertHasNoActionErrors();
        $issuer = IntegraBancosIssuer::sole();
        Http::fake(['*/api/v1/emitente' => Http::response(['sucesso' => true, 'codigo' => 10, 'token' => 'issuer-api-key'])]);
        Livewire::test(ListIntegraBancosIssuers::class)->callAction(TestAction::make('register')->table($issuer))->assertHasNoActionErrors();
        $this->assertSame('registered', $issuer->fresh()->status);
        $this->assertSame('issuer-api-key', $issuer->fresh()->credentials['x_api_key']);
        Http::assertSent(fn ($request) => $request->url() === 'https://hom-api.integrabancos.com.br/api/v1/emitente'
            && $request->hasHeader('Authorization', 'Bearer partner-token') && ! $request->hasHeader('x-api-key')
            && $request['cnpj'] === $this->company->document_number
            && $request['webhook_url'] === route('webhook.integrabancos-issuer', $issuer)
            && filled($request['webhook_headers'][0]['valor']));
    }

    public function test_uncertain_issuer_registration_cannot_be_blindly_repeated(): void
    {
        $issuer = $this->issuer();
        Http::fake(fn () => throw new ConnectionException('Timeout'));
        try {
            app(IntegraBancosProvisioningService::class)->register($issuer);
            $this->fail('A timeout must be reported.');
        } catch (ValidationException) {
            $this->assertSame('uncertain', $issuer->fresh()->status);
        }
        Http::fake();
        try {
            app(IntegraBancosProvisioningService::class)->register($issuer);
            $this->fail('An uncertain registration must not be repeated.');
        } catch (ValidationException) {
            Http::assertNothingSent();
        }
    }

    public function test_oauth_refresh_uses_only_refresh_token_and_shared_tokens_are_used_by_connections(): void
    {
        $this->integration->update(['credentials' => [...$this->integration->credentials, 'access_token_expires_at' => now()->subMinute()->toIso8601String(), 'refresh_token' => 'refresh-only']]);
        Http::fake(['*/oauth/token' => Http::response(['access_token' => 'renewed', 'refresh_token' => 'rotated', 'expires_in' => 900])]);
        $issuer = $this->issuer(['credentials' => ['x_api_key' => 'issuer-key'], 'status' => 'registered']);
        $a = $this->connection($issuer);
        $b = $this->connection($issuer, '756');
        $manager = app(IntegraBancosTokenManager::class);
        $this->assertSame('renewed', $manager->token($a));
        $this->assertSame('renewed', $manager->token($b));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->data() === ['grant_type' => 'refresh_token', 'refresh_token' => 'refresh-only']);
        $this->assertSame('rotated', $this->integration->fresh()->credentials['refresh_token']);
        ProvisioningFakeSdk::$config = [];
        app(IntegraBancosSdkTransport::class)->call($a, ProvisioningFakeSdk::class, 'query', []);
        $this->assertSame('issuer-key', ProvisioningFakeSdk::$config['x_api_key']);
        $this->assertSame('renewed', ProvisioningFakeSdk::$config['access_token']);
        $this->assertSame(str_repeat('k', 32), ProvisioningFakeSdk::$config['secret_key']);
    }

    public function test_refresh_does_not_require_client_credentials_and_identity_changes_invalidate_tokens(): void
    {
        Http::fake(['*/oauth/token' => Http::response(['access_token' => 'new'])]);
        $this->assertSame('new', app(IntegraBancosOAuthClient::class)->request([], 'refresh', false)['access_token']);
        $this->integration->update(['credentials' => [...$this->integration->credentials, 'username' => 'another@example.com', 'refresh_token' => 'old-refresh']]);
        $credentials = $this->integration->fresh()->credentials;
        $this->assertArrayNotHasKey('access_token', $credentials);
        $this->assertArrayNotHasKey('refresh_token', $credentials);
        $this->assertArrayNotHasKey('access_token_expires_at', $credentials);
    }

    public function test_admin_creates_connection_using_existing_catalog_and_rejects_duplicate(): void
    {
        $issuer = $this->issuer(['credentials' => ['x_api_key' => 'issuer-key'], 'status' => 'registered']);
        $bank = Bank::firstOrCreate(['code' => '756'], ['name' => 'Sicoob', 'is_active' => true]);
        $account = FinancialAccount::create(['company_id' => $this->company->id, 'name' => 'Sicoob', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $data = ['integra_bancos_issuer_id' => $issuer->id, 'bank_id' => $bank->id, 'financial_account_id' => $account->id,
            'status' => 'inactive', 'settings' => ['cobranca' => '{}', 'pix' => '{}', 'webhook_amount_mode' => 'unknown']];
        Livewire::test(ListBankAccountConnections::class)->callAction(TestAction::make('create')->table(), data: $data)->assertHasNoActionErrors();
        $connection = BankAccountConnection::sole();
        $this->assertSame($this->company->id, $connection->company_id);
        $this->assertSame($bank->id, $connection->bank_id);
        $this->assertNull($connection->credentials);
        Livewire::test(ListBankAccountConnections::class)->callAction(TestAction::make('edit')->table($connection), data: ['status' => 'active'])->assertHasNoActionErrors();
        $this->assertSame('active', $connection->fresh()->status);
        Livewire::test(ListBankAccountConnections::class)->callAction(TestAction::make('edit')->table($connection), data: ['status' => 'suspended'])->assertHasNoActionErrors();
        $this->assertSame('suspended', $connection->fresh()->status);
        Livewire::test(ListBankAccountConnections::class)->callAction(TestAction::make('create')->table(), data: $data)->assertHasActionErrors(['bank_id']);
        $this->assertSame(1, BankAccountConnection::count());
    }

    public function test_banking_credentials_are_encrypted_sent_by_modality_and_not_persisted(): void
    {
        $issuer = $this->issuer(['credentials' => ['x_api_key' => 'issuer-key'], 'status' => 'registered']);
        $connection = $this->connection($issuer, '756');
        Http::fake(['*/credenciais' => Http::response(['sucesso' => true, 'codigo' => 10])]);
        $service = app(IntegraBancosProvisioningService::class);
        $service->submitCredentials($connection, 'boleto', [
            'client_id' => 'bank-client', 'certificado_chave_publica' => UploadedFile::fake()->createWithContent('certificate.pem', 'public-certificate'),
            'certificado_chave_privada' => UploadedFile::fake()->createWithContent('private.key', 'private-certificate'),
        ]);
        Http::assertSent(function ($request) {
            $payload = json_decode((new Crypto)->decrypt($request['payload'], str_repeat('k', 32)), true);

            return $request->url() === 'https://hom-api.integrabancos.com.br/api/v1/cobranca/credenciais'
                && $request->hasHeader('x-api-key', 'issuer-key') && $payload['codigo_banco'] === '756'
                && $payload['autenticacao']['certificado_chave_privada'] === base64_encode('private-certificate')
                && ! isset($request['autenticacao']);
        });
        $this->assertSame('accepted', $connection->fresh()->settings['banking_auth']['boleto']['status']);
        $this->assertStringNotContainsString('bank-client', json_encode(DB::table('bank_account_connections')->first()));
        $this->assertNull($connection->fresh()->credentials);
        $this->assertArrayNotHasKey('pix', $connection->fresh()->settings['banking_auth']);
    }

    public function test_admin_credential_action_works_and_provider_rejection_does_not_expose_secrets(): void
    {
        $issuer = $this->issuer(['credentials' => ['x_api_key' => 'issuer-key'], 'status' => 'registered']);
        $connection = $this->connection($issuer);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        Http::fake(['*/credenciais' => Http::sequence()->push(['sucesso' => true, 'codigo' => 10])
            ->push(['sucesso' => false, 'codigo' => 16, 'mensagem' => 'bank-secret'], 400)]);
        Livewire::test(ListBankAccountConnections::class)->callAction(TestAction::make('credentials_pix')->table($connection), data: ['client_secret' => 'bank-secret'])->assertHasNoActionErrors();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/pix/credenciais'));
        try {
            app(IntegraBancosProvisioningService::class)->submitCredentials($connection, 'pix', ['client_secret' => 'bank-secret']);
            $this->fail('Provider rejection must be reported.');
        } catch (ValidationException $exception) {
            $this->assertStringNotContainsString('bank-secret', json_encode($exception->errors()));
            $this->assertSame('rejected', $connection->fresh()->settings['banking_auth']['pix']['status']);
        }
    }

    public function test_permissions_and_cross_company_links_are_enforced(): void
    {
        $other = Company::factory()->create();
        $foreignIssuer = $this->issuer(['company_id' => $other->id, 'status' => 'registered', 'credentials' => ['x_api_key' => 'foreign-key']]);
        $foreign = $this->connection($foreignIssuer);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $this->assertFalse(Gate::allows('update', $foreign));
        Livewire::test(ListBankAccountConnections::class)->assertCanNotSeeTableRecords([$foreign]);
        try {
            BankAccountConnectionResource::prepare(['integra_bancos_issuer_id' => $foreignIssuer->id, 'financial_account_id' => $foreign->financial_account_id, 'status' => 'active']);
            $this->fail('A foreign issuer must not be accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('integra_bancos_issuer_id', $exception->errors());
        }
        $this->user->companyAccesses()->create(['company_id' => $this->company->id, 'panels' => ['admin' => true], 'permissions' => ['financial_accounts.access'], 'navigation' => []]);
        $this->assertFalse(Gate::allows('viewAny', BankAccountConnection::class));
        Livewire::test(ListBankAccountConnections::class)->assertForbidden();
    }

    public function test_issuer_webhook_test_works_before_bank_registration_and_validates_authentication(): void
    {
        $issuer = $this->issuer();
        $key = str_repeat('k', 32);
        $iv = random_bytes(16);
        $cipher = openssl_encrypt((string) time(), 'aes-128-cbc', $key, OPENSSL_RAW_DATA, $iv);
        $body = ['evento' => 'TESTE', 'cnpj_cpf' => $this->company->document_number,
            'assinatura' => base64_encode($iv.hash_hmac('sha256', $cipher, $key, true).$cipher)];
        $url = route('webhook.integrabancos-issuer', $issuer);
        $this->postJson($url, $body)->assertUnauthorized();
        $this->postJson($url, $body, ['X-Webhook-Token' => 'webhook-secret'])->assertOk()->assertJson(['ok' => true]);
        $body['cnpj_cpf'] = '11111111000111';
        $this->postJson($url, $body, ['X-Webhook-Token' => 'webhook-secret'])->assertUnauthorized();
    }

    public function test_all_nine_banks_send_their_required_credentials_to_each_modality(): void
    {
        $issuer = $this->issuer(['credentials' => ['x_api_key' => 'issuer-key'], 'status' => 'registered']);
        Http::fake(['*/credenciais' => Http::response(['sucesso' => true, 'codigo' => 10])]);
        $service = app(IntegraBancosProvisioningService::class);
        foreach (['461', '1', '403', '364', '77', '341', '33', '756', '748'] as $code) {
            $connection = $this->connection($issuer, $code);
            foreach (['boleto', 'pix'] as $modality) {
                $fields = $service->fields($connection, $modality);
                $data = [];
                foreach ($fields as $field) {
                    $data[$field] = in_array($field, ['certificado', 'certificado_chave_publica', 'certificado_chave_privada']) ? base64_encode('bank-certificate') : 'bank-value';
                }
                $service->submitCredentials($connection, $modality, $data);
                $this->assertSame('accepted', $connection->fresh()->settings['banking_auth'][$modality]['status']);
            }
        }
        Http::assertSentCount(18);
    }

    public function test_certificate_uploads_work_in_admin_action_without_persisting_credentials(): void
    {
        $issuer = $this->issuer(['credentials' => ['x_api_key' => 'issuer-key'], 'status' => 'registered']);
        $connection = $this->connection($issuer, '756');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        Http::fake(['*/credenciais' => Http::response(['sucesso' => true, 'codigo' => 10])]);
        Livewire::test(ListBankAccountConnections::class)->callAction(TestAction::make('credentials_boleto')->table($connection), data: [
            'client_id' => 'bank-client',
            'certificado_chave_publica' => UploadedFile::fake()->createWithContent('certificate.pem', 'public-certificate'),
            'certificado_chave_privada' => UploadedFile::fake()->createWithContent('private.key', 'private-certificate'),
        ])->assertHasNoActionErrors();
        Http::assertSentCount(1);
        $this->assertSame('accepted', $connection->fresh()->settings['banking_auth']['boleto']['status']);
        $this->assertNull($connection->fresh()->credentials);
    }

    public function test_sdk_operations_keep_payload_crypto_and_retry_one_http_401_with_shared_oauth(): void
    {
        $issuer = $this->issuer(['credentials' => ['x_api_key' => 'issuer-key'], 'status' => 'registered']);
        $connection = $this->connection($issuer);
        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'new-token', 'refresh_token' => 'new-refresh', 'expires_in' => 900]),
            '*/cobranca' => Http::sequence()->push(['message' => 'Unauthenticated.'], 401)->push(['sucesso' => true, 'codigo' => 4]),
        ]);
        $result = app(IntegraBancosSdkTransport::class)->call($connection, Boleto::class, 'gerarBoleto', [
            'identificacao' => 'CHARGE-1', 'codigo_banco' => '461', 'pagamento' => ['valor' => '10.00', 'data_vencimento' => '2027-01-01'], 'pagador' => ['cpf' => '12345678901'],
        ]);
        $this->assertTrue($result['sucesso']);
        Http::assertSentCount(3);
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/cobranca')) {
                return false;
            }
            $body = json_decode((new Crypto)->decrypt($request['payload'], str_repeat('k', 32)), true);

            return $request->hasHeader('Authorization', 'Bearer new-token') && $request->hasHeader('x-api-key', 'issuer-key')
                && $body['identificacao'] === 'CHARGE-1' && $request['hash'] === hash('sha256', 'CHARGE-1|12345678901|10|2027-01-01');
        });
    }

    public function test_server_error_after_issuer_creation_is_uncertain_and_is_not_retried(): void
    {
        $issuer = $this->issuer();
        Http::fake(['*/emitente' => Http::response(['sucesso' => false, 'codigo' => 17], 500)]);
        Livewire::test(ListIntegraBancosIssuers::class)->callAction(TestAction::make('register')->table($issuer));
        $this->assertSame('uncertain', $issuer->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_registered_issuer_updates_with_its_own_api_key_and_no_document_change(): void
    {
        $issuer = $this->issuer(['credentials' => ['x_api_key' => 'issuer-key', 'webhook_token' => 'webhook-secret'], 'status' => 'registered']);
        Http::fake(['*/emitente' => Http::response(['sucesso' => true, 'codigo' => 10])]);
        Livewire::test(ListIntegraBancosIssuers::class)->callAction(TestAction::make('synchronize')->table($issuer))->assertHasNoActionErrors();
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request->hasHeader('x-api-key', 'issuer-key')
            && ! isset($request['cnpj']) && ! isset($request['cpf']) && $request['webhook_headers'][0]['valor'] === 'webhook-secret');
    }

    public function test_issuer_webhook_routes_to_its_charge_and_keeps_existing_event_processing(): void
    {
        Queue::fake();
        $issuer = $this->issuer(['credentials' => ['x_api_key' => 'issuer-key', 'webhook_token' => 'webhook-secret'], 'status' => 'registered']);
        $connection = $this->connection($issuer);
        $customer = Partner::create(['name' => 'Cliente', 'document_type' => 'CPF', 'document_number' => '12345678901', 'created_by' => $this->user->id]);
        $customer->companies()->attach($this->company, ['is_active' => true, 'type' => '["customer"]']);
        $title = app(AccountReceivableService::class)->create(['company_id' => $this->company->id, 'customer_id' => $customer->id,
            'due_date' => '2027-01-01', 'due_amount' => 10, 'payment_method' => 'boleto'], $this->user->id);
        $slip = BankSlip::create(['company_id' => $this->company->id, 'account_receivable_installment_id' => $title->installments()->sole()->id,
            'bank_account_connection_id' => $connection->id, 'financial_account_id' => $connection->financial_account_id,
            'status' => 'processing', 'provider_identification' => 'CHARGE-1', 'amount' => 10, 'due_date' => '2027-01-01']);
        $key = str_repeat('k', 32);
        $iv = random_bytes(16);
        $cipher = openssl_encrypt((string) time(), 'aes-128-cbc', $key, OPENSSL_RAW_DATA, $iv);
        $payload = ['evento' => 'GERACAO', 'identificacao' => 'CHARGE-1', 'cnpj_cpf' => $this->company->document_number,
            'status' => ['codigo' => 2], 'assinatura' => base64_encode($iv.hash_hmac('sha256', $cipher, $key, true).$cipher)];
        $this->postJson(route('webhook.integrabancos-issuer', $issuer), $payload, ['X-Webhook-Token' => 'webhook-secret'])->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseHas('bank_slip_events', ['bank_slip_id' => $slip->id, 'company_id' => $this->company->id, 'bank_account_connection_id' => $connection->id]);
        Queue::assertPushed(ProcessBankSlipWebhookJob::class);
    }
}

class ProvisioningFakeSdk
{
    public static array $config;

    public function __construct(array $config)
    {
        self::$config = $config;
    }

    public function query(array $payload): array
    {
        return ['sucesso' => true, 'codigo' => 10];
    }
}
