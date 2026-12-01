<?php

namespace Tests\Feature\Filament;

use App\Filament\Clusters\Financial\RelationManagers\AccountHistoryRelationManager;
use App\Filament\Clusters\Financial\Resources\AccountPayables\Pages\ViewAccountPayable;
use App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers\InstallmentsRelationManager;
use App\Models\AccountPayable;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\User;
use App\Services\AccountPayable\AccountPayableService;
use App\Support\Financial\FinancialAccountSummaryData;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PayableAccountManagementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 26)->startOfDay());
        $this->user = User::factory()->create();
        $this->company = Company::factory()->create();
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
    }

    private function account(float $amount = 300, int $installmentCount = 3): AccountPayable
    {
        $category = FinancialCategory::create([
            'company_id' => $this->company->id, 'name' => 'Fornecedor',
            'allow_payable' => true, 'allow_cash_movement' => true, 'is_active' => true,
        ]);
        $service = app(AccountPayableService::class);
        $account = $service->create([
            'company_id' => $this->company->id, 'manual_counterparty_name' => 'Fornecedor de teste',
            'due_date' => '2026-10-01', 'due_amount' => $amount, 'installment_count' => $installmentCount,
            'financial_category_id' => $category->id, 'document_number' => 'DOC-123',
        ], $this->user->id);
        $this->assertNotNull($account, $service->getMessageUser());

        return $account;
    }

    public function test_summary_preserves_real_ignored_balances_and_distinguishes_due_dates(): void
    {
        $account = $this->account();
        $items = $account->installments()->orderBy('sequence_number')->get();
        DB::table('account_payable_installments')->where('id', $items[0]->id)->update(['ignored_at' => now()]);
        DB::table('account_payable_installments')->where('id', $items[1]->id)->update(['due_date' => today()]);
        $summary = FinancialAccountSummaryData::fromAccount($account);
        $this->assertSame(30000, $summary->updatedAmount);
        $this->assertSame(30000, $summary->outstandingAmount);
        $this->assertSame(20000, $summary->consideredOutstandingAmount);
        $this->assertSame(10000, $summary->overdueAmount);
        $this->assertSame('2026-10-01', $summary->oldestOverdueDate->toDateString());
        $this->assertSame('2026-10-26', $summary->nextDueDate->toDateString());
        $this->assertSame(1, $summary->overdueInstallmentsCount);
    }

    public function test_view_renders_context_summary_and_separate_tabs(): void
    {
        $account = $this->account();
        Livewire::test(ViewAccountPayable::class, ['record' => $account->id])
            ->assertSuccessful()->assertSee('Conta a pagar #DOC-123')->assertSee('Fornecedor de teste')
            ->assertSee('Valor atualizado')->assertSee('Saldo vencido')
            ->assertSee('Parcelas')->assertSee('Pagamentos')->assertSee('Documentos')
            ->assertActionVisible('register_payment');
    }

    public function test_installment_relation_queries_do_not_grow_with_visible_rows(): void
    {
        $account = $this->account(5000, 50);
        $page = Livewire::test(InstallmentsRelationManager::class, ['ownerRecord' => $account, 'pageClass' => ViewAccountPayable::class]);
        $measure = function (int $rows) use ($page): array {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $start = microtime(true);
            $page->set('tableRecordsPerPage', $rows);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            return ['count' => count($queries), 'seconds' => round(microtime(true) - $start, 3),
                'repeated' => collect($queries)->countBy('query')->sortDesc()->take(8)->all()];
        };
        $small = $measure(5);
        $large = $measure(50);
        $this->assertLessThanOrEqual(10, $large['count'] - $small['count'], json_encode(['five_rows' => $small, 'fifty_rows' => $large], JSON_PRETTY_PRINT));
        $this->assertLessThan(120, $large['count']);
    }

    public function test_installment_display_permissions_are_rechecked_after_access_is_revoked(): void
    {
        $account = $this->account();
        $item = $account->installments()->first();
        $page = Livewire::test(InstallmentsRelationManager::class, ['ownerRecord' => $account, 'pageClass' => ViewAccountPayable::class])
            ->assertActionVisible(TestAction::make('register_payment')->table($item))
            ->assertActionVisible(TestAction::make('installment_details')->table($item));
        $this->user->companyAccesses()->create(['company_id' => $this->company->id, 'permissions' => [], 'panels' => ['admin' => true], 'navigation' => []]);

        $page->call('$refresh')->assertForbidden();
        $this->assertDatabaseCount('account_payable_installment_payments', 0);
    }

    public function test_installment_filters_use_balance_and_dates_instead_of_persisted_status(): void
    {
        $account = $this->account();
        $items = $account->installments()->orderBy('sequence_number')->get();
        $table = Livewire::test(InstallmentsRelationManager::class, ['ownerRecord' => $account, 'pageClass' => ViewAccountPayable::class]);
        $table->assertSuccessful()->assertCanSeeTableRecords($items)
            ->filterTable('financial_state', 'overdue')->assertCanSeeTableRecords([$items[0]])
            ->assertCanNotSeeTableRecords([$items[1], $items[2]])
            ->filterTable('financial_state', 'upcoming')->assertCanSeeTableRecords([$items[1], $items[2]])
            ->assertCanNotSeeTableRecords([$items[0]])
            ->mountAction(TestAction::make('installment_details')->table($items[1]))
            ->assertActionMounted(TestAction::make('installment_details')->table($items[1]));
        $this->assertStringContainsString('Nenhum pagamento vinculado', $table->instance()->getMountedAction()->getModalContent()->render());
        DB::table('account_payable_installments')->where('id', $items[0]->id)->update(['balance_amount' => 0, 'paid_amount' => 0]);
        $table->unmountAction()->call('refreshInstallments')->filterTable('financial_state', 'paid')
            ->assertCanSeeTableRecords([$items[0]])->assertCanNotSeeTableRecords([$items[1], $items[2]]);
    }

    public function test_header_payment_uses_existing_service_and_refreshes_summary(): void
    {
        $account = $this->account();
        $item = $account->installments()->orderBy('sequence_number')->first();
        $bank = FinancialAccount::create(['company_id' => $this->company->id, 'name' => 'Caixa', 'type' => 'cash', 'is_active' => true]);
        $page = Livewire::test(ViewAccountPayable::class, ['record' => $account->id])
            ->callAction('register_payment', data: [
                'account_payable_installment_id' => $item->id, 'payment_date' => '2026-10-26',
                'amount' => '40,00', 'interest_amount' => '0,00', 'fine_amount' => '0,00', 'discount_amount' => '0,00',
                'financial_account_id' => $bank->id,
            ])->assertHasNoActionErrors();
        $this->assertDatabaseHas('account_payable_installment_payments', ['account_payable_installment_id' => $item->id, 'amount' => 40]);
        $this->assertSame(4000, $page->instance()->financialSummary->settledAmount);
        $this->assertSame(26000, $page->instance()->financialSummary->outstandingAmount);
    }

    public function test_header_payment_preselects_oldest_eligible_due_date_and_its_balance(): void
    {
        $account = $this->account();
        $items = $account->installments()->orderBy('sequence_number')->get();
        DB::table('account_payable_installments')->where('id', $items[0]->id)->update(['ignored_at' => now(), 'due_date' => '2026-01-01']);
        DB::table('account_payable_installments')->where('id', $items[1]->id)->update(['due_date' => '2026-09-01']);
        DB::table('account_payable_installments')->where('id', $items[2]->id)->update([
            'due_date' => '2026-08-01', 'balance_amount' => 7325, 'description' => 'Descrição da parcela mais antiga',
        ]);

        Livewire::test(ViewAccountPayable::class, ['record' => $account->id])
            ->mountAction('register_payment')
            ->assertSet('mountedActions.0.data.account_payable_installment_id', $items[2]->id)
            ->assertSet('mountedActions.0.data.amount', '73,25')
            ->assertSet('mountedActions.0.data.description', 'Descrição da parcela mais antiga');

        DB::table('account_payable_installments')->where('id', $items[2]->id)->update(['balance_amount' => 0]);
        Livewire::test(ViewAccountPayable::class, ['record' => $account->id])
            ->mountAction('register_payment')
            ->assertSet('mountedActions.0.data.account_payable_installment_id', $items[1]->id)
            ->assertSet('mountedActions.0.data.amount', '100,00');
    }

    public static function paymentDifferences(): array
    {
        return [
            'juros do exemplo' => ['interest_amount', '257,43', '0,00', '0,00', '0,00', '1,88'],
            'multa' => ['fine_amount', '257,43', '0,00', '0,00', '0,00', '1,88'],
            'desconto' => ['discount_amount', '250,00', '0,00', '0,00', '0,00', '5,55'],
            'juros com multa já preenchida' => ['interest_amount', '257,43', '99,00', '0,50', '0,00', '1,38'],
            'multa com juros e desconto' => ['fine_amount', '257,43', '1,00', '99,00', '0,12', '1,00'],
            'desconto com encargos' => ['discount_amount', '255,00', '1,00', '0,50', '99,00', '2,05'],
            'milhares e centavos' => ['interest_amount', '1.257,43', '0,00', '0,00', '0,00', '1001,88'],
            'sem diferença' => ['interest_amount', '255,55', '99,00', '0,00', '0,00', '0,00'],
        ];
    }

    #[DataProvider('paymentDifferences')]
    public function test_use_difference_fills_only_target_field_and_settles_through_existing_service(string $field, string $paid, string $interest, string $fine, string $discount, string $expected): void
    {
        $account = $this->account(766.65);
        $item = $account->installments()->orderBy('due_date')->first();
        $bank = FinancialAccount::create(['company_id' => $this->company->id, 'name' => 'Caixa', 'type' => 'cash', 'is_active' => true]);
        $page = Livewire::test(ViewAccountPayable::class, ['record' => $account->id])
            ->mountAction('register_payment')
            ->set('mountedActions.0.data.amount', $paid)
            ->set('mountedActions.0.data.interest_amount', $interest)
            ->set('mountedActions.0.data.fine_amount', $fine)
            ->set('mountedActions.0.data.discount_amount', $discount)
            ->set('mountedActions.0.data.financial_account_id', $bank->id)
            ->callAction(TestAction::make('use_difference')->schemaComponent($field, 'mountedActionSchema0'))
            ->assertSet('mountedActions.0.data.'.$field, $expected);
        foreach (['interest_amount' => $interest, 'fine_amount' => $fine, 'discount_amount' => $discount] as $name => $value) {
            if ($name !== $field) {
                $page->assertSet('mountedActions.0.data.'.$name, $value);
            }
        }
        $this->assertDatabaseCount('account_payable_installment_payments', 0);
        // Repeated clicks replace the adjustment, never accumulate it.
        $page->callAction(TestAction::make('use_difference')->schemaComponent($field, 'mountedActionSchema0'))
            ->assertSet('mountedActions.0.data.'.$field, $expected)
            ->callMountedAction()->assertHasNoErrors();
        $this->assertSame(0.0, (float) $item->fresh()->balance_amount);
        $this->assertSame('paid', $item->fresh()->status->value);
        $this->assertDatabaseCount('account_payable_installment_payments', 1);
    }

    public function test_invalid_difference_warns_and_keeps_current_values_without_registering_payment(): void
    {
        $account = $this->account(766.65);
        Livewire::test(ViewAccountPayable::class, ['record' => $account->id])
            ->mountAction('register_payment')
            ->set('mountedActions.0.data.amount', '200,00')
            ->set('mountedActions.0.data.interest_amount', '0,77')
            ->callAction(TestAction::make('use_difference')->schemaComponent('interest_amount', 'mountedActionSchema0'))
            ->assertSet('mountedActions.0.data.interest_amount', '0,77')
            ->assertSet('mountedActions.0.data.discount_amount', '0,00')
            ->assertNotified('Não foi possível usar a diferença');
        $this->assertDatabaseCount('account_payable_installment_payments', 0);
    }

    public function test_installment_difference_uses_remaining_balance_including_previous_payment_adjustments(): void
    {
        $account = $this->account(766.65);
        $item = $account->installments()->orderBy('due_date')->first();
        $bank = FinancialAccount::create(['company_id' => $this->company->id, 'name' => 'Caixa', 'type' => 'cash', 'is_active' => true]);
        $service = app(AccountPayableService::class);
        $this->assertNotNull($service->registerInstallmentPayment($item, 55.55, today()->toDateString(), [
            'financial_account_id' => $bank->id, 'interest_amount' => 1, 'fine_amount' => 0.25, 'discount_amount' => 0.10,
        ]), $service->getMessageUser());

        Livewire::test(InstallmentsRelationManager::class, ['ownerRecord' => $account->fresh(), 'pageClass' => ViewAccountPayable::class])
            ->mountAction(TestAction::make('register_payment')->table($item))
            ->assertSet('mountedActions.0.data.amount', '201,15')
            ->set('mountedActions.0.data.amount', '203,03')
            ->set('mountedActions.0.data.financial_account_id', $bank->id)
            ->callAction(TestAction::make('use_difference')->schemaComponent('interest_amount', 'mountedActionSchema0'))
            ->assertSet('mountedActions.0.data.interest_amount', '1,88')
            ->callMountedAction()->assertHasNoErrors();
        $this->assertSame(0.0, (float) $item->fresh()->balance_amount);
        $this->assertSame(258.58, (float) $item->fresh()->paid_amount);
    }

    public function test_cancelled_account_has_no_payable_balance_and_no_payment_action(): void
    {
        $account = $this->account();
        $account->update(['status' => 'cancelled']);
        $summary = FinancialAccountSummaryData::fromAccount($account);
        $this->assertSame(0, $summary->outstandingAmount);
        $this->assertSame(0, $summary->overdueAmount);
        $this->assertSame(30000, $summary->updatedAmount);
        Livewire::test(ViewAccountPayable::class, ['record' => $account->id])->assertActionDisabled('register_payment');
    }

    public function test_other_tenant_cannot_view_account_or_select_its_installment(): void
    {
        $account = $this->account();
        $other = Company::factory()->create();
        $this->user->companies()->attach($other, ['role' => 'member', 'is_active' => true]);
        Filament::setTenant($other);
        Livewire::test(ViewAccountPayable::class, ['record' => $account->id])->assertForbidden();
    }

    public function test_history_tab_respects_audit_permission(): void
    {
        $this->assertFalse(AccountHistoryRelationManager::canViewForRecord($this->account(), ViewAccountPayable::class));
    }

    public function test_summary_uses_adjusted_effective_totals_after_payment_edit_and_reversal(): void
    {
        $account = $this->account();
        $item = $account->installments()->first();
        $bank = FinancialAccount::create(['company_id' => $this->company->id, 'name' => 'Caixa', 'type' => 'cash', 'is_active' => true]);
        $service = app(AccountPayableService::class);
        $payment = $service->registerInstallmentPayment($item, 40, '2026-10-26', [
            'financial_account_id' => $bank->id, 'interest_amount' => 10, 'fine_amount' => 2, 'discount_amount' => 5,
        ]);
        $this->assertNotNull($payment, $service->getMessageUser());
        $second = $service->registerInstallmentPayment($item, 20, '2026-10-26', ['financial_account_id' => $bank->id]);
        $this->assertNotNull($second, $service->getMessageUser());
        $summary = FinancialAccountSummaryData::fromAccount($account);
        $this->assertSame(30700, $summary->updatedAmount);
        $this->assertSame(6000, $summary->settledAmount);
        $this->assertSame(24700, $summary->outstandingAmount);

        $table = Livewire::test(InstallmentsRelationManager::class, ['ownerRecord' => $account->fresh(), 'pageClass' => ViewAccountPayable::class])
            ->mountAction(TestAction::make('installment_details')->table($item));
        $details = $table->instance()->getMountedAction();
        $html = $details->getModalContent()->render();
        $this->assertStringContainsString('#'.$payment->id, $html);
        $this->assertStringContainsString('#'.$second->id, $html);
        $this->assertNotEmpty($details->getExtraModalFooterActions());
        $table->unmountAction()->callAction([
            TestAction::make('installment_details')->table($item),
            TestAction::make('edit_payment_'.$second->id),
        ], data: [
            'payment_date' => '2026-10-26', 'amount' => '25,00', 'interest_amount' => '0,00',
            'fine_amount' => '0,00', 'discount_amount' => '0,00', 'financial_account_id' => $bank->id,
        ])->assertHasNoErrors();
        $this->assertDatabaseHas('account_payable_installment_payments', ['id' => $second->id, 'amount' => 25]);
        $this->assertTrue($service->deleteInstallmentPayment($payment), $service->getMessageUser());
        $summary = FinancialAccountSummaryData::fromAccount($account);
        $this->assertSame(30000, $summary->updatedAmount);
        $this->assertSame(2500, $summary->settledAmount);
        $this->assertSame(27500, $summary->outstandingAmount);
    }

    public function test_empty_zero_and_legacy_overpayment_do_not_distort_visual_progress(): void
    {
        $account = $this->account();
        DB::table('account_payable_installments')->where('account_payable_id', $account->id)->update([
            'due_amount' => 0, 'balance_amount' => 0, 'paid_amount' => 100,
        ]);
        $zero = FinancialAccountSummaryData::fromAccount($account);
        $this->assertSame(0.0, $zero->visualPercentage());
        $this->assertSame(300, $zero->settledAmount);
        DB::table('account_payable_installments')->where('account_payable_id', $account->id)->update(['due_amount' => 50]);
        $overpaid = FinancialAccountSummaryData::fromAccount($account);
        $this->assertSame(200.0, $overpaid->settlementPercentage);
        $this->assertSame(100.0, $overpaid->visualPercentage());
    }

    public function test_authorized_history_tab_renders_existing_audit_events(): void
    {
        Gate::define('view_audit_logs', fn () => true);
        $account = $this->account();
        $this->assertTrue(AccountHistoryRelationManager::canViewForRecord($account, ViewAccountPayable::class));
        Livewire::test(AccountHistoryRelationManager::class, ['ownerRecord' => $account, 'pageClass' => ViewAccountPayable::class])
            ->assertSuccessful()->assertSee('Autoria')->assertSee('Conta a pagar criada');
    }

    public function test_header_payment_rejects_installment_from_another_account(): void
    {
        $account = $this->account();
        $other = $this->account();
        $bank = FinancialAccount::create(['company_id' => $this->company->id, 'name' => 'Caixa', 'type' => 'cash', 'is_active' => true]);
        Livewire::test(ViewAccountPayable::class, ['record' => $account->id])
            ->callAction('register_payment', data: [
                'account_payable_installment_id' => $other->installments()->first()->id, 'payment_date' => '2026-10-26',
                'amount' => '40,00', 'interest_amount' => '0,00', 'fine_amount' => '0,00', 'discount_amount' => '0,00',
                'financial_account_id' => $bank->id,
            ])->assertHasActionErrors(['account_payable_installment_id']);
        $this->assertDatabaseCount('account_payable_installment_payments', 0);
    }
}
