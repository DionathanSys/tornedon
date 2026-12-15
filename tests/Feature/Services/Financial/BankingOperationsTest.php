<?php

namespace Tests\Feature\Services\Financial;

use App\Filament\Clusters\Financial\Resources\AccountReceivableInstallmentPayments\Pages\ListAccountReceivableInstallmentPayments;
use App\Filament\Clusters\Financial\Resources\BankingEvents\BankingEventResource;
use App\Filament\Clusters\Financial\Resources\BankingEvents\Pages\ListBankingEvents;
use App\Filament\Clusters\Financial\Resources\BankSlips\Pages\ListBankSlips;
use App\Filament\Clusters\Financial\Resources\PixCharges\Pages\ListPixCharges;
use App\Jobs\CancelBankSlipJob;
use App\Jobs\CancelPixChargeJob;
use App\Jobs\ProcessBankingEventJob;
use App\Jobs\QueryBankSlipJob;
use App\Jobs\QueryPixChargeJob;
use App\Jobs\RegisterBankSlipJob;
use App\Jobs\RegisterPixChargeJob;
use App\Jobs\UpdateBankSlipJob;
use App\Models\Bank;
use App\Models\BankAccountConnection;
use App\Models\BankingEvent;
use App\Models\BankSlip;
use App\Models\BankSlipEvent;
use App\Models\BillingProvider;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\Partner;
use App\Models\PixCharge;
use App\Models\User;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Services\Company\CompanyOperationalResetService;
use App\Services\Financial\Banking\BankChargeLifecycleService;
use App\Services\Financial\Banking\BankingEventService;
use App\Services\Financial\Banking\BankingOperationService;
use App\Services\Financial\Banking\BankingResolutionService;
use App\Services\Financial\Banking\BankSlipProviderRegistry;
use App\Services\Financial\Banking\BankSlipWebhookService;
use App\Services\Financial\Banking\DTO\BankSlipProviderResult;
use App\Services\Financial\Banking\Providers\IntegraBancosAuthenticationException;
use App\Services\Financial\Banking\Providers\IntegraBancosClientInterface;
use App\Services\Financial\Banking\Providers\IntegraBancosOAuthClient;
use App\Services\Financial\Banking\Providers\IntegraBancosPayloadBuilder;
use App\Services\Financial\Banking\Providers\IntegraBancosResponse;
use App\Services\Financial\Banking\Providers\IntegraBancosSdkTransport;
use App\Services\Financial\Banking\Providers\IntegraBancosTokenManager;
use App\Services\Financial\CashMovementService;
use App\Services\Financial\IgnoreFinancialInstallmentsService;
use App\Services\Financial\Pix\PixProviderRegistry;
use App\Services\Financial\Pix\Providers\IntegraBancosPixClientInterface;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BankingOperationsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private BankAccountConnection $connection;

    private BankSlip $slip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->company = Company::factory()->create(['document_number' => '12345678000188']);
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $bank = Bank::firstOrCreate(['code' => '461'], ['name' => 'Asaas']);
        $account = FinancialAccount::create(['company_id' => $this->company->id, 'name' => 'Banco', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);
        $this->connection = BankAccountConnection::create([
            'company_id' => $this->company->id, 'financial_account_id' => $account->id, 'bank_id' => $bank->id,
            'billing_provider_id' => BillingProvider::where('key', 'integrabancos')->firstOrFail()->id,
            'environment' => 'sandbox', 'status' => 'active',
            'credentials' => ['access_token' => 'test', 'secret_key' => str_repeat('k', 32), 'x_api_key' => 'test-api-key'],
        ]);
        $category = FinancialCategory::create(['company_id' => $this->company->id, 'name' => 'Receitas', 'is_active' => true, 'allow_receivable' => true, 'allow_cash_movement' => true]);
        $customer = Partner::create(['name' => 'Cliente', 'document_type' => 'CPF', 'document_number' => '12345678901', 'created_by' => $this->user->id]);
        $customer->companies()->attach($this->company, ['is_active' => true, 'type' => '["customer"]']);
        $service = app(AccountReceivableService::class);
        $receivable = $service->create([
            'company_id' => $this->company->id, 'customer_id' => $customer->id, 'due_date' => '2026-10-01',
            'due_amount' => 100, 'payment_method' => 'boleto', 'financial_category_id' => $category->id,
        ], $this->user->id);
        $this->assertNotNull($receivable, $service->getMessageUser());
        $this->slip = BankSlip::create([
            'company_id' => $this->company->id, 'account_receivable_installment_id' => $receivable->installments()->sole()->id,
            'bank_account_connection_id' => $this->connection->id, 'financial_account_id' => $account->id,
            'status' => 'pending_registration', 'provider_identification' => 'PHASE2-001', 'amount' => 100, 'due_date' => '2026-10-01',
        ]);
    }

    public function test_active_bank_charge_blocks_counterparty_and_ignoring(): void
    {
        $installment = $this->slip->installment;
        $account = $installment->accountReceivable;
        $service = app(AccountReceivableService::class);
        $this->assertNull($service->update($account, ['manual_counterparty_name' => 'Outro pagador', 'counterparty_change_reason' => 'Correção do pagador'], $this->user->id));
        $this->assertArrayHasKey('customer_id', $service->getErrors());
        $this->user->companyAccesses()->create(['company_id' => $this->company->id,
            'permissions' => ['account_receivables.access', 'account_receivables.change_status_without_movement'], 'panels' => ['admin' => true], 'navigation' => []]);
        try {
            app(IgnoreFinancialInstallmentsService::class)->change(new Collection([$account]), true, 'Anterior ao corte', $this->user, $this->company, 'admin');
            $this->fail('Cobrança ativa deve impedir desconsideração.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
        $this->assertNull($installment->fresh()->ignored_at);
        $this->assertSame('2026-10-01', $installment->fresh()->due_date->toDateString());
        $this->assertSame('pending_registration', $this->slip->fresh()->status->value);
    }

    private function observe(array $body, string $operation = 'query', string $source = 'query', BankSlip|PixCharge|null $charge = null): BankingEvent
    {
        $result = new BankSlipProviderResult(
            successful: IntegraBancosResponse::accepted($body), retryable: false, httpStatus: 0,
            statusCode: IntegraBancosResponse::status($body), payload: $body,
            responseCode: IntegraBancosResponse::code($body),
            operationId: isset($body['evento_id']) ? (string) $body['evento_id'] : null,
        );

        return app(BankingEventService::class)->observe($charge ?? $this->slip, $result, $operation, $source);
    }

    public function test_pix_query_uses_paid_amount_and_requires_explicit_resolution_of_the_difference(): void
    {
        $charge = $this->pix();
        $body = $this->paid();
        $body['dados']['valor_pago'] = 99.14;
        $event = $this->observe($body, charge: $charge);

        $this->assertSame('needs_review', $charge->fresh()->status->value);
        $this->assertSame('needs_review', $event->status);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);

        app(BankingResolutionService::class)->confirmPayment($event, $this->company->id, $this->user, [
            'amount' => 99.14, 'discount_amount' => 0.86, 'payment_date' => '2026-10-01',
            'reason' => 'Diferença concedida como desconto após conferência do Pix recebido.',
        ]);

        $payment = $charge->installment->payments()->sole();
        $this->assertSame(99.14, (float) $payment->amount);
        $this->assertSame(0.86, (float) $payment->discount_amount);
        $this->assertSame(0.0, $charge->installment->fresh()->balance_amount);
        $this->assertSame('paid', $charge->fresh()->status->value);
        $this->assertSame('resolved', $event->fresh()->status);

        $this->observe($body, charge: $charge);
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
    }

    public function test_pix_query_does_not_use_nominal_amount_when_reported_paid_amount_is_zero(): void
    {
        $charge = $this->pix();
        $body = $this->paid();
        $body['dados']['valor_pago'] = 0;

        $event = $this->observe($body, charge: $charge);

        $this->assertSame('needs_review', $event->status);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
    }

    private function paid(): array
    {
        return ['sucesso' => true, 'codigo' => 10, 'dados' => ['valor' => 100, 'data_pagamento' => '01/10/2026', 'status' => ['codigo' => 3]]];
    }

    public static function incorrectReceiptTypes(): array
    {
        return ['boleto' => [false], 'pix' => [true]];
    }

    #[DataProvider('incorrectReceiptTypes')]
    public function test_incorrect_bank_receipt_is_reversed_and_new_observations_require_explicit_resolution(bool $pix): void
    {
        $charge = $pix ? $this->pix() : $this->slip;
        $original = $this->observe($this->paid(), charge: $charge);
        $payment = $charge->installment->payments()->sole();
        $service = app(BankingResolutionService::class);
        $service->reverseIncorrectPayment($payment, $this->company->id, $this->user, '2026-10-02', 'Provedor informou pagamento que não ocorreu.');

        $this->assertSame(100.0, (float) $payment->fresh()->returned_amount);
        $this->assertNotNull($payment->fresh()->bank_confirmed_at);
        $this->assertSame('processed', $original->fresh()->status);
        $this->assertSame(100.0, (float) $charge->installment->fresh()->balance_amount);
        $this->assertSame(0.0, (float) $charge->installment->accountReceivable->fresh()->paid_amount);
        $this->assertSame('needs_review', $charge->fresh()->status->value);
        $this->assertDatabaseHas('cash_movements', ['direction' => 'outflow', 'amount' => 10000, 'transaction_date' => '2026-10-02 00:00:00']);
        $this->assertDatabaseHas('banking_events', ['operation' => 'incorrect_payment_reversal', 'status' => 'resolved']);

        // Identical retry remains deduplicated; a different observation cannot silently restore the receipt.
        $this->observe($this->paid(), charge: $charge);
        $body = $this->paid();
        $body['dados']['data_pagamento'] = '03/10/2026';
        $this->assertSame('needs_review', $this->observe($body, charge: $charge)->status);
        $body['valor'] = 100;
        $body['data_hora'] = '2026-10-03 12:00:00';
        $event = $this->observe($body, source: 'webhook', charge: $charge);
        $this->assertSame('needs_review', $event->status);
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertSame(100.0, (float) $charge->installment->fresh()->balance_amount);

        $service->confirmPayment($event, $this->company->id, $this->user, [
            'amount' => 100, 'payment_date' => '2026-10-03', 'reason' => 'Novo pagamento efetivamente confirmado no extrato.',
        ]);
        $this->assertSame(0.0, (float) $charge->installment->fresh()->balance_amount);
        $this->assertDatabaseCount('account_receivable_installment_payments', 2);
    }

    public function test_incorrect_receipt_reversal_cannot_be_repeated(): void
    {
        $this->observe($this->paid());
        $payment = $this->slip->installment->payments()->sole();
        $service = app(BankingResolutionService::class);
        $service->reverseIncorrectPayment($payment, $this->company->id, $this->user, '2026-10-02', 'Pagamento não ocorreu de fato.');
        try {
            $service->reverseIncorrectPayment($payment, $this->company->id, $this->user, '2026-10-02', 'Pagamento não ocorreu de fato.');
            $this->fail('Deve rejeitar estorno repetido.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('cash_movements', 2);
            $this->assertDatabaseCount('banking_events', 2);
        }
    }

    public function test_incorrect_receipt_reversal_rejects_another_tenant(): void
    {
        $this->observe($this->paid());
        $payment = $this->slip->installment->payments()->sole();
        try {
            app(BankingResolutionService::class)->reverseIncorrectPayment($payment, Company::factory()->create()->id,
                $this->user, '2026-10-02', 'Pagamento não ocorreu de fato.');
            $this->fail('Deve rejeitar empresa divergente.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertSame(0.0, (float) $payment->fresh()->returned_amount);
            $this->assertDatabaseCount('cash_movements', 1);
        }
    }

    public function test_incorrect_receipt_reversal_is_available_in_the_receipts_table(): void
    {
        $this->observe($this->paid());
        $payment = $this->slip->installment->payments()->sole();
        Livewire::test(ListAccountReceivableInstallmentPayments::class)
            ->callTableAction('delete_payment', $payment, data: [
                'reversal_date' => '2026-10-02', 'reason' => 'Confirmação indevida informada pelo provedor.',
            ])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Recebimento indevido estornado. Cobrança em revisão.');

        $this->assertSame(100.0, (float) $payment->fresh()->returned_amount);
        $this->assertDatabaseCount('cash_movements', 2);
    }

    public function test_incorrect_receipt_reversal_rejects_revoked_financial_access(): void
    {
        $this->observe($this->paid());
        $payment = $this->slip->installment->payments()->sole();
        $this->user->companyAccesses()->create(['company_id' => $this->company->id, 'permissions' => [], 'panels' => [], 'navigation' => []]);
        try {
            app(BankingResolutionService::class)->reverseIncorrectPayment($payment, $this->company->id,
                $this->user, '2026-10-02', 'Pagamento não ocorreu de fato.');
            $this->fail('Deve rejeitar acesso revogado.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertSame(0.0, (float) $payment->fresh()->returned_amount);
            $this->assertDatabaseCount('cash_movements', 1);
        }
    }

    public function test_incorrect_receipt_reversal_rolls_back_when_cash_reversal_fails(): void
    {
        $this->observe($this->paid());
        $payment = $this->slip->installment->payments()->sole();
        $cash = Mockery::mock(CashMovementService::class);
        $cash->shouldReceive('reverseForReceivablePayment')->once()->andReturnNull();
        $cash->shouldReceive('getMessageUser')->once()->andReturn('Falha ao estornar movimento.');
        app()->instance(CashMovementService::class, $cash);

        try {
            app(BankingResolutionService::class)->reverseIncorrectPayment($payment, $this->company->id,
                $this->user, '2026-10-02', 'Pagamento não ocorreu de fato.');
            $this->fail('Deve rejeitar falha no estorno financeiro.');
        } catch (ValidationException) {
            $this->assertSame(0.0, (float) $payment->fresh()->returned_amount);
            $this->assertSame(0.0, (float) $this->slip->installment->fresh()->balance_amount);
            $this->assertSame('paid', $this->slip->fresh()->status->value);
            $this->assertDatabaseCount('cash_movements', 1);
            $this->assertDatabaseCount('banking_events', 1);
        }
    }

    public function test_accepted_registration_is_processing_not_registered_and_freezes_payload(): void
    {
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('generate')->once()->andReturn(['sucesso' => true, 'codigo' => 4]);
        app()->instance(IntegraBancosClientInterface::class, $client);
        (new RegisterBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $charge = $this->slip->fresh();
        $this->assertSame('processing', $charge->status->value);
        $this->assertNull($charge->registered_at);
        $this->assertNull($charge->provider_status_code);
        $this->assertSame('4', $charge->provider_response_code);
        $this->assertSame('100.00', data_get($charge->request_snapshot, 'pagamento.valor'));
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_boleto_registration_uses_balance_and_due_date_at_reservation(): void
    {
        $service = app(AccountReceivableService::class);
        $this->assertNotNull($service->registerInstallmentPayment($this->slip->installment, 20, '2026-10-01', [
            'financial_account_id' => $this->slip->financial_account_id,
        ]), $service->getMessageUser());
        $this->assertNotNull($service->updateInstallment($this->slip->installment, ['due_date' => '2026-10-10']));
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('generate')->once()->with(Mockery::on(fn (array $payload): bool => $payload['pagamento']['valor'] === '80.00' && $payload['pagamento']['data_vencimento'] === '2026-10-10'
        ))->andReturn(['sucesso' => true, 'codigo' => 4, '_http_status' => 200]);
        app()->instance(IntegraBancosClientInterface::class, $client);

        (new RegisterBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $charge = $this->slip->fresh();
        $this->assertSame(80.0, (float) $charge->amount);
        $this->assertSame('2026-10-10', $charge->due_date->toDateString());
        $this->assertSame('80.00', $charge->request_snapshot['pagamento']['valor']);
        $this->assertNotNull($charge->request_sent_at);
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
    }

    public function test_boleto_payload_is_frozen_before_external_io(): void
    {
        $operations = app(BankingOperationService::class);
        $this->assertTrue($operations->beginRegistration($this->slip));
        $snapshot = $this->slip->fresh()->request_snapshot;
        $this->assertNotNull($snapshot);

        // Simulate a change between committing the reservation and calling the provider.
        $this->slip->installment->accountReceivable->customer->update(['name' => 'Nome alterado após reserva']);
        $this->connection->update(['settings' => ['cobranca' => ['pagamento' => ['descricao' => 'Nova configuração']]]]);
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('generate')->once()->with($snapshot)->andReturn(['sucesso' => true, 'codigo' => 4]);
        app()->instance(IntegraBancosClientInterface::class, $client);

        app(BankSlipProviderRegistry::class)->resolve($this->connection)->register($this->slip->fresh());

        $this->assertSame($snapshot, $this->slip->fresh()->request_snapshot);
        $this->assertFalse($operations->beginRegistration($this->slip));
    }

    public function test_boleto_paid_before_execution_is_not_sent(): void
    {
        $service = app(AccountReceivableService::class);
        $this->assertNotNull($service->registerInstallmentPayment($this->slip->installment, 100, '2026-10-01', [
            'financial_account_id' => $this->slip->financial_account_id,
        ]), $service->getMessageUser());
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldNotReceive('generate');
        app()->instance(IntegraBancosClientInterface::class, $client);

        (new RegisterBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $this->assertSame('needs_review', $this->slip->fresh()->status->value);
        $this->assertNull($this->slip->fresh()->request_sent_at);
        $this->assertNull($this->slip->fresh()->request_snapshot);
    }

    public function test_boleto_validation_failure_is_recorded_before_reserving_a_send(): void
    {
        $this->slip->installment->accountReceivable->customer->update(['document_number' => '']);
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldNotReceive('generate');
        app()->instance(IntegraBancosClientInterface::class, $client);

        (new RegisterBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $charge = $this->slip->fresh();
        $this->assertSame('registration_failed', $charge->status->value);
        $this->assertSame('LOCAL_VALIDATION', $charge->provider_response_code);
        $this->assertNull($charge->request_sent_at);
        $this->assertNull($charge->request_snapshot);
        $this->assertArrayHasKey('pagador.cpf', BankingEvent::where('bank_slip_id', $charge->id)->sole()->payload['errors']);
    }

    public function test_legacy_reserved_boleto_without_snapshot_cannot_be_sent_again(): void
    {
        $this->slip->update(['status' => 'registration_failed', 'request_sent_at' => now(), 'request_snapshot' => null]);

        $this->assertFalse(app(BankingOperationService::class)->beginRegistration($this->slip));
        $this->assertSame('uncertain', $this->slip->fresh()->status->value);
        $this->assertNull($this->slip->fresh()->request_snapshot);
    }

    public function test_missing_legacy_snapshot_is_not_proof_of_a_safe_manual_retry(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'registration_failed', 'request_sent_at' => now(), 'request_snapshot' => null]);
        try {
            app(BankingOperationService::class)->retryRegistration($this->slip, $this->company->id, $this->user,
                'Tentativa antiga sem snapshot não comprova falha local.');
            $this->fail('Ausência de snapshot não comprova ausência no banco.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('charge', $exception->errors());
        }
        $this->assertNotNull($this->slip->fresh()->request_sent_at);
        Queue::assertNotPushed(RegisterBankSlipJob::class);
    }

    public function test_boleto_preflight_rejects_changed_method_or_company(): void
    {
        $this->slip->installment->update(['payment_method' => 'pix']);
        $this->assertFalse(app(BankingOperationService::class)->beginRegistration($this->slip));
        $this->assertNull($this->slip->fresh()->request_sent_at);

        $this->slip->update(['status' => 'pending_registration']);
        $this->slip->installment->update(['payment_method' => 'boleto', 'company_id' => Company::factory()->create()->id]);
        $this->assertFalse(app(BankingOperationService::class)->beginRegistration($this->slip));
        $this->assertSame('needs_review', $this->slip->fresh()->status->value);
        $this->assertNull($this->slip->fresh()->request_sent_at);
    }

    public static function uncertainBoletoResponses(): array
    {
        return [
            'invalid bank json' => [['sucesso' => false, 'codigo' => 15, '_http_status' => 200]],
            'bank timeout' => [['sucesso' => false, 'codigo' => 17, '_http_status' => 408]],
            'unreadable bank error' => [['sucesso' => false, 'codigo' => 18, '_http_status' => 200]],
            'uncatalogued error' => [['sucesso' => false, 'codigo' => 99, '_http_status' => 200]],
            'rate limited' => [['sucesso' => false, '_http_status' => 429]],
            'contradictory server error' => [['sucesso' => true, 'codigo' => 10, '_http_status' => 503]],
            'pending envelope on server failure' => [['sucesso' => false, 'codigo' => 4, '_http_status' => 503]],
        ];
    }

    #[DataProvider('uncertainBoletoResponses')]
    public function test_uncertain_boleto_responses_do_not_allow_a_second_send(array $response): void
    {
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('generate')->once()->andReturn($response);
        app()->instance(IntegraBancosClientInterface::class, $client);
        $job = new RegisterBankSlipJob($this->slip->id);

        try {
            $job->handle(app(BankSlipProviderRegistry::class));
            $this->fail('Resultado incerto deve ser recuperado por consulta.');
        } catch (\RuntimeException) {
            $this->assertSame('uncertain', $this->slip->fresh()->status->value);
            $this->assertSame('uncertain', $this->slip->fresh()->operation_status);
        }
        $job->handle(app(BankSlipProviderRegistry::class));
        $event = BankingEvent::where('bank_slip_id', $this->slip->id)->where('source', 'request')->sole();
        $this->assertSame($response['_http_status'], $event->payload['http_status']);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_boleto_query_persists_normalized_documents_from_supported_aliases(): void
    {
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('query')->once()->andReturn([
            'sucesso' => true, 'codigo' => 10, '_http_status' => 200,
            'data' => ['status' => ['codigo' => 2], 'pdf_url' => 'https://bank.test/boleto.pdf',
                'linhaDigitavel' => '123456789', 'barcode' => '987654321'],
        ]);
        app()->instance(IntegraBancosClientInterface::class, $client);

        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $charge = $this->slip->fresh();
        $this->assertSame('registered', $charge->status->value);
        $this->assertSame('https://bank.test/boleto.pdf', $charge->getRawOriginal('pdf_url'));
        $this->assertSame('123456789', $charge->digitable_line);
        $this->assertSame('987654321', $charge->barcode);
    }

    public function test_bank_rejection_over_http_200_is_not_a_successful_registration(): void
    {
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('generate')->once()->andReturn([
            'sucesso' => false, 'codigo' => 16, '_http_status' => 200,
            'detalhes' => [['codigo' => 400, 'mensagem' => 'Data de vencimento incorreta.']],
        ]);
        app()->instance(IntegraBancosClientInterface::class, $client);

        (new RegisterBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $this->assertSame('registration_failed', $this->slip->fresh()->status->value);
        $this->assertStringContainsString('Data de vencimento incorreta', $this->slip->fresh()->last_error);
        $event = BankingEvent::where('bank_slip_id', $this->slip->id)->where('source', 'request')->sole();
        $this->assertSame(200, $event->payload['http_status']);
        $this->assertFalse($event->payload['successful']);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_generation_rejection_of_registered_boleto_requires_review_instead_of_staying_payable(): void
    {
        $this->slip->update(['status' => 'registered', 'registered_at' => now()]);
        $event = $this->observe(['status' => ['codigo' => 9], 'detalhes' => [
            ['codigo' => 400, 'mensagem' => 'Registro rejeitado pelo banco.'],
        ]], 'GERACAO', 'webhook');

        $this->assertSame('needs_review', $event->status);
        $this->assertSame('needs_review', $this->slip->fresh()->status->value);
        $this->assertSame('failed', $this->slip->fresh()->operation_status);
    }

    public function test_rejected_update_preserves_confirmed_data_and_allows_a_corrected_instruction(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'registered']);
        $service = app(AccountReceivableService::class);
        $this->assertNotNull($service->updateInstallment($this->slip->installment, ['due_date' => '2026-10-05']));
        $operations = app(BankingOperationService::class);
        $operations->requestUpdate($this->slip, $this->company->id, $this->user, 'Ajuste do vencimento solicitado pelo cliente.');
        $event = $this->observe(['sucesso' => false, 'codigo' => 16,
            'detalhes' => [['codigo' => 400, 'mensagem' => 'Alteração recusada.']],
        ], 'update', 'request');

        $charge = $this->slip->fresh();
        $this->assertSame('processed', $event->status);
        $this->assertSame('registered', $charge->status->value);
        $this->assertSame('failed', $charge->operation_status);
        $this->assertSame('2026-10-01', $charge->due_date->toDateString());
        $this->assertSame('2026-10-05', $charge->pending_update['data_vencimento']);
        app(UniqueLock::class)->release(new UpdateBankSlipJob($charge->id));
        $operations->requestUpdate($charge, $this->company->id, $this->user, 'Nova instrução após correção do vencimento.');
        $this->assertSame('ready', $charge->fresh()->operation_status);
        Queue::assertPushed(UpdateBankSlipJob::class, 2);
    }

    public function test_rejected_cancellation_keeps_boleto_registered_without_settling_the_debt(): void
    {
        $this->slip->update(['status' => 'cancel_pending', 'operation_kind' => 'cancel', 'operation_status' => 'ready']);
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('cancel')->once()->andReturn(['sucesso' => false, 'codigo' => 16, '_http_status' => 200,
            'detalhes' => [['codigo' => 400, 'mensagem' => 'Cancelamento não permitido.']],
        ]);
        app()->instance(IntegraBancosClientInterface::class, $client);

        (new CancelBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $this->assertSame('registered', $this->slip->fresh()->status->value);
        $this->assertSame('failed', $this->slip->fresh()->operation_status);
        $this->assertNull($this->slip->fresh()->canceled_at);
        $this->assertSame(100.0, $this->slip->installment->fresh()->balance_amount);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_late_rejection_does_not_regress_a_paid_boleto(): void
    {
        $this->observe($this->paid());
        $event = $this->observe(['status' => ['codigo' => 9], 'detalhes' => [
            ['codigo' => 400, 'mensagem' => 'Rejeição antiga.'],
        ]], 'GERACAO', 'webhook');

        $this->assertSame('needs_review', $event->status);
        $this->assertSame('paid', $this->slip->fresh()->status->value);
        $this->assertSame(0.0, $this->slip->installment->fresh()->balance_amount);
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_timeout_does_not_resend_and_can_be_recovered_by_query(): void
    {
        Queue::fake();
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('generate')->once()->andThrow(new \RuntimeException('Timeout após envio'));
        $client->shouldReceive('query')->once()->andReturn(['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 2]]]);
        app()->instance(IntegraBancosClientInterface::class, $client);
        try {
            (new RegisterBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
            $this->fail('O timeout deveria provocar recuperação por consulta.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Timeout', $exception->getMessage());
        }
        $this->assertSame('uncertain', $this->slip->fresh()->status->value);
        (new RegisterBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        Queue::assertNotPushed(QueryBankSlipJob::class);
        app(BankingOperationService::class)->query($this->slip->fresh());
        Queue::assertPushed(QueryBankSlipJob::class);
        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('registered', $this->slip->fresh()->status->value);
    }

    public function test_root_code_three_is_duplicate_resource_not_paid(): void
    {
        $this->observe(['sucesso' => false, 'codigo' => 3], 'register', 'request');
        $this->assertSame('processing', $this->slip->fresh()->status->value);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
    }

    public function test_cancellation_is_pending_until_charge_confirmation_even_after_event_processed(): void
    {
        $this->slip->update(['status' => 'cancel_pending']);
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('cancel')->once()->andReturn(['sucesso' => true, 'codigo' => 4, 'evento_id' => 'operation-15']);
        $client->shouldReceive('queryEvent')->once()->with(['codigo_banco' => '461', 'identificacao' => 'PHASE2-001', 'evento_id' => 'operation-15'])
            ->andReturn(['sucesso' => true, 'codigo' => 10, 'dados' => ['tipo' => 'Cancelamento', 'status' => ['codigo' => 5]]]);
        $client->shouldReceive('query')->once()->andReturn(['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 2]]]);
        app()->instance(IntegraBancosClientInterface::class, $client);
        (new CancelBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('cancel_pending', $this->slip->fresh()->status->value);
        $this->assertSame('pending', $this->slip->fresh()->operation_status);
        $this->assertNull($this->slip->fresh()->canceled_at);
        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('cancel_pending', $this->slip->fresh()->status->value);
        $this->observe(['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 4]]]);
        $this->assertSame('canceled', $this->slip->fresh()->status->value);
    }

    public function test_query_recovers_payment_on_bank_date_and_old_generation_does_not_regress_paid(): void
    {
        $event = $this->observe($this->paid());
        $same = $this->observe($this->paid());
        $this->assertSame($event->id, $same->id);
        $payment = $this->slip->installment->payments()->sole();
        $this->assertSame('2026-10-01', $payment->payment_date->toDateString());
        $this->assertSame($event->id, $payment->banking_event_id);
        $this->observe(['sucesso' => true, 'status' => ['codigo' => 2], 'data_hora' => '2026-09-20 12:00:00'], 'GERACAO', 'webhook');
        $this->assertSame('paid', $this->slip->fresh()->status->value);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_paid_response_without_date_does_not_invent_a_financial_date(): void
    {
        $body = $this->paid();
        unset($body['dados']['data_pagamento']);
        $event = $this->observe($body);
        $this->assertSame('needs_review', $event->status);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
        $this->observe(['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 2]]]);
        $this->assertSame('needs_review', $this->slip->fresh()->status->value);
    }

    public function test_bank_total_with_interest_is_reviewed_then_resolved_with_composition(): void
    {
        $this->slip->update(['request_snapshot' => ['pagamento' => ['mora' => ['valor' => '10.00']]]]);
        $body = $this->paid();
        $body['dados']['valor_pago'] = 110;
        $event = $this->observe($body);
        $this->assertSame('needs_review', $event->status);
        app(BankingResolutionService::class)->confirmPayment($event, $this->company->id, $this->user, [
            'amount' => 110, 'interest_amount' => 10, 'payment_date' => '2026-10-01',
            'reason' => 'Comprovante confirma principal de 100 e juros de 10.',
        ]);
        $payment = $this->slip->installment->payments()->sole();
        $this->assertSame(110.0, $payment->amount);
        $this->assertSame(10.0, $payment->interest_amount);
        $this->assertSame(0.0, $payment->installment->balance_amount);
        $this->assertSame('resolved', $event->fresh()->status);
    }

    public function test_explicit_manual_receipt_link_does_not_create_another_cash_movement(): void
    {
        $service = app(AccountReceivableService::class);
        $payment = $service->registerInstallmentPayment($this->slip->installment, 100, '2026-10-01', ['financial_account_id' => $this->slip->financial_account_id]);
        $this->assertNotNull($payment, $service->getMessageUser());
        $event = $this->observe($this->paid());
        $this->assertSame('needs_review', $event->status);
        app(BankingResolutionService::class)->confirmPayment($event, $this->company->id, $this->user, [
            'payment_id' => $payment->id, 'amount' => 100, 'payment_date' => '2026-10-01', 'reason' => 'Comprovante e extrato identificam esta baixa manual.',
        ]);
        $this->assertSame($this->slip->id, $payment->fresh()->bank_slip_id);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_bank_return_preserves_receipt_and_posts_exactly_one_reversal(): void
    {
        $this->observe($this->paid());
        $payment = $this->slip->installment->payments()->sole();
        $event = $this->observe(['sucesso' => true, 'status' => ['codigo' => 7], 'data_hora' => '2026-10-02 12:00:00'], 'ATUALIZACAO', 'webhook');
        $this->assertSame('needs_review', $event->status);
        $this->assertDatabaseCount('cash_movements', 1);
        app(BankingResolutionService::class)->confirmReturn($event, $this->company->id, $this->user, $payment->id, '2026-10-02', 'Devolução integral confirmada no extrato bancário.');
        $this->assertSame(100.0, $payment->fresh()->returned_amount);
        $this->assertSame(100.0, $this->slip->installment->fresh()->balance_amount);
        $this->assertSame('payment_returned', $this->slip->fresh()->status->value);
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
        app(BankingEventService::class)->process($event->fresh());
        $this->assertDatabaseCount('cash_movements', 2);
        $newPayment = app(AccountReceivableService::class)->registerInstallmentPayment($this->slip->installment, 100, '2026-10-03', ['financial_account_id' => $this->slip->financial_account_id]);
        $this->assertNotNull($newPayment);
        $this->assertSame(0.0, $this->slip->installment->fresh()->balance_amount);
        $this->expectException(ValidationException::class);
        app(BankingResolutionService::class)->confirmReturn($event->fresh(), $this->company->id, $this->user, $payment->id, '2026-10-02', 'Não pode devolver duas vezes o mesmo recebimento.');
    }

    public function test_resolution_is_rejected_for_another_company(): void
    {
        $body = $this->paid();
        unset($body['dados']['data_pagamento']);
        $event = $this->observe($body);
        $this->expectException(HttpException::class);
        app(BankingResolutionService::class)->confirmPayment($event, $this->company->id + 1, $this->user, []);
    }

    public function test_contract_requires_bb_account_fields_and_does_not_claim_bb_pix_support(): void
    {
        $bank = Bank::firstOrCreate(['code' => '001'], ['name' => 'BB']);
        $this->connection->update(['bank_id' => $bank->id]);
        $builder = app(IntegraBancosPayloadBuilder::class);
        try {
            $builder->build($this->slip->fresh());
            $this->fail('Conta e endereço obrigatórios deveriam ser validados.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('conta.convenio', $exception->errors());
            $this->assertArrayHasKey('pagador.endereco.cep', $exception->errors());
        }
        $pix = $this->pix();
        $this->expectException(ValidationException::class);
        $builder->build($pix);
    }

    public function test_immediate_sicoob_pix_requires_key_and_omits_due_date(): void
    {
        $bank = Bank::firstOrCreate(['code' => '756'], ['name' => 'Sicoob']);
        $this->connection->update(['bank_id' => $bank->id, 'settings' => ['pix' => ['pagamento' => ['chave_pix' => 'cliente@empresa.com']]]]);
        $payload = app(IntegraBancosPayloadBuilder::class)->build($this->pix());
        $this->assertSame('cliente@empresa.com', $payload['pagamento']['chave_pix']);
        $this->assertArrayNotHasKey('data_vencimento', $payload['pagamento']);
    }

    public function test_oauth_renewal_is_shared_and_preserves_other_credentials(): void
    {
        $this->connection->update(['credentials' => ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'old-refresh', 'x_api_key' => 'keep', 'access_token' => 'old', 'access_token_expires_at' => now()->subMinute()->toIso8601String()]]);
        $client = Mockery::mock(IntegraBancosOAuthClient::class);
        $client->shouldReceive('request')->once()->andReturn(['access_token' => 'renewed', 'refresh_token' => 'new-refresh', 'expires_in' => 900]);
        $manager = new IntegraBancosTokenManager($client);
        $this->assertSame('renewed', $manager->token($this->connection));
        $this->assertSame('renewed', $manager->token($this->connection));
        $this->assertSame('keep', $this->connection->fresh()->credentials['x_api_key']);
        $this->assertSame('new-refresh', $this->connection->fresh()->credentials['refresh_token']);
    }

    public function test_oauth_transport_failure_preserves_diagnostics_without_credentials(): void
    {
        $this->connection->update(['credentials' => ['client_id' => 'id', 'client_secret' => 'private-client-secret']]);
        $client = Mockery::mock(IntegraBancosOAuthClient::class);
        $client->shouldReceive('request')->once()->andThrow(new \RuntimeException(json_encode([
            'message' => 'Erro na Requisição cURL',
            'error' => 'Could not resolve host',
            'http_code' => 0,
            'credentials' => ['client_secret' => 'private-client-secret', 'password' => 'private-password'],
        ])));

        try {
            (new IntegraBancosTokenManager($client))->token($this->connection);
            $this->fail('Falha OAuth deveria ser informada.');
        } catch (IntegraBancosAuthenticationException $exception) {
            $this->assertStringContainsString('Could not resolve host', $exception->getMessage());
            $this->assertStringContainsString('http_code: 0', $exception->getMessage());
            $this->assertStringNotContainsString('private-client-secret', $exception->getMessage());
            $this->assertStringNotContainsString('private-password', $exception->getMessage());
        }
    }

    public function test_oauth_rejection_preserves_provider_reason_without_tokens(): void
    {
        $this->connection->update(['credentials' => ['client_id' => 'id', 'client_secret' => 'secret']]);
        $client = Mockery::mock(IntegraBancosOAuthClient::class);
        $client->shouldReceive('request')->once()->andReturn([
            'error' => 'invalid_client',
            'error_description' => 'Client authentication failed.',
            'refresh_token' => 'private-refresh-token',
        ]);

        try {
            (new IntegraBancosTokenManager($client))->token($this->connection);
            $this->fail('Rejeição OAuth deveria ser informada.');
        } catch (IntegraBancosAuthenticationException $exception) {
            $this->assertStringContainsString('invalid_client', $exception->getMessage());
            $this->assertStringContainsString('Client authentication failed.', $exception->getMessage());
            $this->assertStringNotContainsString('private-refresh-token', $exception->getMessage());
        }
    }

    public function test_explicit_queries_dispatch_jobs_for_boleto_and_pix(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'uncertain']);
        $pix = $this->pix();
        $pix->update(['status' => 'processing']);
        app(BankingOperationService::class)->query($this->slip->fresh());
        app(BankingOperationService::class)->query($pix->fresh());
        Queue::assertPushed(QueryBankSlipJob::class, 1);
        Queue::assertPushed(QueryPixChargeJob::class, 1);
    }

    public function test_pending_boleto_operations_do_not_dispatch_automatic_queries(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'cancel_pending', 'operation_kind' => 'cancel', 'operation_status' => 'pending', 'provider_operation_id' => 'cancel-1']);
        (new CancelBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $this->slip->update(['status' => 'update_pending', 'operation_kind' => 'update', 'operation_status' => 'uncertain', 'pending_update' => ['valor' => '120.00']]);
        (new UpdateBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        Queue::assertNothingPushed();
    }

    public function test_update_keeps_original_until_bank_query_matches_requested_installment(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'registered']);
        $service = app(AccountReceivableService::class);
        $this->assertNotNull($service->updateInstallment($this->slip->installment, ['original_amount' => 120, 'due_amount' => 120, 'due_date' => '2026-10-05']));
        app(BankingOperationService::class)->requestUpdate($this->slip, $this->company->id, $this->user, 'Acordo altera valor e vencimento da parcela.');
        Queue::assertPushed(UpdateBankSlipJob::class);
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('update')->once()->with(['codigo_banco' => '461', 'identificacao' => 'PHASE2-001', 'data_vencimento' => '2026-10-05', 'valor' => '120.00'])
            ->andReturn(['sucesso' => true, 'codigo' => 4, 'evento_id' => 'update-1']);
        app()->instance(IntegraBancosClientInterface::class, $client);
        (new UpdateBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame(100.0, $this->slip->fresh()->amount);
        $this->assertSame('pending', $this->slip->fresh()->operation_status);
        $this->observe(['sucesso' => true, 'codigo' => 10, 'dados' => ['valor' => 120, 'data_vencimento' => '05/10/2026', 'status' => ['codigo' => 2]]]);
        $this->assertSame(120.0, $this->slip->fresh()->amount);
        $this->assertSame('registered', $this->slip->fresh()->status->value);
    }

    public function test_pending_resource_is_company_scoped_and_revoked_user_cannot_resolve(): void
    {
        $body = $this->paid();
        unset($body['dados']['data_pagamento']);
        $event = $this->observe($body);
        $resource = BankingEventResource::class;
        $this->get($resource::getUrl(tenant: $this->company, panel: 'admin'))->assertOk()->assertSee('PHASE2-001');
        $other = Company::factory()->create();
        Filament::setTenant($other);
        $this->assertFalse($resource::getEloquentQuery()->whereKey($event->id)->exists());
        Filament::setTenant($this->company);
        $this->user->companyAccesses()->create(['company_id' => $this->company->id, 'permissions' => [], 'panels' => [], 'navigation' => []]);
        $this->expectException(HttpException::class);
        app(BankingResolutionService::class)->reprocess($event, $this->company->id, $this->user, 'Acesso foi revogado durante a sessão.');
    }

    public function test_pix_webhook_uses_shared_ledger_and_deduplicates_signature_changes(): void
    {
        Queue::fake();
        $pix = $this->pix();
        $body = [
            'evento' => 'ATUALIZACAO', 'identificacao' => $pix->provider_identification,
            'cnpj_cpf' => $this->company->document_number, 'valor' => 100,
            'data_hora' => '2026-10-01 12:00:00', 'status' => ['codigo' => 3],
        ];
        $service = app(BankSlipWebhookService::class);
        $body['assinatura'] = $this->signature();
        $first = $service->ingest($this->connection, $body, json_encode($body));
        $this->assertInstanceOf(BankingEvent::class, $first);
        app(BankingEventService::class)->process($first);
        $body['assinatura'] = $this->signature();
        $again = $service->ingest($this->connection, $body, json_encode($body));
        $this->assertSame($first->id, $again->id);
        app(BankingEventService::class)->process($again);
        $this->assertSame('paid', $pix->fresh()->status->value);
        $this->assertDatabaseCount('bank_slip_events', 0);
        $this->assertDatabaseCount('cash_movements', 1);
        Queue::assertPushed(ProcessBankingEventJob::class);
    }

    public function test_webhook_test_is_acknowledged_without_creating_a_charge_event(): void
    {
        $this->postJson(route('webhook.bank-slips', $this->connection), [
            'evento' => 'TESTE', 'cnpj_cpf' => $this->company->document_number, 'assinatura' => $this->signature(),
        ])->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseCount('bank_slip_events', 0);
        $this->assertDatabaseCount('banking_events', 0);
    }

    public function test_valid_webhook_is_not_acknowledged_when_durable_storage_fails(): void
    {
        BankSlipEvent::creating(function (): void {
            throw new \RuntimeException('Storage indisponível');
        });
        $this->postJson(route('webhook.bank-slips', $this->connection), [
            'evento' => 'GERACAO', 'identificacao' => $this->slip->provider_identification,
            'cnpj_cpf' => $this->company->document_number, 'assinatura' => $this->signature(), 'status' => ['codigo' => 2],
        ])->assertStatus(503);
        $this->assertDatabaseCount('bank_slip_events', 0);
    }

    public function test_settlement_failure_rolls_back_receipt_but_keeps_event_for_retry(): void
    {
        $cash = Mockery::mock(CashMovementService::class)->makePartial();
        $cash->shouldReceive('syncForReceivablePayment')->once()->andReturnUsing(function () use ($cash) {
            $cash->setError('Falha ao gerar caixa');

            return null;
        });
        app()->instance(AccountReceivableService::class, new AccountReceivableService(cashMovementService: $cash));
        try {
            $this->observe($this->paid());
            $this->fail('A falha financeira deveria impedir conclusão do evento.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Falha', $exception->getMessage());
        }
        $this->assertSame('failed', BankingEvent::query()->sole()->status);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame(100.0, $this->slip->installment->fresh()->balance_amount);
    }

    public function test_bank_confirmed_receipt_cannot_be_deleted_or_financially_edited(): void
    {
        $this->observe($this->paid());
        $payment = $this->slip->installment->payments()->sole();
        $service = app(AccountReceivableService::class);
        $this->assertNull($service->updateInstallmentPayment($payment, ['amount' => 90]));
        $this->assertFalse($service->deleteInstallmentPayment($payment));
        $this->assertSame(100.0, $payment->fresh()->amount);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_negative_queries_do_not_authorize_resending_an_uncertain_boleto(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'uncertain', 'request_sent_at' => now()->subMinutes(10), 'request_snapshot' => ['identificacao' => 'PHASE2-001', 'pagamento' => ['valor' => '100.00']]]);
        $body = ['sucesso' => false, 'codigo' => 12, 'mensagem' => 'Cobrança não encontrada.'];
        $event = $this->observe($body);
        try {
            app(BankingOperationService::class)->retryRegistration($this->slip, $this->company->id, $this->user, 'Uma única ausência ainda não confirma o resultado.');
            $this->fail('Uma consulta não deveria liberar reenvio.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('charge', $exception->errors());
        }
        $this->travel(2)->minutes();
        $this->observe($body);
        $this->assertSame(2, $event->fresh()->deliveries);
        try {
            app(BankingOperationService::class)->retryRegistration($this->slip, $this->company->id, $this->user, 'Consultas espaçadas após o timeout não provam ausência.');
            $this->fail('Consultas negativas não são garantia de idempotência bancária.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('charge', $exception->errors());
        }
        $this->assertSame('uncertain', $this->slip->fresh()->status->value);
        $this->assertSame('PHASE2-001', $this->slip->fresh()->provider_identification);
        $this->assertSame('PHASE2-001', $this->slip->fresh()->request_snapshot['identificacao']);
        Queue::assertNotPushed(RegisterBankSlipJob::class);
        $this->travelBack();
    }

    public function test_oauth_does_not_overwrite_credentials_changed_during_refresh(): void
    {
        $this->connection->update(['credentials' => ['client_id' => 'old-client', 'client_secret' => 'old-secret', 'refresh_token' => 'old-refresh']]);
        $client = Mockery::mock(IntegraBancosOAuthClient::class);
        $client->shouldReceive('request')->once()->andReturnUsing(function () {
            $this->connection->fresh()->update(['credentials' => ['client_id' => 'new-client', 'client_secret' => 'new-secret', 'refresh_token' => 'new-refresh']]);

            return ['access_token' => 'stale-result', 'expires_in' => 900];
        });
        try {
            (new IntegraBancosTokenManager($client))->token($this->connection);
            $this->fail('Credenciais alteradas deveriam impedir sobrescrita.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('mudaram', $exception->getMessage());
        }
        $this->assertSame('new-client', $this->connection->fresh()->credentials['client_id']);
        $this->assertArrayNotHasKey('access_token', $this->connection->fresh()->credentials);
    }

    public function test_sdk_transport_retries_only_once_for_explicit_unauthenticated_response(): void
    {
        $tokens = Mockery::mock(IntegraBancosTokenManager::class);
        $tokens->shouldReceive('token')->once()->with($this->connection)->andReturn('first-token');
        $tokens->shouldReceive('token')->once()->with($this->connection, 'first-token')->andReturn('second-token');
        app()->instance(IntegraBancosTokenManager::class, $tokens);
        BankingFakeSdk::$tokens = [];
        $result = app(IntegraBancosSdkTransport::class)->call($this->connection, BankingFakeSdk::class, 'query', []);
        $this->assertTrue($result['sucesso']);
        $this->assertSame(['first-token', 'second-token'], BankingFakeSdk::$tokens);
    }

    public function test_bank_total_different_from_charge_requires_composition_review(): void
    {
        $event = $this->observe(['sucesso' => true, 'status' => ['codigo' => 3], 'valor' => 40, 'data_hora' => '2026-10-01 12:00:00'], 'ATUALIZACAO', 'webhook');
        $this->assertSame('needs_review', $event->status);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
        $this->assertSame('cumulative', data_get($event->payload, 'amount_semantics'));
    }

    public function test_changed_total_does_not_top_up_a_legacy_partial_bank_receipt(): void
    {
        $this->connection->update(['settings' => ['webhook_amount_mode' => 'cumulative']]);
        $payment = app(AccountReceivableService::class)->registerInstallmentPayment($this->slip->installment, 40, '2026-10-01', [
            'bank_slip_id' => $this->slip->id, 'financial_account_id' => $this->slip->financial_account_id,
        ]);
        $payment->update(['bank_confirmed_at' => now()]);
        $this->slip->update(['status' => 'partially_paid']);
        $event = $this->observe(['sucesso' => true, 'status' => ['codigo' => 3], 'valor' => 100, 'data_hora' => '2026-10-02 12:00:00'], 'ATUALIZACAO', 'webhook');
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
        $this->assertSame(60.0, $this->slip->installment->fresh()->balance_amount);
        $this->assertSame('needs_review', $event->status);
        $this->assertDatabaseCount('cash_movements', 1);
        foreach ([60 => 'amount', 100 => 'payment_id'] as $amount => $field) {
            try {
                app(BankingResolutionService::class)->confirmPayment($event, $this->company->id, $this->user, [
                    'amount' => $amount, 'payment_date' => '2026-10-02',
                    'reason' => 'Não transformar total acumulado em uma segunda baixa bancária.',
                ]);
                $this->fail('Recebimento bancário já confirmado deve impedir nova baixa incremental.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
    }

    public function test_manual_partial_receipt_does_not_reduce_the_total_reported_for_the_charge(): void
    {
        $this->connection->update(['settings' => ['webhook_amount_mode' => 'incremental']]);
        $manual = app(AccountReceivableService::class)->registerInstallmentPayment($this->slip->installment, 40, '2026-10-01', ['financial_account_id' => $this->slip->financial_account_id]);
        $this->assertNotNull($manual);
        $this->observe(['sucesso' => true, 'status' => ['codigo' => 3], 'valor' => 60, 'data_hora' => '2026-10-01 12:00:00'], 'ATUALIZACAO', 'webhook');
        $this->assertSame(60.0, $this->slip->installment->fresh()->balance_amount);
        $this->assertSame('needs_review', $this->slip->fresh()->status->value);
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
        $this->assertNull($this->slip->fresh()->paid_at);
    }

    public function test_bank_charge_for_remaining_balance_preserves_internal_incremental_payments(): void
    {
        $service = app(AccountReceivableService::class);
        $this->assertNotNull($service->registerInstallmentPayment($this->slip->installment, 40, '2026-10-01', [
            'financial_account_id' => $this->slip->financial_account_id,
        ]));
        $this->slip->update(['amount' => 60]);
        $body = ['sucesso' => true, 'status' => ['codigo' => 3], 'valor' => 60, 'data_hora' => '2026-10-02 12:00:00'];
        $this->observe($body, 'ATUALIZACAO', 'webhook');
        $this->observe([...$body, 'evento_id' => 'other-delivery'], 'ATUALIZACAO', 'webhook');
        $this->assertSame(0.0, $this->slip->installment->fresh()->balance_amount);
        $this->assertSame('paid', $this->slip->fresh()->status->value);
        $this->assertSame([40.0, 60.0], $this->slip->installment->payments()->orderBy('id')->get()->pluck('amount')->all());
        $this->assertSame(1, $this->slip->payments()->whereNotNull('bank_confirmed_at')->count());
    }

    #[DataProvider('incorrectReceiptTypes')]
    public function test_webhook_and_query_repeat_one_bank_total_without_changing_date_or_cash(bool $pix): void
    {
        $charge = $pix ? $this->pix() : $this->slip;
        $this->connection->update(['settings' => ['webhook_amount_mode' => 'incremental']]);
        $this->observe($this->paid(), charge: $charge);
        $payment = $charge->installment->payments()->sole();
        $paidAt = $charge->fresh()->paid_at->toDateTimeString();
        $webhook = ['sucesso' => true, 'status' => ['codigo' => 3], 'valor' => 100,
            'data_hora' => '2026-10-03 16:00:00', 'evento_id' => 'another-delivery'];
        $event = $this->observe($webhook, 'ATUALIZACAO', 'webhook', $charge);
        $body = $this->paid();
        $body['dados']['data_pagamento'] = '04/10/2026';
        $this->observe($body, charge: $charge);
        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame('cumulative', $event->payload['amount_semantics']);
        $this->assertSame($paidAt, $charge->fresh()->paid_at->toDateTimeString());
        $this->assertSame('2026-10-01', $payment->fresh()->payment_date->toDateString());
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_discount_resolution_uses_the_whole_bank_total_and_repeated_total_is_idempotent(): void
    {
        $body = ['sucesso' => true, 'status' => ['codigo' => 3], 'valor' => 90, 'data_hora' => '2026-10-01 12:00:00'];
        $event = $this->observe($body, 'ATUALIZACAO', 'webhook');
        app(BankingResolutionService::class)->confirmPayment($event, $this->company->id, $this->user, [
            'amount' => 90, 'discount_amount' => 10, 'payment_date' => '2026-10-01',
            'reason' => 'Desconto confirmado na composição do recebimento bancário.',
        ]);
        $this->observe([...$body, 'evento_id' => 'new-delivery'], 'ATUALIZACAO', 'webhook');
        $this->assertSame('paid', $this->slip->fresh()->status->value);
        $this->assertSame(90.0, (float) $this->slip->payments()->sole()->amount);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_expired_refresh_token_can_use_one_password_grant_fallback(): void
    {
        $this->connection->update(['credentials' => ['client_id' => 'id', 'client_secret' => 'secret', 'username' => 'user', 'password' => 'pass', 'refresh_token' => 'expired']]);
        $client = Mockery::mock(IntegraBancosOAuthClient::class);
        $client->shouldReceive('request')->once()->with(Mockery::type('array'), 'expired', false)->andReturn(['error' => 'invalid_grant']);
        $client->shouldReceive('request')->once()->with(Mockery::type('array'), null, false)->andReturn(['access_token' => 'password-token', 'expires_in' => 900]);
        $this->assertSame('password-token', (new IntegraBancosTokenManager($client))->token($this->connection));
    }

    public function test_used_connection_cannot_be_redirected_to_another_bank_or_environment(): void
    {
        $this->slip->update(['status' => 'registered']);
        $this->expectException(ValidationException::class);
        $this->connection->update(['environment' => 'production']);
    }

    public function test_reset_includes_event_ledger_and_its_payment_foreign_key_in_delete_order(): void
    {
        $event = $this->observe($this->paid());
        app(CompanyOperationalResetService::class)->execute($this->company->id);
        $this->assertNull($event->fresh());
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_explicit_duplicate_resolution_keeps_original_bank_event_and_cash(): void
    {
        $original = $this->observe($this->paid());
        $payment = $this->slip->installment->payments()->sole();
        $duplicate = $this->observe(['sucesso' => true, 'status' => ['codigo' => 3], 'valor' => 100], 'ATUALIZACAO', 'webhook');
        $this->assertSame('processed', $duplicate->status);
        // Older deployments can still contain a review opened before total-based deduplication.
        $duplicate->update(['status' => 'needs_review', 'error' => 'Pendência legada de duplicidade.']);
        app(BankingResolutionService::class)->confirmPayment($duplicate, $this->company->id, $this->user, [
            'payment_id' => $payment->id, 'amount' => 100, 'payment_date' => '2026-10-01',
            'reason' => 'Extrato confirma que consulta e webhook representam o mesmo pagamento.',
        ]);
        $this->assertSame('resolved', $duplicate->fresh()->status);
        $this->assertSame($original->id, $payment->fresh()->banking_event_id);
        $this->assertSame($payment->id, data_get($duplicate->fresh()->payload, 'resolution.represented_payment_id'));
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_identical_validation_errors_from_distinct_attempts_are_not_lost_as_duplicates(): void
    {
        Queue::fake();
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('generate')->twice()->andReturn(['sucesso' => false, 'codigo' => 1, 'mensagem' => 'Dados inválidos.']);
        app()->instance(IntegraBancosClientInterface::class, $client);
        (new RegisterBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $attempt = $this->slip->fresh()->operation_attempt_id;
        app(BankingOperationService::class)->retryRegistration($this->slip, $this->company->id, $this->user, 'Dados cadastrais foram revisados para nova tentativa.');
        (new RegisterBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('registration_failed', $this->slip->fresh()->status->value);
        $this->assertNotSame($attempt, $this->slip->fresh()->operation_attempt_id);
        $this->assertSame(2, BankingEvent::where('source', 'request')->count());
    }

    private function signature(): string
    {
        $key = $this->connection->credentials['secret_key'];
        $iv = random_bytes(16);
        $cipher = openssl_encrypt((string) time(), 'aes-128-cbc', $key, OPENSSL_RAW_DATA, $iv);

        return base64_encode($iv.hash_hmac('sha256', $cipher, $key, true).$cipher);
    }

    public function test_manual_cancellation_is_separate_from_removal_and_waits_for_bank_confirmation(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'registered']);
        $service = app(BankChargeLifecycleService::class);
        $service->cancel($this->slip, $this->company->id, $this->user, 'Cancelamento solicitado pelo cliente.');
        Queue::assertPushed(CancelBankSlipJob::class);
        $this->assertSame('cancel_pending', $this->slip->fresh()->status->value);
        $this->assertFalse($this->slip->fresh()->trashed());
        try {
            $service->remove($this->slip, $this->company->id, $this->user, 'Remoção solicitada pelo cliente.');
            $this->fail('Não deve remover antes da confirmação.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('charge', $exception->errors());
        }
        $this->observe(['sucesso' => true, 'codigo' => 10, 'status' => ['codigo' => 4]], 'query');
        $this->assertFalse($this->slip->fresh()->trashed());
        $service->remove($this->slip, $this->company->id, $this->user, 'Remoção após cancelamento confirmado.');
        $this->assertSoftDeleted($this->slip);
    }

    public function test_both_charge_types_support_trash_then_permanent_removal_preserving_events(): void
    {
        $service = app(BankChargeLifecycleService::class);
        foreach ([$this->slip, $this->pix()] as $charge) {
            $this->observe(['sucesso' => true, 'codigo' => 10, 'status' => ['codigo' => 4]], charge: $charge);
            $field = $charge instanceof BankSlip ? 'bank_slip_id' : 'pix_charge_id';
            $event = BankingEvent::where($field, $charge->id)->sole();
            try {
                $service->remove($charge, $this->company->id, $this->user, 'Exclusão definitiva da cobrança.', permanent: true);
                $this->fail('Exclusão definitiva deve exigir lixeira.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('charge', $exception->errors());
            }
            $service->remove($charge, $this->company->id, $this->user, 'Remoção de cobrança cancelada.');
            $this->assertSoftDeleted($charge);
            $service->remove($charge, $this->company->id, $this->user, 'Exclusão definitiva da cobrança.', permanent: true);
            $this->assertDatabaseMissing($charge->getTable(), ['id' => $charge->id]);
            $this->assertNull($event->fresh()->{$field});
            $this->assertSame($charge->id, data_get($event->fresh()->payload, 'removed_charge.id'));
        }
    }

    public function test_removed_charge_receiving_late_payment_goes_to_review_without_settlement(): void
    {
        $this->slip->update(['status' => 'canceled']);
        app(BankChargeLifecycleService::class)->remove(
            $this->slip, $this->company->id, $this->user, 'Remoção após cancelamento confirmado.',
        );
        $event = $this->observe(['sucesso' => true, 'codigo' => 10, 'status' => ['codigo' => 3], 'valor' => 100]);
        $this->assertSame('needs_review', $event->status);
        $this->assertSame(0, $this->slip->installment->payments()->count());
        $this->expectException(ValidationException::class);
        app(BankChargeLifecycleService::class)->remove(
            $this->slip, $this->company->id, $this->user, 'Exclusão definitiva com evento pendente.', permanent: true,
        );
    }

    public function test_lifecycle_actions_reject_other_tenant_and_payments(): void
    {
        $service = app(BankChargeLifecycleService::class);
        $this->slip->update(['status' => 'canceled']);
        try {
            $service->remove($this->slip, Company::factory()->create()->id, $this->user, 'Remoção de outra empresa.');
            $this->fail('Não pode remover cobrança de outra empresa.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->slip->update(['status' => 'registered']);
        $this->observe(['sucesso' => true, 'codigo' => 10, 'status' => ['codigo' => 3], 'valor' => 100]);
        $this->expectException(ValidationException::class);
        $service->remove($this->slip, $this->company->id, $this->user, 'Não deve excluir cobrança recebida.');
    }

    public function test_pix_cancellation_reports_missing_sdk_support_without_changing_the_charge(): void
    {
        Queue::fake();
        $pix = $this->pix();
        try {
            app(BankChargeLifecycleService::class)->cancel(
                $pix, $this->company->id, $this->user, 'Cancelamento solicitado pelo cliente.',
            );
            $this->fail('O SDK instalado não possui cancelamento PIX.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('não oferece cancelamento PIX', $exception->errors()['charge'][0]);
        }
        $this->assertSame('registered', $pix->fresh()->status->value);
        Queue::assertNotPushed(CancelPixChargeJob::class);
    }

    public function test_pix_cancellation_adapter_waits_for_charge_confirmation_without_removing_it(): void
    {
        Queue::fake();
        $pix = $this->pix();
        $client = Mockery::mock(IntegraBancosPixClientInterface::class);
        $client->shouldReceive('assertCancellationSupported')->once();
        $client->shouldReceive('cancel')->once()->with(Mockery::on(fn (array $payload): bool => $payload['identificacao'] === $pix->provider_identification))
            ->andReturn(['sucesso' => true, 'codigo' => 4]);
        $client->shouldReceive('query')->once()->andReturn(['sucesso' => true, 'codigo' => 10, 'status' => ['codigo' => 4]]);
        app()->instance(IntegraBancosPixClientInterface::class, $client);
        app(BankChargeLifecycleService::class)->cancel(
            $pix, $this->company->id, $this->user, 'Cancelamento solicitado pelo cliente.',
        );
        Queue::assertPushed(CancelPixChargeJob::class);
        $job = new CancelPixChargeJob($pix->id);
        $registry = app(PixProviderRegistry::class);
        $job->handle($registry);
        $job->handle($registry);
        $this->assertSame('cancel_pending', $pix->fresh()->status->value);
        $this->assertSame('pending', $pix->fresh()->operation_status);
        (new QueryPixChargeJob($pix->id))->handle($registry);
        $this->assertSame('canceled', $pix->fresh()->status->value);
        $this->assertNotNull($pix->fresh()->canceled_at);
        $this->assertFalse($pix->fresh()->trashed());
    }

    public function test_cancel_return_processing_failure_is_uncertain_and_query_recovers_without_resending(): void
    {
        $this->slip->update(['status' => 'cancel_pending', 'operation_kind' => 'cancel', 'operation_status' => 'ready']);
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('cancel')->once()->andReturn(['sucesso' => true, 'codigo' => 4]);
        $client->shouldReceive('query')->once()->andReturn(['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 4]]]);
        app()->instance(IntegraBancosClientInterface::class, $client);

        // Simulate a failure persisting the bank response after the external call.
        BankingEvent::creating(function (BankingEvent $event): void {
            if ($event->source === 'request') {
                throw new \RuntimeException('Falha ao gravar retorno bancário.');
            }
        });
        $job = new CancelBankSlipJob($this->slip->id);
        try {
            $job->handle(app(BankSlipProviderRegistry::class));
            $this->fail('Deve propagar a falha de persistência.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Falha ao gravar retorno bancário.', $exception->getMessage());
        }
        $this->assertSame('uncertain', $this->slip->fresh()->operation_status);
        $this->assertStringContainsString('Consulte o provedor', $this->slip->fresh()->last_error);
        $job->handle(app(BankSlipProviderRegistry::class));
        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('canceled', $this->slip->fresh()->status->value);
        $this->assertSame('confirmed', $this->slip->fresh()->operation_status);
        $this->assertNull($this->slip->fresh()->last_error);
    }

    public function test_query_recovers_old_sending_state_without_treating_generated_as_canceled(): void
    {
        $this->slip->update(['status' => 'cancel_pending', 'operation_kind' => 'cancel', 'operation_status' => 'sending']);
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('query')->twice()->andReturn(
            ['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 2]]],
            ['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 4]]],
        );
        app()->instance(IntegraBancosClientInterface::class, $client);
        $job = new QueryBankSlipJob($this->slip->id);
        $job->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('cancel_pending', $this->slip->fresh()->status->value);
        $this->assertSame('uncertain', $this->slip->fresh()->operation_status);
        $this->assertNull($this->slip->fresh()->canceled_at);
        $this->assertStringContainsString('não foi confirmado', $this->slip->fresh()->last_error);
        $job->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('canceled', $this->slip->fresh()->status->value);
        $this->assertSame('confirmed', $this->slip->fresh()->operation_status);
    }

    public function test_canceled_query_response_recovers_stale_model_error_and_uses_bank_cancellation_date(): void
    {
        $this->slip->update([
            'status' => 'cancel_pending', 'operation_kind' => 'cancel', 'operation_status' => 'sending',
            'last_error' => 'Call to undefined method App\\Models\\BankSlip::withTrashed()',
            'provider_status_code' => '2', 'provider_payload' => ['evento' => 'GERACAO', 'status' => ['codigo' => '2']],
        ]);
        $response = [
            'sucesso' => true, 'codigo' => 10, 'mensagem' => 'Cobrança cancelada',
            'dados' => [
                'valor' => 100, 'data_pagamento' => null, 'data_cancelamento' => '2026-10-27 13:17:25',
                'status' => ['codigo' => 4, 'mensagem' => 'Cancelado'], 'detalhes' => [],
            ],
        ];
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('query')->once()->andReturn($response);
        app()->instance(IntegraBancosClientInterface::class, $client);

        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $charge = $this->slip->fresh();
        $this->assertSame('canceled', $charge->status->value);
        $this->assertSame('confirmed', $charge->operation_status);
        $this->assertSame('4', $charge->provider_status_code);
        $this->assertSame('Cancelado', $charge->provider_status_message);
        $this->assertSame('2026-10-27 13:17:25', $charge->canceled_at->format('Y-m-d H:i:s'));
        $this->assertNull($charge->last_error);
        $this->assertSame($response, $charge->provider_payload);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
        $this->assertSame('processed', BankingEvent::where('source', 'query')->sole()->status);
    }

    public function test_charge_removal_blockers_are_shown_in_a_visible_notification(): void
    {
        foreach ([[ListBankSlips::class, $this->slip], [ListPixCharges::class, $this->pix()]] as [$page, $charge]) {
            $charge->update(['status' => 'registered']);
            Livewire::test($page)
                ->callTableAction('remove_charge', $charge, ['reason' => 'Remoção solicitada pelo cliente.'])
                ->assertNotified(Notification::make()
                    ->title('Não foi possível concluir a ação.')
                    ->body('Confirme o cancelamento no provedor antes de remover a cobrança.')
                    ->danger()->persistent())
                ->assertSet('mountedActions.0.name', 'remove_charge')
                ->assertCanSeeTableRecords([$charge]);
            $this->assertFalse($charge->fresh()->trashed());
        }
    }

    public function test_registration_retry_blockers_are_shown_without_dispatching_another_registration(): void
    {
        Queue::fake();
        foreach ([[ListBankSlips::class, $this->slip, 'Não foi possível reenviar o boleto.'],
            [ListPixCharges::class, $this->pix(), 'Não foi possível reenviar a cobrança PIX.']] as [$page, $charge, $title]) {
            $charge->update(['status' => 'uncertain', 'request_sent_at' => now()->subMinutes(10)]);
            $event = $this->observe([
                'sucesso' => false, 'codigo' => 12, 'mensagem' => 'Cobrança não encontrada.',
            ], 'query', 'query', $charge);

            foreach ([[$page, $charge, $title], [ListBankingEvents::class, $event, 'Não foi possível reenviar a cobrança.']] as [$retryPage, $record, $notificationTitle]) {
                Livewire::test($retryPage)
                    ->callTableAction('retry_registration', $record, ['reason' => 'Nova tentativa após cobrança não encontrada.'])
                    ->assertNotified(Notification::make()
                        ->title($notificationTitle)
                        ->body($charge instanceof BankSlip
                            ? 'Reenvio de boleto exige falha comprovada anterior ao registro. Consultas negativas e tempo decorrido não autorizam nova emissão; consulte o provedor e revise a cobrança.'
                            : 'Reenvio exige falha de validação anterior ao processamento ou ausência confirmada em duas consultas espaçadas, após cinco minutos.')
                        ->danger()->persistent())
                    ->assertSet('mountedActions.0.name', 'retry_registration');
            }

            $this->assertSame('uncertain', $charge->fresh()->status->value);
        }
        Queue::assertNotPushed(RegisterBankSlipJob::class);
        Queue::assertNotPushed(RegisterPixChargeJob::class);
    }

    private function invalidBankApiKeyResponse(): array
    {
        return ['sucesso' => false, 'codigo' => 16,
            'mensagem' => 'Rejeição, para mais detalhes verifique a propriedade detalhes.',
            'detalhes' => [['codigo' => 'invalid_access_token', 'mensagem' => 'A chave de API fornecida é inválida']],
            'erros' => null];
    }

    public function test_query_of_asynchronous_authentication_rejection_allows_registration_retry(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'processing', 'operation_kind' => 'register', 'operation_status' => 'pending',
            'request_snapshot' => ['identificacao' => 'PHASE2-001'], 'request_sent_at' => now()]);
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('query')->once()->andReturn($this->invalidBankApiKeyResponse());
        app()->instance(IntegraBancosClientInterface::class, $client);

        app()->call([new QueryBankSlipJob($this->slip->id), 'handle']);

        $charge = $this->slip->fresh();
        $this->assertSame('registration_failed', $charge->status->value);
        $this->assertSame('failed', $charge->operation_status);
        $this->assertStringContainsString('A chave de API fornecida é inválida', $charge->last_error);
        $this->assertStringContainsString('A chave de API fornecida é inválida', $charge->provider_status_message);
        Livewire::test(ListBankSlips::class)
            ->callTableAction('retry_registration', $charge, ['reason' => 'Chave da API bancária corrigida na conexão.'])
            ->assertHasNoTableActionErrors()->assertNotified('Registro do boleto enfileirado.');

        $this->assertSame('pending_registration', $charge->fresh()->status->value);
        $this->assertNull($charge->fresh()->request_snapshot);
        $this->assertNull($charge->fresh()->request_sent_at);
        $this->assertSame('PHASE2-001', $charge->fresh()->provider_identification);
        Queue::assertPushed(RegisterBankSlipJob::class, 1);
        $this->assertTrue(app(BankingOperationService::class)->beginRegistration($charge));
    }

    public function test_existing_processing_charge_with_authentication_rejection_can_be_retried(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'processing', 'operation_kind' => 'register', 'operation_status' => 'failed',
            'provider_response_code' => '16', 'provider_payload' => $this->invalidBankApiKeyResponse(),
            'request_snapshot' => ['identificacao' => 'PHASE2-001'], 'request_sent_at' => now()]);
        Livewire::test(ListBankSlips::class)
            ->callTableAction('retry_registration', $this->slip, ['reason' => 'Chave da API bancária corrigida na conexão.'])
            ->assertHasNoTableActionErrors()->assertNotified('Registro do boleto enfileirado.');
        Queue::assertPushed(RegisterBankSlipJob::class, 1);
    }

    public function test_identical_query_rejection_after_registration_retry_updates_the_new_attempt(): void
    {
        Queue::fake();
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('generate')->twice()->andReturn([
            'sucesso' => true, 'codigo' => 4, 'mensagem' => 'Aguarde o processamento da cobrança.',
        ]);
        $client->shouldReceive('query')->times(3)->andReturn($this->invalidBankApiKeyResponse());
        app()->instance(IntegraBancosClientInterface::class, $client);
        $registry = app(BankSlipProviderRegistry::class);

        (new RegisterBankSlipJob($this->slip->id))->handle($registry);
        (new QueryBankSlipJob($this->slip->id))->handle($registry);
        $firstAttempt = $this->slip->fresh()->operation_attempt_id;
        $this->assertSame('registration_failed', $this->slip->fresh()->status->value);

        app(BankingOperationService::class)->retryRegistration($this->slip, $this->company->id, $this->user,
            'Nova tentativa após revisão da chave bancária.');
        (new RegisterBankSlipJob($this->slip->id))->handle($registry);
        // handle() is called directly here; release the unique lock as the queue worker does.
        app(UniqueLock::class)->release(new RegisterBankSlipJob($this->slip->id));
        $this->assertNotSame($firstAttempt, $this->slip->fresh()->operation_attempt_id);
        $this->assertSame('processing', $this->slip->fresh()->status->value);
        $this->assertSame('4', $this->slip->fresh()->provider_response_code);

        (new QueryBankSlipJob($this->slip->id))->handle($registry);
        $charge = $this->slip->fresh();
        $this->assertSame('registration_failed', $charge->status->value);
        $this->assertSame('failed', $charge->operation_status);
        $this->assertSame('16', $charge->provider_response_code);
        $this->assertSame($this->invalidBankApiKeyResponse(), $charge->provider_payload);
        $this->assertStringContainsString('A chave de API fornecida é inválida', $charge->last_error);

        // Identical observations in the same attempt remain deduplicated.
        (new QueryBankSlipJob($this->slip->id))->handle($registry);
        $events = BankingEvent::where('bank_slip_id', $charge->id)->where('source', 'query')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame(1, $events[0]->deliveries);
        $this->assertSame(2, $events[1]->deliveries);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
        Livewire::test(ListBankSlips::class)
            ->callTableAction('retry_registration', $charge, ['reason' => 'Chave bancária corrigida após a segunda rejeição.'])
            ->assertHasNoTableActionErrors()->assertNotified('Registro do boleto enfileirado.');
        Queue::assertPushed(RegisterBankSlipJob::class, 2);
    }

    public function test_generation_webhook_with_authentication_rejection_marks_registration_failed(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'processing', 'operation_kind' => 'register', 'operation_status' => 'pending',
            'request_snapshot' => ['identificacao' => 'PHASE2-001'], 'request_sent_at' => now()]);
        $body = ['evento' => 'GERACAO', 'status' => ['codigo' => 9, 'mensagem' => 'Erro'],
            'detalhes' => $this->invalidBankApiKeyResponse()['detalhes']];
        $event = $this->observe($body, 'GERACAO', 'webhook');
        $this->assertSame('processed', $event->status);
        $this->assertSame('registration_failed', $this->slip->fresh()->status->value);
        $this->assertStringContainsString('A chave de API fornecida é inválida', $this->slip->fresh()->last_error);
        app(BankingOperationService::class)->retryRegistration($this->slip, $this->company->id, $this->user,
            'Chave da API bancária corrigida na conexão.');
        Queue::assertPushed(RegisterBankSlipJob::class, 1);
    }

    #[DataProvider('authenticationRetryBlockers')]
    public function test_authentication_error_does_not_allow_retry_with_registration_evidence_or_other_rejections(array $attributes): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'processing', 'operation_kind' => 'register', 'operation_status' => 'failed',
            'provider_response_code' => '16', 'provider_payload' => $this->invalidBankApiKeyResponse(),
            'request_snapshot' => ['identificacao' => 'PHASE2-001'], 'request_sent_at' => now(), ...$attributes]);
        try {
            app(BankingOperationService::class)->retryRegistration($this->slip, $this->company->id, $this->user,
                'Tentativa que deve ser bloqueada pela validação.');
            $this->fail('Não deve reenviar uma cobrança com registro ou rejeição desconhecida.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('charge', $exception->errors());
        }
        Queue::assertNotPushed(RegisterBankSlipJob::class);
    }

    public static function authenticationRetryBlockers(): array
    {
        return [
            'registro confirmado' => [['registered_at' => '2026-11-28 10:00:00']],
            'id bancário' => [['provider_charge_id' => 'existing-charge']],
            'operação bancária' => [['provider_operation_id' => 'existing-operation']],
            'linha digitável' => [['digitable_line' => '123456']],
            'pago' => [['status' => 'paid', 'paid_at' => '2026-11-28 10:00:00']],
            'cancelamento' => [['operation_kind' => 'cancel']],
            'revisão pendente' => [['status' => 'needs_review']],
            'outro erro' => [['provider_payload' => ['sucesso' => false, 'codigo' => 16,
                'detalhes' => [['codigo' => 'communication_error', 'mensagem' => 'Erro de comunicação']]]]],
        ];
    }

    public function test_registration_refused_for_low_value_can_be_removed_without_cancellation(): void
    {
        Queue::fake();
        foreach ([[ListBankSlips::class, $this->slip], [ListPixCharges::class, $this->pix()]] as [$page, $charge]) {
            $charge->update([
                'status' => 'processing', 'operation_kind' => 'register', 'operation_status' => 'sending',
                'request_sent_at' => now(), 'request_snapshot' => ['pagamento' => ['valor' => '0.50']],
            ]);
            $event = $this->observe([
                'sucesso' => false, 'codigo' => 1, 'mensagem' => 'O valor da cobrança é inferior ao mínimo permitido.',
            ], 'register', 'request', $charge);
            $this->assertSame('registration_failed', $charge->fresh()->status->value);

            Livewire::test($page)
                ->callTableAction('remove_charge', $charge, ['reason' => 'Emissão recusada por valor abaixo do mínimo.'])
                ->assertHasNoTableActionErrors()
                ->assertNotified('Cobrança movida para a lixeira.');
            $this->assertSoftDeleted($charge);
            app(BankChargeLifecycleService::class)->remove($charge, $this->company->id, $this->user,
                'Exclusão definitiva de emissão recusada.', permanent: true);
            $this->assertDatabaseMissing($charge->getTable(), ['id' => $charge->id]);
            $this->assertSame('processed', $event->fresh()->status);
            $this->assertSame('1', data_get($event->fresh()->payload, 'response_code'));
        }
        Queue::assertNotPushed(CancelBankSlipJob::class);
        Queue::assertNotPushed(CancelPixChargeJob::class);
    }

    public function test_processing_charge_with_failed_operation_and_refusal_code_can_be_removed(): void
    {
        Queue::fake();
        $pix = $this->pix();
        $pix->update([
            'status' => 'processing', 'operation_kind' => 'register', 'operation_status' => 'failed',
            'request_sent_at' => now(), 'request_snapshot' => ['pagamento' => ['valor' => '0.50']],
            'provider_response_code' => '1', 'last_error' => 'O valor da cobrança é inferior ao mínimo permitido.',
        ]);
        Livewire::test(ListPixCharges::class)
            ->callTableAction('remove_charge', $pix, ['reason' => 'Emissão recusada por valor abaixo do mínimo.'])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Cobrança movida para a lixeira.');
        $this->assertSoftDeleted($pix);
        Queue::assertNotPushed(CancelPixChargeJob::class);
    }

    #[DataProvider('unremovableFailedRegistrations')]
    public function test_failed_registration_with_uncertainty_or_registration_evidence_still_requires_cancellation(array $attributes): void
    {
        $pix = $this->pix();
        $pix->update([
            'status' => 'registration_failed', 'operation_kind' => 'register', 'operation_status' => 'failed',
            'request_sent_at' => now(), 'request_snapshot' => ['pagamento' => ['valor' => '0.50']],
            'provider_response_code' => '1', ...$attributes,
        ]);
        try {
            app(BankChargeLifecycleService::class)->remove($pix, $this->company->id, $this->user, 'Não remover emissão sem recusa comprovada.');
            $this->fail('A cobrança precisa ser consultada/cancelada antes da remoção.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('charge', $exception->errors());
        }
        $this->assertFalse($pix->fresh()->trashed());
    }

    public static function unremovableFailedRegistrations(): array
    {
        return [
            'timeout' => [['status' => 'uncertain', 'provider_response_code' => null]],
            'já registrada' => [['registered_at' => '2026-10-27 10:00:00']],
            'id no banco' => [['provider_charge_id' => 'pay-existing']],
            'status registrado no banco' => [['provider_status_code' => '2']],
            'status pago no banco' => [['provider_status_code' => '3']],
        ];
    }

    public function test_confirmed_cancellation_resolves_older_operational_failures_before_removal(): void
    {
        $service = app(BankChargeLifecycleService::class);
        foreach ([$this->slip, $this->pix()] as $charge) {
            $failedEvents = [];
            foreach ([['cancel', 'request', null, '4'], ['query', 'query', '2', '10'], ['GERACAO', 'webhook', '2', null]] as [$operation, $source, $state, $code]) {
                $event = app(BankingEventService::class)->record($charge, [
                    'response' => [], 'successful' => true, 'charge_status' => $state, 'response_code' => $code,
                ], $operation, $source);
                $event->update(['status' => 'failed', 'error' => 'Call to undefined method App\\Models\\BankSlip::withTrashed()']);
                $failedEvents[] = $event;
            }
            $legacy = $charge instanceof BankSlip ? $charge->events()->create([
                'company_id' => $charge->company_id, 'bank_account_connection_id' => $charge->bank_account_connection_id,
                'billing_provider_id' => $this->connection->billing_provider_id,
                'provider_event_id' => 'old-generation', 'event_type' => 'GERACAO', 'provider_status_code' => '2',
                'payload' => ['status' => ['codigo' => '2']], 'received_at' => now()->subMinute(),
                'failed_at' => now(), 'error' => 'Falha anterior no worker.',
            ]) : null;
            $confirmation = $this->observe(['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 4]]], charge: $charge);

            $service->remove($charge, $this->company->id, $this->user, 'Remoção após cancelamento confirmado.');
            $this->assertSoftDeleted($charge);
            foreach ($failedEvents as $event) {
                $this->assertSame('resolved', $event->fresh()->status);
                $this->assertNotNull($event->fresh()->error);
                $this->assertSame($confirmation->id, data_get($event->fresh()->payload, 'resolution.cancellation_event_id'));
            }
            if ($legacy) {
                $this->assertNotNull($legacy->fresh()->processed_at);
                $this->assertSame($confirmation->id, data_get($legacy->fresh()->payload, 'resolution.cancellation_event_id'));
            }
            $service->remove($charge, $this->company->id, $this->user, 'Exclusão definitiva após cancelamento.', permanent: true);
            $this->assertDatabaseMissing($charge->getTable(), ['id' => $charge->id]);
        }
    }

    #[DataProvider('blockingCancellationEvents')]
    public function test_cancellation_does_not_dismiss_financial_unknown_or_newer_events(?string $state, bool $afterConfirmation): void
    {
        $confirmation = fn () => $this->observe(['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 4]]]);
        if ($afterConfirmation) {
            $confirmation();
        }
        $event = app(BankingEventService::class)->record($this->slip, [
            'response' => [], 'successful' => true, 'charge_status' => $state,
        ], 'query', 'query');
        $event->update(['status' => 'failed', 'error' => 'Evento ainda não resolvido.']);
        if (! $afterConfirmation) {
            $confirmation();
        }
        try {
            app(BankChargeLifecycleService::class)->remove($this->slip, $this->company->id, $this->user, 'Não deve ignorar evento pendente.');
            $this->fail('A pendência deve impedir a remoção.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('charge', $exception->errors());
        }
        $this->assertFalse($this->slip->fresh()->trashed());
        $this->assertSame('failed', $event->fresh()->status);
        $this->assertNull(data_get($event->fresh()->payload, 'resolution'));
    }

    public static function blockingCancellationEvents(): array
    {
        return [
            'pagamento anterior' => ['3', false],
            'devolução anterior' => ['7', false],
            'rejeição anterior' => ['9', false],
            'estado desconhecido' => [null, false],
            'evento posterior ao cancelamento' => ['2', true],
        ];
    }

    public function test_canceled_status_without_bank_confirmation_does_not_dismiss_operational_events(): void
    {
        $this->slip->update(['status' => 'canceled']);
        $event = app(BankingEventService::class)->record($this->slip, [
            'response' => [], 'successful' => true, 'charge_status' => '2',
        ], 'query', 'query');
        $event->update(['status' => 'failed']);
        $this->expectException(ValidationException::class);
        app(BankChargeLifecycleService::class)->remove($this->slip, $this->company->id, $this->user, 'Remoção exige confirmação bancária.');
    }

    public function test_pix_cancellation_modal_displays_the_provider_limitation(): void
    {
        Queue::fake();
        $pix = $this->pix();
        Livewire::test(ListPixCharges::class)
            ->callTableAction('cancel_charge', $pix, ['reason' => 'Cancelamento solicitado pelo cliente.'])
            ->assertNotified(Notification::make()
                ->title('Não foi possível concluir a ação.')
                ->body('O SDK IntegraBancos instalado não oferece cancelamento PIX. É necessário obter do provedor o contrato/API de cancelamento antes de habilitar esta operação.')
                ->danger()->persistent())
            ->assertSet('mountedActions.0.name', 'cancel_charge');
        $this->assertSame('registered', $pix->fresh()->status->value);
        Queue::assertNotPushed(CancelPixChargeJob::class);
    }

    public function test_permanent_removal_modal_displays_pending_event_blockers(): void
    {
        $this->slip->update(['status' => 'canceled']);
        app(BankChargeLifecycleService::class)->remove($this->slip, $this->company->id, $this->user, 'Remoção após cancelamento confirmado.');
        $this->observe(['sucesso' => true, 'codigo' => 10, 'status' => ['codigo' => 3], 'valor' => 100]);

        Livewire::test(ListBankSlips::class)
            ->filterTable('trashed', false)
            ->callTableAction('force_remove_charge', $this->slip, ['reason' => 'Exclusão definitiva da cobrança.'])
            ->assertNotified(Notification::make()
                ->title('Não foi possível concluir a ação.')
                ->body('Trate os recebimentos e eventos bancários pendentes antes desta ação.')
                ->danger()->persistent())
            ->assertSet('mountedActions.0.name', 'force_remove_charge');
        $this->assertSoftDeleted($this->slip);
    }

    public function test_charge_lists_expose_separate_actions_and_permanent_removal_only_in_trash(): void
    {
        foreach ([
            [ListBankSlips::class, $this->slip],
            [ListPixCharges::class, $this->pix()],
        ] as [$page, $charge]) {
            $charge->update(['status' => 'registered']);
            $table = Livewire::test($page)
                ->assertCanSeeTableRecords([$charge])
                ->assertTableActionVisible('cancel_charge', $charge)
                ->assertTableActionVisible('remove_charge', $charge)
                ->assertTableActionHidden('force_remove_charge', $charge);
            $charge->update(['status' => 'canceled']);
            $table->callTableAction('remove_charge', $charge, ['reason' => 'Remoção após cancelamento no banco.'])
                ->assertHasNoTableActionErrors()
                ->assertCanNotSeeTableRecords([$charge])
                ->filterTable('trashed', false)
                ->assertCanSeeTableRecords([$charge])
                ->assertTableActionHidden('cancel_charge', $charge)
                ->assertTableActionHidden('remove_charge', $charge)
                ->assertTableActionVisible('force_remove_charge', $charge)
                ->callTableAction('force_remove_charge', $charge, ['reason' => 'Exclusão definitiva do registro cancelado.'])
                ->assertHasNoTableActionErrors()
                ->assertCanNotSeeTableRecords([$charge]);
            $this->assertDatabaseMissing($charge->getTable(), ['id' => $charge->id]);
        }
    }

    private function pix(): PixCharge
    {
        return PixCharge::create([
            'company_id' => $this->company->id, 'account_receivable_installment_id' => $this->slip->account_receivable_installment_id,
            'bank_account_connection_id' => $this->connection->id, 'financial_account_id' => $this->slip->financial_account_id,
            'status' => 'registered', 'provider_identification' => 'PHASE2-PIX', 'amount' => 100, 'due_date' => '2026-10-01',
        ]);
    }
}

class BankingFakeSdk
{
    public static array $tokens = [];

    public function __construct(array $config)
    {
        self::$tokens[] = $config['access_token'];
    }

    public function query(array $payload): object
    {
        return (object) (count(self::$tokens) === 1 ? ['sucesso' => false, 'codigo' => 23] : ['sucesso' => true, 'codigo' => 10]);
    }
}
