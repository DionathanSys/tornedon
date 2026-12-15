<?php

namespace Tests\Feature\Services\Financial;

use App\Enum\AccountReceivable\Status as AccountReceivableStatus;
use App\Enum\Financial\BankSlipStatus;
use App\Enum\Financial\FinancialAccountType;
use App\Enum\Invoice\Status as InvoiceStatus;
use App\Enum\Payment\Method as PaymentMethod;
use App\Jobs\ProcessBankSlipWebhookJob;
use App\Jobs\QueryBankSlipJob;
use App\Jobs\RegisterBankSlipJob;
use App\Jobs\ScheduleBankSlipCancellationJob;
use App\Jobs\ScheduleBankSlipIssuanceJob;
use App\Models\AccountReceivable;
use App\Models\AccountReceivableInstallment;
use App\Models\Bank;
use App\Models\BankAccountConnection;
use App\Models\BankSlip;
use App\Models\BankSlipEvent;
use App\Models\BillingProvider;
use App\Models\Company;
use App\Models\CompanyEntitlement;
use App\Models\CompanyPreference;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\User;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Services\Company\CompanyOperationalResetService;
use App\Services\Financial\Banking\BankSlipIssuanceService;
use App\Services\Financial\Banking\BankSlipProviderRegistry;
use App\Services\Financial\Banking\BankSlipWebhookService;
use App\Services\Financial\Banking\Providers\IntegraBancosClientInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class BankSlipWebhookProcessingTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_WEBHOOK_ENCRYPTION_KEY = '12345678901234567890123456789012';

    private User $user;

    private Company $company;

    private Partner $customer;

    private FinancialAccount $financialAccount;

    private BankSlip $bankSlip;

    private FinancialCategory $receivableCategory;

    protected function setUp(): void
    {
        parent::setUp();
        config(['integrabancos-contracts.999' => config('integrabancos-contracts.461')]);

        $this->user = User::factory()->create();
        $this->company = Company::create([
            'name' => 'Empresa Boleto',
            'document_number' => '12345678000188',
            'address' => ['city' => 'Sao Paulo', 'state' => 'SP'],
            'created_by' => $this->user->id,
        ]);
        $this->customer = Partner::create([
            'name' => 'Cliente Boleto',
            'document_type' => 'CPF',
            'document_number' => '12345678901',
            'created_by' => $this->user->id,
        ]);
        $this->financialAccount = FinancialAccount::create([
            'company_id' => $this->company->id,
            'name' => 'Banco do Teste',
            'type' => FinancialAccountType::BANK->value,
            'opening_balance' => 0,
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);

        $parentCategory = FinancialCategory::create([
            'company_id' => $this->company->id,
            'name' => 'Receitas',
            'allow_receivable' => false,
            'allow_cash_movement' => false,
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);
        $this->receivableCategory = FinancialCategory::create([
            'company_id' => $this->company->id,
            'parent_id' => $parentCategory->id,
            'name' => 'Boletos',
            'allow_receivable' => true,
            'allow_cash_movement' => true,
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);

        $invoice = Invoice::create([
            'customer_id' => $this->customer->id,
            'company_id' => $this->company->id,
            'invoice_number' => '000123',
            'invoice_date' => '2026-09-01',
            'payment_method' => PaymentMethod::BANK_SLIP->value,
            'status' => InvoiceStatus::CONFIRMED->value,
            'pending' => false,
            'confirmed' => true,
            'created_by' => $this->user->id,
        ]);
        $receivable = AccountReceivable::create([
            'customer_id' => $this->customer->id,
            'company_id' => $this->company->id,
            'invoice_id' => $invoice->id,
            'status' => AccountReceivableStatus::PENDING->value,
            'due_date' => '2026-10-01',
            'paid_date' => null,
            'due_amount' => 1000,
            'paid_amount' => 0,
            'paid' => false,
            'payment_method' => PaymentMethod::BANK_SLIP->value,
        ]);
        $installment = AccountReceivableInstallment::create([
            'account_receivable_id' => $receivable->id,
            'company_id' => $this->company->id,
            'sequence_number' => '01',
            'status' => AccountReceivableStatus::PENDING->value,
            'due_date' => '2026-10-01',
            'original_amount' => 1000,
            'due_amount' => 1000,
            'received_amount' => 0,
            'balance_amount' => 1000,
            'financial_account_id' => $this->financialAccount->id,
            'financial_category_id' => $this->receivableCategory->id,
        ]);

        $bank = Bank::create(['code' => '999', 'name' => 'Banco de Teste']);
        $provider = BillingProvider::create([
            'key' => 'integrabancos-test',
            'name' => 'IntegraBancos Teste',
            'adapter_class' => 'App\\Services\\Financial\\Banking\\Providers\\IntegraBancosProvider',
        ]);
        $connection = BankAccountConnection::create([
            'company_id' => $this->company->id,
            'financial_account_id' => $this->financialAccount->id,
            'bank_id' => $bank->id,
            'billing_provider_id' => $provider->id,
            'credentials' => [
                'access_token' => 'test-token',
                'secret_key' => self::TEST_WEBHOOK_ENCRYPTION_KEY,
            ],
            'settings' => [
                'base_url' => 'https://bank.test',
                'webhook_amount_mode' => 'incremental',
            ],
            'status' => 'active',
        ]);
        $this->bankSlip = BankSlip::create([
            'company_id' => $this->company->id,
            'account_receivable_installment_id' => $installment->id,
            'bank_account_connection_id' => $connection->id,
            'status' => BankSlipStatus::REGISTERED->value,
            'provider_identification' => 'BS-TEST-001',
            'amount' => 1000,
            'due_date' => '2026-10-01',
        ]);
    }

    public function test_repeated_full_bank_payment_events_create_one_receipt(): void
    {
        $firstEvent = $this->createPaymentEvent('event-1', 1000);

        (new ProcessBankSlipWebhookJob($firstEvent->id))->handle(app(AccountReceivableService::class));

        $this->assertDatabaseHas('account_receivable_installment_payments', [
            'bank_slip_id' => $this->bankSlip->id,
            'bank_slip_event_id' => $firstEvent->id,
            'amount' => 100000,
        ]);
        $this->assertSame(0.0, $this->bankSlip->installment()->first()->fresh()->balance_amount);
        $this->assertSame(BankSlipStatus::PAID, $this->bankSlip->fresh()->status);

        (new ProcessBankSlipWebhookJob($firstEvent->id))->handle(app(AccountReceivableService::class));

        $this->assertDatabaseCount('account_receivable_installment_payments', 1);

        $secondEvent = $this->createPaymentEvent('event-2', 1000);

        (new ProcessBankSlipWebhookJob($secondEvent->id))->handle(app(AccountReceivableService::class));

        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertSame(0.0, $this->bankSlip->installment()->first()->fresh()->balance_amount);
        $this->assertSame(BankSlipStatus::PAID, $this->bankSlip->fresh()->status);
        $this->assertNotNull($firstEvent->fresh()->processed_at);
        $this->assertNotNull($secondEvent->fresh()->processed_at);
    }

    public function test_deduplicates_provider_events_across_connections(): void
    {
        config(['app.debug' => true]);

        $connection = BankAccountConnection::query()->findOrFail($this->bankSlip->bank_account_connection_id);
        $payload = [
            'evento_id' => 'provider-event-1',
            'evento' => 'ATUALIZACAO',
            'identificacao' => $this->bankSlip->provider_identification,
            'cnpj_cpf' => '12345678000188',
            'assinatura' => $this->webhookSignature(),
            'status' => ['codigo' => '2', 'mensagem' => 'Registrado'],
        ];
        $service = app(BankSlipWebhookService::class);

        $firstEvent = $service->ingest($connection, $payload, (string) json_encode($payload));
        $otherBank = Bank::firstOrCreate(['code' => '77'], ['name' => 'Inter', 'is_active' => true]);
        $secondConnection = BankAccountConnection::create([
            'company_id' => $this->company->id,
            'financial_account_id' => $this->financialAccount->id,
            'bank_id' => $otherBank->id,
            'billing_provider_id' => $connection->billing_provider_id,
            'credentials' => [
                'access_token' => 'test-token',
                'secret_key' => self::TEST_WEBHOOK_ENCRYPTION_KEY,
            ],
            'settings' => [],
            'status' => 'active',
        ]);
        $secondEvent = $service->ingest($secondConnection, $payload, (string) json_encode($payload));

        $this->assertNotNull($firstEvent);
        $this->assertNotNull($secondEvent);
        $this->assertSame($firstEvent->id, $secondEvent->id);
        $this->assertDatabaseCount('bank_slip_events', 1);
    }

    public function test_rejection_webhook_preserves_bank_message_and_requires_review(): void
    {
        $connection = $this->bankSlip->connection;
        $payload = [
            'evento' => 'GERACAO', 'identificacao' => $this->bankSlip->provider_identification,
            'cnpj_cpf' => $this->company->document_number, 'assinatura' => $this->webhookSignature(),
            'status' => ['codigo' => 9, 'mensagem' => 'Banco rejeitou o registro.'],
            'detalhes' => [['codigo' => 400, 'mensagem' => 'Convênio inválido.']],
        ];

        $event = app(BankSlipWebhookService::class)->ingest($connection, $payload, json_encode($payload));

        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame(BankSlipStatus::NEEDS_REVIEW, $this->bankSlip->fresh()->status);
        $this->assertStringContainsString('Banco rejeitou o registro.', $this->bankSlip->fresh()->last_error);
        $this->assertStringContainsString('Convênio inválido.', $this->bankSlip->fresh()->last_error);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
    }

    public function test_webhook_endpoint_returns_http_200_when_signature_is_rejected(): void
    {
        Log::spy();
        $connection = BankAccountConnection::query()->findOrFail($this->bankSlip->bank_account_connection_id);

        $response = $this->postJson(route('webhook.bank-slips', ['connection' => $connection]), [
            'cnpj_cpf' => $this->company->document_number,
            'assinatura' => 'invalid-signature',
        ]);

        $response
            ->assertOk()
            ->assertJson(['ok' => false]);

        Log::shouldHaveReceived('warning')->with(
            'IntegraBancos: validacao do webhook rejeitada',
            Mockery::on(fn (array $context): bool => $context['reason'] === 'signature_invalid_encoding'
                && $context['connection_id'] === $connection->id
                && ! array_key_exists('assinatura', $context)),
        )->once();
    }

    public function test_logs_missing_webhook_token_without_exposing_credentials(): void
    {
        Log::spy();
        $connection = $this->bankSlip->connection;
        $connection->update(['credentials' => [...$connection->credentials, 'webhook_token' => 'private-token']]);

        $this->postJson(route('webhook.bank-slips', ['connection' => $connection]), [
            'identificacao' => $this->bankSlip->provider_identification,
            'evento' => 'GERACAO',
            'status' => ['codigo' => 2],
        ])->assertOk()->assertJson(['ok' => false]);

        Log::shouldHaveReceived('warning')->with(
            'BankSlipWebhookController: token rejeitado',
            Mockery::on(fn (array $context): bool => $context['reason'] === 'token_missing'
                && $context['identification'] === $this->bankSlip->provider_identification
                && ! str_contains(json_encode($context), 'private-token')),
        )->once();
        $this->assertDatabaseCount('bank_slip_events', 0);
    }

    public function test_webhook_after_operational_reset_records_unmatched_event_without_recreating_financial_data(): void
    {
        $connection = $this->bankSlip->connection;
        $identification = $this->bankSlip->provider_identification;
        $plan = app(CompanyOperationalResetService::class)->plan($this->company->id);
        $this->assertSame([], $plan['blockers']);
        $this->assertSame(1000.0, $plan['banking']['bank_slips'][0]->amount);
        app(CompanyOperationalResetService::class)->execute($this->company->id);

        $payload = [
            'evento_id' => 'payment-after-reset',
            'evento' => 'BAIXA',
            'identificacao' => $identification,
            'cnpj_cpf' => $this->company->document_number,
            'assinatura' => $this->webhookSignature(),
            'valor' => 1000,
            'status' => ['codigo' => '3', 'mensagem' => 'Liquidado'],
        ];
        $this->postJson(route('webhook.bank-slips', ['connection' => $connection]), $payload)
            ->assertOk()->assertJson(['ok' => true]);
        // Repeated notifications must still deduplicate after the local charge was removed.
        $this->postJson(route('webhook.bank-slips', ['connection' => $connection]), $payload)
            ->assertOk()->assertJson(['ok' => true]);

        $event = BankSlipEvent::query()->sole();
        $this->assertNull($event->bank_slip_id);
        $this->assertNotNull($event->processed_at);
        $this->assertSame('Evento recebido sem boleto local correspondente.', $event->error);
        foreach (['bank_slips', 'invoices', 'account_receivables', 'account_receivable_installments',
            'account_receivable_installment_payments', 'cash_movements'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseHas('bank_account_connections', ['id' => $connection->id]);
        $this->assertSame(0.0, $this->financialAccount->fresh()->current_balance);
    }

    public function test_processes_generation_webhook_payload_without_event_id(): void
    {
        config(['app.debug' => true]);
        Log::spy();
        $this->bankSlip->update(['status' => BankSlipStatus::PROCESSING]);

        $payload = [
            'evento' => 'GERACAO',
            'identificacao' => $this->bankSlip->provider_identification,
            'cnpj_cpf' => '12.345.678/0001-88',
            'status' => [
                'codigo' => 2,
                'mensagem' => 'Gerado com sucesso',
            ],
            'detalhes' => [],
            'pdf' => 'https://integrabancos.s3.amazonaws.com/boletos/1/364/boleto-44966508.pdf',
            'qrcode' => 'ZGF...c9PQ==',
            'linha_digitavel' => '00000.00000 00000.000000 00000.000000 0 00000000000000',
            'pix_copia_cola' => null,
            'assinatura' => $this->webhookSignature(),
        ];
        $connection = BankAccountConnection::query()->findOrFail($this->bankSlip->bank_account_connection_id);
        $event = app(BankSlipWebhookService::class)->ingest(
            $connection,
            $payload,
            (string) json_encode($payload),
        );

        $this->assertNotNull($event);
        $this->assertSame(BankSlipStatus::REGISTERED, $this->bankSlip->fresh()->status);
        $this->assertSame($payload['pdf'], $this->bankSlip->fresh()->pdf_url);
        $this->assertSame($payload['linha_digitavel'], $this->bankSlip->fresh()->digitable_line);
        $this->assertSame($payload['qrcode'], data_get($this->bankSlip->fresh()->provider_payload, 'qrcode'));
        Log::shouldHaveReceived('log')->with(
            'info',
            'ProcessBankSlipWebhookJob: processamento finalizado',
            Mockery::on(fn (array $context): bool => $context['identification'] === $payload['identificacao']
                && $context['previous_status'] === 'processing'
                && $context['current_status'] === 'registered'
                && $context['processing_status'] === 'processed'),
        )->once();
    }

    public function test_processes_integrabancos_paid_payload_and_updates_receivable(): void
    {
        $this->bankSlip->update(['amount' => 35]);
        $installment = $this->bankSlip->installment()->firstOrFail();
        $installment->update([
            'original_amount' => 35,
            'due_amount' => 35,
            'received_amount' => 0,
            'balance_amount' => 35,
        ]);

        $payload = [
            'identificacao' => $this->bankSlip->provider_identification,
            'valor' => '35.00',
            'data_hora' => '2026-10-01 12:00:00',
            'status' => [
                'codigo' => 3,
                'mensagem' => 'Pago/Liquidado',
            ],
            'detalhes' => [],
            'cnpj_cpf' => $this->company->document_number,
            'evento' => 'ATUALIZACAO',
            'assinatura' => $this->webhookSignature(),
        ];
        $connection = $this->bankSlip->connection()->firstOrFail();

        $event = app(BankSlipWebhookService::class)->ingest(
            $connection,
            $payload,
            (string) json_encode($payload),
        );

        $this->assertNotNull($event);

        (new ProcessBankSlipWebhookJob($event->id))->handle(app(AccountReceivableService::class));

        $installment = $installment->fresh();
        $receivable = $installment->accountReceivable()->firstOrFail()->fresh();

        $this->assertSame(0.0, (float) $installment->balance_amount);
        $this->assertSame(AccountReceivableStatus::RECEIVED, $installment->status);
        $this->assertTrue((bool) $receivable->paid);
        $this->assertSame(35.0, (float) $receivable->paid_amount);
        $this->assertSame(BankSlipStatus::PAID, $this->bankSlip->fresh()->status);
        $this->assertNotNull($event->fresh()->processed_at);
    }

    public function test_cancels_active_slip_when_company_preference_is_enabled(): void
    {
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('cancel')
            ->once()
            ->with([
                'codigo_banco' => '999',
                'identificacao' => 'BS-TEST-001',
                'motivo' => 'Cancelamento solicitado pela empresa.',
            ])
            ->andReturn(['sucesso' => true, 'codigo' => 4, 'evento_id' => 'cancel-1']);
        app()->instance(IntegraBancosClientInterface::class, $client);

        CompanyPreference::setCancelBankSlipsWhenInvoiceCancelled(true, $this->company->id);

        (new ScheduleBankSlipCancellationJob(
            $this->bankSlip->installment()->first()->accountReceivable->invoice_id
        ))->handle();

        $this->assertSame(BankSlipStatus::CANCEL_PENDING, $this->bankSlip->fresh()->status);
        $this->assertNull($this->bankSlip->fresh()->canceled_at);
        $this->assertSame('cancel-1', $this->bankSlip->fresh()->provider_operation_id);
    }

    public function test_registers_pending_slip_after_invoice_schedule(): void
    {
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('generate')
            ->once()
            ->with(Mockery::on(function (array $payload): bool {
                return $payload['numero'] === (string) $this->bankSlip->id
                    && $payload['identificacao'] === 'BS-TEST-001'
                    && $payload['codigo_banco'] === '999'
                    && $payload['pagamento']['valor'] === '1000.00'
                    && $payload['pagamento']['data_vencimento'] === '2026-10-01'
                    && $payload['pagador']['cpf'] === '12345678901';
            }))
            ->andReturn([
                'sucesso' => true,
                'identificacao' => 'BS-TEST-001',
                'id' => 'charge-001',
                'pdf' => 'https://bank.test/boletos/001.pdf',
                'linha_digitavel' => '00190500954014481606906809350314337370000000100',
                'codigo_barras' => '00193373700000001000500940144816060680935031',
                'status' => ['codigo' => '2', 'mensagem' => 'Gerado'],
            ]);
        app()->instance(IntegraBancosClientInterface::class, $client);

        CompanyEntitlement::create([
            'company_id' => $this->company->id,
            'feature' => 'bank_slip_issuance',
            'enabled' => true,
        ]);
        $invoice = $this->bankSlip->installment()->first()->accountReceivable->invoice;
        $invoice->update(['auto_bank_slip_issuance' => true]);
        $this->bankSlip->installment()->update(['auto_bank_slip_issuance' => true]);
        $this->bankSlip->update(['status' => BankSlipStatus::PENDING_REGISTRATION->value]);

        (new ScheduleBankSlipIssuanceJob($invoice->id))->handle(app(BankSlipIssuanceService::class));

        $this->assertSame(BankSlipStatus::REGISTERED, $this->bankSlip->fresh()->status);
        $this->assertSame('charge-001', $this->bankSlip->fresh()->provider_charge_id);
        $this->assertSame('https://bank.test/boletos/001.pdf', $this->bankSlip->fresh()->pdf_url);
    }

    public function test_marks_slip_as_failed_when_provider_returns_success_false(): void
    {
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('generate')
            ->once()
            ->andReturn([
                'sucesso' => false,
                'codigo' => 1,
                'mensagem' => 'JSON com erros nos campos.',
                'erros' => [[
                    'campo' => 'numero',
                    'erro' => 'A propriedade numero é obrigatória',
                ]],
            ]);
        app()->instance(IntegraBancosClientInterface::class, $client);

        $this->bankSlip->update(['status' => BankSlipStatus::PENDING_REGISTRATION->value]);

        (new RegisterBankSlipJob($this->bankSlip->id))->handle(app(BankSlipProviderRegistry::class));

        $bankSlip = $this->bankSlip->fresh();

        $this->assertSame(BankSlipStatus::REGISTRATION_FAILED, $bankSlip->status);
        $this->assertSame('1', $bankSlip->provider_response_code);
        $this->assertNull($bankSlip->provider_status_code);
        $this->assertSame(
            'JSON com erros nos campos. | numero: A propriedade numero é obrigatória',
            $bankSlip->provider_status_message,
        );
        $this->assertStringContainsString('JSON com erros nos campos.', (string) $bankSlip->last_error);
        $this->assertTrue($bankSlip->providerResponseFailed());
    }

    public function test_exposes_pdf_from_nested_provider_payload_when_column_is_empty(): void
    {
        $this->bankSlip->update([
            'provider_payload' => [
                'sucesso' => true,
                'dados' => [
                    'pdf' => 'https://bank.test/boletos/001.pdf',
                ],
            ],
        ]);

        $this->assertSame('https://bank.test/boletos/001.pdf', $this->bankSlip->fresh()->pdf_url);
    }

    public function test_queries_provider_and_updates_boleto_documents(): void
    {
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('query')
            ->once()
            ->with(['codigo_banco' => '999', 'identificacao' => 'BS-TEST-001'])
            ->andReturn([
                'sucesso' => true,
                'codigo' => 10,
                'mensagem' => 'Cobranca gerada.',
                'dados' => [
                    'identificacao' => 'BS-TEST-001',
                    'pdf' => 'https://bank.test/boletos/001-atualizado.pdf',
                    'linha_digitavel' => '00190500954014481606906809350314337370000000100',
                    'codigo_barras' => '00193373700000001000500940144816060680935031',
                    'status' => [
                        'codigo' => 2,
                        'mensagem' => 'Gerado com sucesso',
                    ],
                ],
            ]);
        app()->instance(IntegraBancosClientInterface::class, $client);

        (new QueryBankSlipJob($this->bankSlip->id))->handle(app(BankSlipProviderRegistry::class));

        $bankSlip = $this->bankSlip->fresh();

        $this->assertSame(BankSlipStatus::REGISTERED, $bankSlip->status);
        $this->assertSame('2', $bankSlip->provider_status_code);
        $this->assertSame('Gerado com sucesso', $bankSlip->provider_status_message);
        $this->assertSame('https://bank.test/boletos/001-atualizado.pdf', $bankSlip->pdf_url);
        $this->assertNotNull($bankSlip->last_synchronized_at);
    }

    public function test_manually_prepares_boleto_for_receivable_without_invoice(): void
    {
        $receivable = $this->bankSlip->installment()->first()->accountReceivable;
        $receivable->update([
            'invoice_id' => null,
            'payment_method' => PaymentMethod::BANK_SLIP->value,
        ]);
        $this->bankSlip->delete();

        $installment = $receivable->installments()->first();
        $installment->update(['financial_account_id' => null]);

        CompanyEntitlement::create([
            'company_id' => $this->company->id,
            'feature' => 'bank_slip_issuance',
            'enabled' => true,
        ]);

        $updatedInstallment = app(AccountReceivableService::class)->updateInstallment($installment, [
            'financial_account_id' => $this->financialAccount->id,
        ]);

        $payment = app(AccountReceivableService::class)->registerInstallmentPayment($updatedInstallment, 400, '2026-09-30', [
            'financial_account_id' => $this->financialAccount->id,
        ]);
        $this->assertNotNull($payment);

        $bankSlip = app(BankSlipIssuanceService::class)->prepareBankSlip(
            $updatedInstallment->fresh(),
            requireAutomaticIssuance: false,
        );

        $this->assertNotNull($bankSlip);
        $this->assertNull($receivable->fresh()->invoice_id);
        $this->assertSame($this->financialAccount->id, $bankSlip->connection->financial_account_id);
        $this->assertSame($installment->id, $bankSlip->account_receivable_installment_id);
        $this->assertSame(BankSlipStatus::PENDING_REGISTRATION, $bankSlip->status);
        $this->assertSame(600.0, $bankSlip->amount);
        $this->assertSame($this->financialAccount->id, $bankSlip->financial_account_id);
    }

    public function test_boleto_confirmation_links_to_automatic_receipt_without_creating_another_movement(): void
    {
        $installment = $this->bankSlip->installment;
        $installment->accountReceivable->update([
            'auto_register_receipt_on_due_date' => true,
            'auto_receipt_financial_account_id' => $this->financialAccount->id,
        ]);
        $this->artisan('account-receivables:process-auto-receipts', ['--date' => '2026-10-01'])->assertSuccessful();
        $payment = $installment->payments()->sole();
        $this->assertSame($this->bankSlip->id, $payment->bank_slip_id);
        $this->assertNull($payment->bank_confirmed_at);
        $event = $this->createPaymentEvent('automatic-confirmation', 1000);

        (new ProcessBankSlipWebhookJob($event->id))->handle(app(AccountReceivableService::class));
        (new ProcessBankSlipWebhookJob($event->id))->handle(app(AccountReceivableService::class));

        $this->assertSame(BankSlipStatus::PAID, $this->bankSlip->fresh()->status);
        $this->assertSame($event->id, $payment->fresh()->bank_slip_event_id);
        $this->assertNotNull($payment->fresh()->bank_confirmed_at);
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    private function createPaymentEvent(string $providerEventId, float $amount): BankSlipEvent
    {
        return BankSlipEvent::create([
            'company_id' => $this->company->id,
            'bank_account_connection_id' => $this->bankSlip->bank_account_connection_id,
            'billing_provider_id' => $this->bankSlip->connection->billing_provider_id,
            'bank_slip_id' => $this->bankSlip->id,
            'provider_event_id' => $providerEventId,
            'event_type' => 'ATUALIZACAO',
            'provider_status_code' => '3',
            'amount' => $amount,
            'payload' => ['status' => ['codigo' => '3'], 'data_hora' => '2026-10-01 12:00:00'],
            'received_at' => now(),
        ]);
    }

    private function webhookSignature(): string
    {
        $iv = random_bytes(16);
        $encryptedTimestamp = openssl_encrypt(
            (string) time(),
            'aes-128-cbc',
            self::TEST_WEBHOOK_ENCRYPTION_KEY,
            OPENSSL_RAW_DATA,
            $iv,
        );

        $this->assertIsString($encryptedTimestamp);

        return base64_encode($iv
            .hash_hmac('sha256', $encryptedTimestamp, self::TEST_WEBHOOK_ENCRYPTION_KEY, true)
            .$encryptedTimestamp);
    }
}
