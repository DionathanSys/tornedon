<?php

namespace Tests\Feature\Services\Financial;

use App\Filament\Clusters\Financial\Resources\BankSlips\Pages\ListBankSlips;
use App\Jobs\CancelBankSlipJob;
use App\Jobs\QueryBankSlipJob;
use App\Jobs\RegisterBankSlipJob;
use App\Jobs\UpdateBankSlipJob;
use App\Models\Bank;
use App\Models\BankAccountConnection;
use App\Models\BankingEvent;
use App\Models\BankSlip;
use App\Models\BankSlipRequest;
use App\Models\BillingProvider;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\Partner;
use App\Models\User;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Services\Financial\Banking\BankChargeLifecycleService;
use App\Services\Financial\Banking\BankingEventService;
use App\Services\Financial\Banking\BankingOperationService;
use App\Services\Financial\Banking\BankSlipProviderRegistry;
use App\Services\Financial\Banking\BankSlipRecoveryService;
use App\Services\Financial\Banking\BankSlipRequestService;
use App\Services\Financial\Banking\DTO\BankSlipProviderResult;
use App\Services\Financial\Banking\Providers\IntegraBancosClientInterface;
use App\Services\Financial\Banking\Providers\IntegraBancosPayloadBuilder;
use App\Services\Financial\Banking\Providers\IntegraBancosResponse;
use App\Services\Financial\Banking\Providers\IntegraBancosTokenManager;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BankSlipRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private BankAccountConnection $connection;

    private BankSlip $slip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->user = User::factory()->create();
        $this->company = Company::factory()->create();
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $account = FinancialAccount::create(['company_id' => $this->company->id, 'name' => 'Banco', 'type' => 'bank', 'is_active' => true, 'opening_balance' => 0]);
        $bank = Bank::firstOrCreate(['code' => '461'], ['name' => 'Asaas']);
        $this->connection = BankAccountConnection::create([
            'company_id' => $this->company->id, 'financial_account_id' => $account->id, 'bank_id' => $bank->id,
            'billing_provider_id' => BillingProvider::where('key', 'integrabancos')->sole()->id,
            'environment' => 'sandbox', 'status' => 'active',
        ]);
        $category = FinancialCategory::create(['company_id' => $this->company->id, 'name' => 'Receita', 'is_active' => true, 'allow_receivable' => true, 'allow_cash_movement' => true]);
        $customer = Partner::create(['name' => 'Pagador', 'document_type' => 'CPF', 'document_number' => '12345678901', 'created_by' => $this->user->id]);
        $customer->companies()->attach($this->company, ['is_active' => true, 'type' => '["customer"]']);
        $service = app(AccountReceivableService::class);
        $receivable = $service->create([
            'company_id' => $this->company->id, 'customer_id' => $customer->id, 'due_date' => '2027-01-10',
            'due_amount' => 100, 'payment_method' => 'boleto', 'financial_category_id' => $category->id,
            'financial_account_id' => $account->id,
        ], $this->user->id);
        $this->assertNotNull($receivable, $service->getMessageUser());
        $this->slip = BankSlip::create([
            'company_id' => $this->company->id, 'bank_account_connection_id' => $this->connection->id,
            'financial_account_id' => $account->id, 'account_receivable_installment_id' => $receivable->installments()->sole()->id,
            'provider_identification' => 'RECOVERY-001', 'amount' => 100, 'due_date' => '2027-01-10', 'status' => 'pending_registration',
        ]);
    }

    private function selectBank(string $code): void
    {
        $bank = Bank::firstOrCreate(['code' => $code], ['name' => 'Banco '.$code]);
        $this->connection->update(['bank_id' => $bank->id]);
    }

    private function pending(string $status = 'processing'): void
    {
        $this->slip->forceFill([
            'status' => $status, 'operation_kind' => match ($status) {
                'update_pending' => 'update', 'cancel_pending' => 'cancel', default => 'register'
            },
            'operation_attempt_id' => (string) Str::uuid(), 'operation_status' => 'sending',
            'request_sent_at' => now()->subHours(4), 'updated_at' => now()->subHours(4),
        ])->save();
        $request = app(BankSlipRequestService::class)->prepare($this->slip, $this->slip->operation_kind, $this->user->id);
        $request->update(['sent_at' => now()->subHours(4), 'due_at' => now(), 'completed_at' => $status === 'registered' ? now() : null]);
    }

    private function client(): MockInterface
    {
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldNotReceive('generate');
        $client->shouldNotReceive('update');
        $client->shouldNotReceive('cancel');
        app()->instance(IntegraBancosClientInterface::class, $client);

        return $client;
    }

    private function registeredResponse(array $data = []): array
    {
        return ['sucesso' => true, 'codigo' => 10, '_http_status' => 200, 'dados' => [
            'status' => ['codigo' => 2], 'pdf' => 'https://bank.test/boleto.pdf', 'linha_digitavel' => '123456789', ...$data,
        ]];
    }

    public static function dateOnlyBanks(): array
    {
        return ['BB' => ['1'], 'Efí' => ['364'], 'Sicoob' => ['756'], 'Sicredi' => ['748']];
    }

    #[DataProvider('dateOnlyBanks')]
    public function test_date_only_banks_do_not_send_a_value(string $bank): void
    {
        $this->selectBank($bank);
        $payload = app(IntegraBancosPayloadBuilder::class)->buildUpdate($this->slip->fresh(), [
            'data_vencimento' => '2027-01-20', 'valor' => '100.00',
        ]);
        $this->assertSame('2027-01-20', $payload['data_vencimento']);
        $this->assertArrayNotHasKey('valor', $payload);
    }

    #[DataProvider('dateOnlyBanks')]
    public function test_unsupported_value_change_is_blocked_before_scheduling(string $bank): void
    {
        Queue::fake();
        $this->selectBank($bank);
        $this->slip->update(['status' => 'registered']);
        $service = app(AccountReceivableService::class);
        $this->assertNotNull($service->updateInstallment($this->slip->installment, ['original_amount' => 120, 'due_amount' => 120]));
        try {
            app(BankingOperationService::class)->requestUpdate($this->slip, $this->company->id, $this->user, 'Acordo de alteração do valor do boleto.');
            $this->fail('O banco não permite alteração do valor.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('valor', $exception->errors());
        }
        $this->assertSame('registered', $this->slip->fresh()->status->value);
        $this->assertSame(100.0, (float) $this->slip->fresh()->amount);
        Queue::assertNotPushed(UpdateBankSlipJob::class);
    }

    public function test_inter_update_is_hidden_and_rejected_by_the_service(): void
    {
        Queue::fake();
        $this->selectBank('77');
        $this->slip->update(['status' => 'registered']);
        Livewire::test(ListBankSlips::class)->assertTableActionHidden('synchronize_installment', $this->slip);
        $this->expectException(ValidationException::class);
        app(BankingOperationService::class)->requestUpdate($this->slip, $this->company->id, $this->user, 'Não utilizar capacidade contraditória do banco.');
    }

    public function test_supported_value_update_is_preserved_in_the_payload(): void
    {
        foreach (['461', '341'] as $bank) {
            $this->selectBank($bank);
            $payload = app(IntegraBancosPayloadBuilder::class)->buildUpdate($this->slip->fresh(), [
                'data_vencimento' => '2027-01-20', 'valor' => '123.45',
            ]);
            $this->assertSame('123.45', $payload['valor']);
        }
    }

    public function test_unsupported_boleto_cancellation_is_hidden_and_rejected_by_service(): void
    {
        Queue::fake();
        $this->selectBank('33');
        $this->slip->update(['status' => 'registered']);
        Livewire::test(ListBankSlips::class)->assertTableActionHidden('cancel_charge', $this->slip);
        $this->expectException(ValidationException::class);
        app(BankChargeLifecycleService::class)->cancel($this->slip, $this->company->id, $this->user, 'O banco não oferece cancelamento nesta integração.');
    }

    public function test_date_only_update_is_confirmed_without_inventing_a_new_amount(): void
    {
        Queue::fake();
        $this->selectBank('364');
        $this->slip->update(['status' => 'registered']);
        $this->assertNotNull(app(AccountReceivableService::class)->updateInstallment($this->slip->installment, ['due_date' => '2027-01-20']));
        app(BankingOperationService::class)->requestUpdate($this->slip, $this->company->id, $this->user, 'Alteração somente do vencimento do boleto.');
        $this->assertSame(['data_vencimento' => '2027-01-20'], $this->slip->fresh()->pending_update);
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('update')->once()->with([
            'codigo_banco' => '364', 'identificacao' => 'RECOVERY-001', 'data_vencimento' => '2027-01-20',
        ])->andReturn(['sucesso' => true, 'codigo' => 4]);
        $client->shouldReceive('query')->once()->andReturn($this->registeredResponse(['data_vencimento' => '2027-01-20']));
        app()->instance(IntegraBancosClientInterface::class, $client);
        (new UpdateBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $this->assertSame('registered', $this->slip->fresh()->status->value);
        $this->assertSame(100.0, (float) $this->slip->fresh()->amount);
        $this->assertSame('2027-01-20', $this->slip->fresh()->due_date->toDateString());
        $this->assertNull($this->slip->fresh()->pending_update);
    }

    public function test_unexpected_value_during_date_update_remains_in_review(): void
    {
        $this->slip->update(['status' => 'update_pending', 'operation_kind' => 'update', 'operation_status' => 'pending',
            'pending_update' => ['data_vencimento' => '2027-01-20']]);
        $response = $this->registeredResponse(['data_vencimento' => '2027-01-20', 'valor' => 120]);
        $this->client()->shouldReceive('query')->twice()->andReturn($response, [...$response, 'mensagem' => 'Consulta posterior']);

        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $this->assertSame('needs_review', $this->slip->fresh()->status->value);
        $this->assertSame(100.0, (float) $this->slip->fresh()->amount);
        $this->assertNotNull($this->slip->fresh()->pending_update);
        $this->assertDatabaseHas('banking_events', ['bank_slip_id' => $this->slip->id, 'status' => 'needs_review']);
    }

    public function test_scanner_reserves_only_one_query_until_lease_expires(): void
    {
        Queue::fake();
        $this->pending();
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 1')->assertSuccessful();
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 0')->assertSuccessful();
        Queue::assertPushed(QueryBankSlipJob::class, 1);
        Queue::assertNotPushed(RegisterBankSlipJob::class);
        $this->assertNotNull($this->slip->requests()->sole()->query_dispatched_at);
        $this->assertSame(0, $this->slip->fresh()->recovery_attempts);
        $this->travel(16)->minutes();
        app(BankSlipRecoveryService::class)->dispatchDue(100);
        // Once the publication lease and unique lock expire, an abandoned query is recoverable.
        Queue::assertPushed(QueryBankSlipJob::class, 2);
    }

    public function test_scanner_waits_four_hours_from_send_and_respects_batch_size(): void
    {
        Queue::fake();
        $this->pending();
        $other = $this->slip->replicate();
        $other->provider_identification = 'RECOVERY-002';
        $other->save();
        app(BankSlipRequestService::class)->prepare($other, 'register', $this->user->id)
            ->update(['sent_at' => now(), 'due_at' => now()->addHours(4)]);
        $this->slip->requests()->sole()->update(['sent_at' => now(), 'due_at' => now()->addHours(4)]);
        $this->slip->touch();
        $this->artisan('bank-slips:recover --limit=1')->expectsOutputToContain('agendadas: 0')->assertSuccessful();
        $this->travel(239)->minutes();
        $this->artisan('bank-slips:recover --limit=1')->expectsOutputToContain('agendadas: 0')->assertSuccessful();
        $this->travel(1)->minutes();
        $this->artisan('bank-slips:recover --limit=1')->expectsOutputToContain('agendadas: 1')->assertSuccessful();
        Queue::assertPushed(QueryBankSlipJob::class, 1);
    }

    public function test_scanner_excludes_unsent_terminal_review_and_foreign_connection_records(): void
    {
        Queue::fake();
        foreach (['pending_registration', 'paid', 'partially_paid', 'canceled', 'registration_failed', 'needs_review'] as $status) {
            $copy = $this->slip->replicate();
            $copy->forceFill(['status' => $status, 'provider_identification' => 'RECOVERY-'.$status, 'request_sent_at' => now()->subHour(), 'updated_at' => now()->subHour()])->save();
        }
        $this->pending();
        $this->slip->forceFill(['company_id' => Company::factory()->create()->id])->save();
        $this->travel(2)->minutes();
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 0')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_recovery_queries_a_lost_registration_without_issuing_another_title(): void
    {
        $this->pending('uncertain');
        $this->client()->shouldReceive('query')->once()->andReturn($this->registeredResponse());

        (new QueryBankSlipJob($this->slip->id, automatic: true))->handle(app(BankSlipProviderRegistry::class));

        $charge = $this->slip->fresh();
        $this->assertSame('registered', $charge->status->value);
        $this->assertNotNull($charge->last_query_attempt_at);
        $this->assertNull($charge->next_query_at);
        $this->assertSame(1, $charge->recovery_attempts);
        $this->assertDatabaseCount('bank_slips', 1);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_pending_response_does_not_repeat_the_single_automatic_query(): void
    {
        $this->pending();
        $client = $this->client();
        $client->shouldReceive('query')->once()->andReturn(['sucesso' => true, 'codigo' => 4]);
        $job = new QueryBankSlipJob($this->slip->id, automatic: true);
        $job->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame(1, $this->slip->fresh()->recovery_attempts);
        $this->assertNull($this->slip->fresh()->next_query_at);
        $job->handle(app(BankSlipProviderRegistry::class));
        $this->assertDatabaseCount('notifications', 0);
        $this->assertNotNull($this->slip->fresh()->recovery_exhausted_at);
        $this->assertSame('processing', $this->slip->fresh()->status->value);
        $job->handle(app(BankSlipProviderRegistry::class));

        $client->shouldReceive('query')->once()->andReturn($this->registeredResponse());
        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $this->assertNull($this->slip->fresh()->recovery_exhausted_at);
        $this->assertSame('registered', $this->slip->fresh()->status->value);
        $this->assertSame(1, $this->slip->fresh()->recovery_attempts);
        $this->assertNotNull($this->slip->requests()->sole()->query_attempted_at);
    }

    public function test_failed_query_notifies_the_requester_and_is_never_repeated(): void
    {
        $this->pending('uncertain');
        $this->client()->shouldReceive('query')->once()->andThrow(new \RuntimeException('Timeout da consulta'));
        $job = new QueryBankSlipJob($this->slip->id, automatic: true);
        $job->handle(app(BankSlipProviderRegistry::class));
        $job->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame(1, $this->slip->fresh()->recovery_attempts);
        $this->assertNull($this->slip->fresh()->next_query_at);
        $this->assertSame(1, $this->user->notifications()->count());
        $this->assertSame('uncertain', $this->slip->fresh()->status->value);
    }

    public function test_query_with_busy_lock_is_released_without_claiming_an_api_attempt(): void
    {
        $this->pending();
        $lock = Cache::lock('banking-charge:boleto:'.$this->slip->id, 330);
        $this->assertTrue($lock->get());
        try {
            $job = (new QueryBankSlipJob($this->slip->id, automatic: true))->withFakeQueueInteractions();
            $job->handle(app(BankSlipProviderRegistry::class));
            $job->assertReleased(60);
            $this->assertNull($this->slip->fresh()->last_query_attempt_at);
            $this->assertSame(0, $this->slip->fresh()->recovery_attempts);
        } finally {
            $lock->release();
        }
    }

    public function test_suspended_connection_keeps_querying_history_but_cannot_update(): void
    {
        $this->pending();
        $this->connection->update(['status' => 'suspended']);
        $this->client()->shouldReceive('query')->once()->andReturn($this->registeredResponse());
        (new QueryBankSlipJob($this->slip->id, automatic: true))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('registered', $this->slip->fresh()->status->value);
        $this->expectException(ValidationException::class);
        app(BankingOperationService::class)->requestUpdate($this->slip, $this->company->id, $this->user, 'Emissão suspensa permite somente acompanhamento.');
    }

    public function test_connection_rate_limit_releases_query_without_counting_an_attempt(): void
    {
        $this->pending();
        config(['banking.recovery.queries_per_connection_per_minute' => 1]);
        RateLimiter::hit('banking-query:connection:'.$this->connection->id, 60);
        $job = (new QueryBankSlipJob($this->slip->id, automatic: true))->withFakeQueueInteractions();
        $job->handle(app(BankSlipProviderRegistry::class));
        $job->assertReleased(60);
        $this->assertNull($this->slip->fresh()->last_query_attempt_at);
        $this->assertSame(0, $this->slip->fresh()->recovery_attempts);
    }

    public function test_automatic_cancellation_recovery_only_queries_title_once(): void
    {
        $this->pending('cancel_pending');
        $this->slip->update(['operation_kind' => 'cancel', 'provider_operation_id' => 'cancel-1']);
        $client = $this->client();
        $client->shouldNotReceive('queryEvent');
        $client->shouldReceive('query')->once()->andReturn($this->registeredResponse());
        (new QueryBankSlipJob($this->slip->id, automatic: true))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('cancel_pending', $this->slip->fresh()->status->value);
        $this->assertNull($this->slip->fresh()->next_query_at);
        (new QueryBankSlipJob($this->slip->id, automatic: true))->handle(app(BankSlipProviderRegistry::class));
        $client->shouldReceive('query')->once()->andReturn(['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 4]]]);
        $this->slip->update(['provider_operation_id' => null]);
        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('canceled', $this->slip->fresh()->status->value);
        $this->assertNull($this->slip->fresh()->next_query_at);
    }

    public function test_event_and_title_queries_share_the_connection_rate_limit(): void
    {
        config(['banking.recovery.queries_per_connection_per_minute' => 1]);
        $this->pending('cancel_pending');
        $this->slip->update(['operation_kind' => 'cancel', 'provider_operation_id' => 'cancel-1']);
        $client = $this->client();
        $client->shouldReceive('queryEvent')->once()->andReturn(['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 5]]]);
        $client->shouldNotReceive('query');
        $job = (new QueryBankSlipJob($this->slip->id))->withFakeQueueInteractions();
        $job->handle(app(BankSlipProviderRegistry::class));
        $job->assertReleased(60);
        $this->assertSame('cancel_pending', $this->slip->fresh()->status->value);
        $this->assertSame(0, $this->slip->fresh()->recovery_attempts);

        $this->travel(61)->seconds();
        $this->client()->shouldReceive('query')->once()->andReturn(['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 4]]]);
        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('canceled', $this->slip->fresh()->status->value);
    }

    public function test_late_event_query_does_not_confirm_a_newer_instruction(): void
    {
        $this->pending('update_pending');
        $this->slip->update(['operation_kind' => 'update', 'operation_attempt_id' => 'old-attempt', 'provider_operation_id' => 'old-event',
            'pending_update' => ['data_vencimento' => '2027-01-20']]);
        $client = $this->client();
        $client->shouldReceive('queryEvent')->once()->andReturnUsing(function (): array {
            $this->slip->update(['operation_attempt_id' => 'new-attempt', 'provider_operation_id' => 'new-event', 'operation_status' => 'sending']);

            return ['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 5]]];
        });
        $client->shouldReceive('query')->once()->andReturn($this->registeredResponse(['data_vencimento' => '2027-01-10']));

        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $this->assertSame('update_pending', $this->slip->fresh()->status->value);
        $this->assertSame('sending', $this->slip->fresh()->operation_status);
        $this->assertSame('new-event', $this->slip->fresh()->provider_operation_id);
        $event = BankingEvent::where('bank_slip_id', $this->slip->id)->where('operation', 'event_query')->sole();
        $this->assertSame('processed', $event->status);
        $this->assertSame('superseded_operation', $event->payload['ignored_reason']);
    }

    public function test_paid_observation_is_not_discarded_when_operation_context_changes(): void
    {
        $this->pending('uncertain');
        $this->slip->update(['operation_attempt_id' => 'old-attempt']);
        $this->client()->shouldReceive('query')->once()->andReturnUsing(function (): array {
            $this->slip->update(['operation_attempt_id' => 'new-attempt']);

            return ['sucesso' => true, 'codigo' => 10, 'dados' => ['status' => ['codigo' => 3],
                'valor_pago' => 100, 'data_pagamento' => '2026-12-14']];
        });

        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));

        $this->assertSame('paid', $this->slip->fresh()->status->value);
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_new_update_resets_an_exhausted_recovery_cycle(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'registered', 'recovery_attempts' => 8, 'recovery_exhausted_at' => now()]);
        $this->assertNotNull(app(AccountReceivableService::class)->updateInstallment($this->slip->installment, ['due_date' => '2027-01-20']));
        app(BankingOperationService::class)->requestUpdate($this->slip, $this->company->id, $this->user, 'Novo acordo de vencimento confirmado pelo cliente.');

        $this->assertSame('update_pending', $this->slip->fresh()->status->value);
        $this->assertSame(0, $this->slip->fresh()->recovery_attempts);
        $this->assertNull($this->slip->fresh()->recovery_exhausted_at);
        Queue::assertPushed(UpdateBankSlipJob::class, 1);
    }

    public function test_old_serialized_manual_query_does_not_require_the_new_automatic_flag(): void
    {
        $this->pending();
        $this->slip->update(['recovery_attempts' => 8, 'recovery_exhausted_at' => now()]);
        $payload = serialize(new QueryBankSlipJob($this->slip->id));
        $this->assertStringNotContainsString('automatic', $payload);
        $this->client()->shouldReceive('query')->once()->andReturn(['sucesso' => true, 'codigo' => 4]);

        unserialize($payload)->handle(app(BankSlipProviderRegistry::class));

        $this->assertSame(8, $this->slip->fresh()->recovery_attempts);
        $this->assertNotNull($this->slip->fresh()->recovery_exhausted_at);
        $this->assertNotNull($this->slip->fresh()->last_query_attempt_at);
    }

    public function test_registered_confirmation_cancels_automatic_query_even_when_pdf_is_missing(): void
    {
        Queue::fake();
        $this->pending('registered');
        $this->slip->forceFill(['digitable_line' => '123456789', 'updated_at' => now()->subMinutes(2)])->save();
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 0')->assertSuccessful();
        $this->client()->shouldReceive('query')->once()->andReturn($this->registeredResponse());
        (new QueryBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame('https://bank.test/boleto.pdf', $this->slip->fresh()->pdf_url);
        $this->assertNull($this->slip->fresh()->next_query_at);
        Queue::assertNotPushed(RegisterBankSlipJob::class);
    }

    public function test_disable_switch_and_invalid_limit_do_not_publish_queries(): void
    {
        Queue::fake();
        $this->pending();
        config(['banking.recovery.enabled' => false]);
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 0')->assertSuccessful();
        $this->artisan('bank-slips:recover --limit=0')->assertFailed();
        Queue::assertNothingPushed();
    }

    private function observe(array $body, string $operation, string $source): void
    {
        app(BankingEventService::class)->observe($this->slip, new BankSlipProviderResult(
            successful: IntegraBancosResponse::accepted($body), retryable: IntegraBancosResponse::uncertain($body),
            httpStatus: IntegraBancosResponse::httpStatus($body), payload: $body,
            responseCode: IntegraBancosResponse::code($body), statusCode: IntegraBancosResponse::status($body),
        ), $operation, $source);
    }

    public function test_intermediate_webhook_does_not_restart_the_four_hour_deadline(): void
    {
        Queue::fake();
        $this->pending();
        $request = $this->slip->requests()->sole();
        $request->update(['sent_at' => now(), 'due_at' => now()->addHours(4)]);
        $deadline = $request->fresh()->due_at->toDateTimeString();
        $this->travel(3)->hours();
        $this->observe(['sucesso' => true, 'status' => ['codigo' => 1]], 'GERACAO', 'webhook');
        $this->assertSame($deadline, $request->fresh()->due_at->toDateTimeString());
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 0')->assertSuccessful();
        $this->travel(1)->hours();
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 1')->assertSuccessful();
    }

    public function test_conclusive_webhook_before_four_hours_prevents_the_query(): void
    {
        Queue::fake();
        $this->pending();
        $this->slip->requests()->sole()->update(['sent_at' => now(), 'due_at' => now()->addHours(4)]);
        $this->travel(2)->hours();
        $this->observe(['sucesso' => true, 'status' => ['codigo' => 2]], 'GERACAO', 'webhook');
        $this->travel(8)->hours();
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 0')->assertSuccessful();
        $this->assertNotNull($this->slip->requests()->sole()->completed_at);
        Queue::assertNotPushed(QueryBankSlipJob::class);
    }

    public function test_failed_manual_query_does_not_conclude_the_original_bank_request(): void
    {
        Queue::fake();
        $this->pending();
        $request = $this->slip->requests()->sole();
        $request->update(['sent_at' => now(), 'due_at' => now()->addHours(4)]);
        $this->travel(3)->hours();
        $this->observe(['sucesso' => false, 'codigo' => 12, 'mensagem' => 'Cobrança não encontrada.'], 'query', 'query');
        $this->assertNull($request->fresh()->completed_at);
        $this->assertNull($request->fresh()->query_attempted_at);
        $this->assertSame(1, $this->user->notifications()->count());
        $this->travel(1)->hours();
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 1')->assertSuccessful();
    }

    public function test_registration_rejection_notifies_requester_immediately_and_webhook_does_not_duplicate(): void
    {
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('generate')->once()->andReturn(['sucesso' => false, 'codigo' => 16, '_http_status' => 200,
            'detalhes' => [['codigo' => 400, 'mensagem' => 'Vencimento rejeitado.']]]);
        app()->instance(IntegraBancosClientInterface::class, $client);
        (new RegisterBankSlipJob($this->slip->id, $this->user->id))->handle(app(BankSlipProviderRegistry::class));
        $notification = $this->user->notifications()->sole();
        $this->assertStringContainsString('Vencimento rejeitado.', $notification->data['body']);
        $this->assertStringContainsString('Pagador', $notification->data['body']);
        $this->assertSame('Falha na emissão do boleto', $notification->data['title']);
        $this->assertNotNull($this->slip->requests()->sole()->completed_at);
        $this->observe(['status' => ['codigo' => 9], 'detalhes' => [['codigo' => 400, 'mensagem' => 'Vencimento rejeitado.']]], 'GERACAO', 'webhook');
        $this->assertSame($notification->id, $this->user->notifications()->sole()->id);
    }

    public function test_late_webhook_rejection_notifies_original_requester_not_the_logged_in_worker_user(): void
    {
        $this->pending();
        $other = User::factory()->create();
        $other->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($other);
        $this->observe(['status' => ['codigo' => 9], 'detalhes' => [['codigo' => 400, 'mensagem' => 'Convênio inválido.']]], 'GERACAO', 'webhook');
        $this->assertSame(1, $this->user->notifications()->count());
        $this->assertSame(0, $other->notifications()->count());
        $this->assertSame($this->user->id, $this->slip->requests()->sole()->requested_by);
    }

    public function test_update_deadline_starts_when_sent_not_while_waiting_in_queue(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'registered']);
        app(AccountReceivableService::class)->updateInstallment($this->slip->installment, ['due_date' => '2027-01-20']);
        app(BankingOperationService::class)->requestUpdate($this->slip, $this->company->id, $this->user, 'Solicitação de alteração do vencimento do boleto.');
        $request = $this->slip->requests()->sole();
        $this->assertNull($request->sent_at);
        $this->travel(5)->hours();
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 0')->assertSuccessful();
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('update')->once()->andReturn(['sucesso' => true, 'codigo' => 4]);
        app()->instance(IntegraBancosClientInterface::class, $client);
        (new UpdateBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $this->assertSame(now()->addHours(4)->toDateTimeString(), $request->fresh()->due_at->toDateTimeString());
        $this->observe(['sucesso' => true, 'status' => ['codigo' => 2]], 'ALTERACAO', 'webhook');
        $this->assertSame('registered', $this->slip->fresh()->status->value);
        $this->assertSame('2027-01-20', $this->slip->fresh()->due_date->toDateString());
        $this->assertNotNull($request->fresh()->completed_at);
    }

    public function test_cancellation_error_notifies_the_user_who_requested_cancellation(): void
    {
        Queue::fake();
        $this->slip->update(['status' => 'registered']);
        app(BankChargeLifecycleService::class)->cancel($this->slip, $this->company->id, $this->user, 'Cancelamento solicitado pelo usuário responsável.');
        $client = Mockery::mock(IntegraBancosClientInterface::class);
        $client->shouldReceive('cancel')->once()->andReturn(['sucesso' => false, 'codigo' => 16, 'detalhes' => [['codigo' => 400, 'mensagem' => 'Cancelamento rejeitado.']]]);
        app()->instance(IntegraBancosClientInterface::class, $client);
        (new CancelBankSlipJob($this->slip->id))->handle(app(BankSlipProviderRegistry::class));
        $request = $this->slip->requests()->sole();
        $this->assertSame('cancel', $request->kind);
        $this->assertSame($this->user->id, $request->requested_by);
        $this->assertNotNull($request->error_notified_at);
        $this->assertSame('Falha no cancelamento do boleto', $this->user->notifications()->sole()->data['title']);
    }

    public function test_automatic_authentication_failure_makes_one_http_query_without_refresh_retry(): void
    {
        $this->pending();
        $this->connection->update(['credentials' => ['x_api_key' => 'test', 'secret_key' => str_repeat('k', 32)]]);
        $tokens = Mockery::mock(IntegraBancosTokenManager::class);
        $tokens->shouldReceive('token')->once()->andReturn('test-access-token');
        app()->instance(IntegraBancosTokenManager::class, $tokens);
        Http::fake(['*' => Http::response(['sucesso' => false, 'codigo' => 23, 'mensagem' => 'Não autenticado.'], 401)]);
        $job = new QueryBankSlipJob($this->slip->id, automatic: true);
        $job->handle(app(BankSlipProviderRegistry::class));
        $job->handle(app(BankSlipProviderRegistry::class));
        Http::assertSentCount(1);
        $this->assertSame(1, $this->user->notifications()->count());
        $this->assertNotNull($this->slip->requests()->sole()->query_attempted_at);
    }

    public function test_crashed_automatic_query_is_not_replayed_and_alerts_requester(): void
    {
        $this->pending();
        $recovery = app(BankSlipRecoveryService::class);
        $this->assertTrue($recovery->beginQuery($this->slip, true));
        $this->travel(11)->minutes();
        Queue::fake();
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 0')->assertSuccessful();
        Queue::assertNotPushed(QueryBankSlipJob::class);
        $this->assertSame(1, $this->user->notifications()->count());
        $this->assertNotNull($this->slip->requests()->sole()->query_finished_at);
        $this->assertSame('processing', $this->slip->fresh()->status->value);
    }

    public function test_error_notification_does_not_leak_to_a_revoked_or_unrelated_user(): void
    {
        $this->pending();
        $this->user->companies()->updateExistingPivot($this->company->id, ['is_active' => false]);
        $this->observe(['status' => ['codigo' => 9]], 'GERACAO', 'webhook');
        $this->assertDatabaseCount('notifications', 0);
        $this->assertNotNull($this->slip->requests()->sole()->error_message);
    }

    public function test_migration_preserves_a_legacy_consumed_query_without_guessing_its_requester(): void
    {
        $this->pending();
        $this->slip->update(['recovery_attempts' => 1, 'last_query_attempt_at' => now()->subHour()]);
        $migration = require database_path('migrations/2026_12_15_000001_create_bank_slip_requests.php');
        $migration->down();
        $migration->up();
        $request = BankSlipRequest::sole();
        $this->assertNull($request->requested_by);
        $this->assertNotNull($request->query_attempted_at);
        $this->assertNotNull($request->query_finished_at);
        $this->assertSame($this->slip->operation_attempt_id, $request->attempt_id);
        Queue::fake();
        $this->travel(10)->hours();
        $this->artisan('bank-slips:recover')->expectsOutputToContain('agendadas: 0')->assertSuccessful();
        Queue::assertNothingPushed();
    }
}
