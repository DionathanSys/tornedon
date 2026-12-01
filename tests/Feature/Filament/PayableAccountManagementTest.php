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

    private function account(): AccountPayable
    {
        $category = FinancialCategory::create([
            'company_id' => $this->company->id, 'name' => 'Fornecedor',
            'allow_payable' => true, 'allow_cash_movement' => true, 'is_active' => true,
        ]);
        $service = app(AccountPayableService::class);
        $account = $service->create([
            'company_id' => $this->company->id, 'manual_counterparty_name' => 'Fornecedor de teste',
            'due_date' => '2026-10-01', 'due_amount' => 300, 'installment_count' => 3,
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
