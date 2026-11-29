<?php

namespace Tests\Feature\Filament;

use App\Filament\Bpo\Resources\AccountPayableInstallments\Pages\ListInstallments as ListBpoPayableInstallments;
use App\Filament\Clusters\Financial\Resources\AccountPayableInstallments\Pages\ListAccountPayableInstallments;
use App\Models\AccountPayableInstallmentPayment;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\User;
use App\Services\Access\CompanyTeamService;
use App\Services\Access\PermissionCatalog;
use App\Services\AccountPayable\AccountPayableService;
use App\Services\Financial\BulkRegisterInstallmentPaymentsService;
use App\Support\Financial\Money;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Malzariey\FilamentDaterangepickerFilter\Fields\DateRangePicker;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BulkPayablePaymentsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private FinancialAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->company = Company::factory()->create();
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $this->bank = FinancialAccount::create([
            'company_id' => $this->company->id, 'name' => 'Caixa do lote', 'type' => 'cash', 'is_active' => true,
        ]);
    }

    private function installments(): array
    {
        $category = FinancialCategory::create([
            'company_id' => $this->company->id, 'name' => 'Pagamentos do lote',
            'allow_payable' => true, 'allow_cash_movement' => true, 'is_active' => true,
        ]);
        $service = app(AccountPayableService::class);
        $account = $service->create([
            'company_id' => $this->company->id, 'manual_counterparty_name' => 'Fornecedor do lote',
            'due_date' => '2026-01-10', 'due_amount' => 200, 'installment_count' => 2,
            'financial_category_id' => $category->id,
        ], $this->user->id);
        $this->assertNotNull($account, $service->getMessageUser());

        return [$service, $account->installments()->orderBy('id')->get()];
    }

    private function authorizeBpo(array $permissions): void
    {
        $teams = app(CompanyTeamService::class);
        $owner = User::factory()->create();
        $owner->companies()->attach($this->company, ['role' => 'owner', 'is_active' => true]);
        $role = $teams->saveRole($owner, $this->company, [
            'name' => 'Financeiro BPO', 'permissions' => $permissions, 'panels' => ['bpo'],
        ]);
        $teams->authorizeBpo($owner, $this->company, $this->user, [$role->id], false, []);
        Filament::setCurrentPanel(Filament::getPanel('bpo'));
    }

    public static function panelsAndDates(): array
    {
        return [
            'financeiro vencimento' => ['admin', true],
            'financeiro data única' => ['admin', false],
            'bpo vencimento' => ['bpo', true],
            'bpo data única' => ['bpo', false],
        ];
    }

    #[DataProvider('panelsAndDates')]
    public function test_grouped_bulk_payment_settles_remaining_balances_and_records_cash_outflows(string $panel, bool $useDueDate): void
    {
        [$service, $installments] = $this->installments();
        $partial = $service->registerInstallmentPayment($installments[0], 30, '2026-01-05', [
            'financial_account_id' => $this->bank->id,
        ]);
        $this->assertNotNull($partial, $service->getMessageUser());
        if ($panel === 'bpo') {
            $this->authorizeBpo(PermissionCatalog::templates()['Financeiro']);
        }

        $page = Livewire::test($panel === 'bpo' ? ListBpoPayableInstallments::class : ListAccountPayableInstallments::class)
            ->selectTableRecords($installments->modelKeys())
            ->mountAction(TestAction::make('register_bulk_payable_payments')->table()->bulk());
        $page->assertSet('mountedActions.0.data.use_due_date', true);
        $action = $page->instance()->getTable()->getBulkAction('register_bulk_payable_payments');
        $this->assertSame('Ações', $action->getGroup()->getLabel());
        $this->assertSame('Registrar pagamentos em massa', $action->getLabel());
        $this->assertNotEmpty($action->getTooltip());
        $instance = $page->instance();
        $fields = collect($instance->getSchema($instance->getMountedActionSchemaName())->getFlatComponents(withHidden: true));
        $date = $fields->first(fn ($field): bool => $field instanceof DateRangePicker);
        $this->assertNotNull($date);
        $this->assertTrue($date->getSingleCalendar());
        $this->assertSame('d/m/Y', $date->getFormat());
        $this->assertTrue($date->isHidden());

        $data = ['use_due_date' => $useDueDate, 'financial_account_id' => $this->bank->id];
        if (! $useDueDate) {
            $data['payment_date'] = '20/11/2026';
        }
        $page->setActionData($data)->callMountedAction()->assertHasNoActionErrors();

        $payments = AccountPayableInstallmentPayment::query()->whereKeyNot($partial->id)->orderBy('id')->get();
        $this->assertCount(2, $payments);
        $this->assertSame([7000, 10000], $payments->map(fn ($payment): int => Money::stored($payment))->all());
        foreach ($payments as $index => $payment) {
            $expectedDate = $useDueDate ? $installments[$index]->due_date->toDateString() : '2026-11-20';
            $this->assertSame($expectedDate, $payment->payment_date->toDateString());
            $this->assertSame($expectedDate, $payment->installment->competence_date->toDateString());
            foreach (['interest_amount', 'fine_amount', 'discount_amount'] as $field) {
                $this->assertSame(0, Money::stored($payment, $field));
            }
        }
        foreach ($installments->fresh() as $installment) {
            $this->assertSame(0, Money::stored($installment, 'balance_amount'));
            $this->assertSame('paid', $installment->status->value);
        }
        $this->assertSame(3, CashMovement::query()->where('direction', 'outflow')->count());
    }

    public function test_bpo_hides_bulk_payments_and_rejects_direct_execution_without_settle_permission(): void
    {
        [, $installments] = $this->installments();
        $this->authorizeBpo(['account_payables.view' => 'company']);
        Livewire::test(ListBpoPayableInstallments::class)
            ->assertActionHidden(TestAction::make('register_bulk_payable_payments')->table()->bulk());

        try {
            $this->register($installments);
            $this->fail('Não deveria permitir pagamentos sem permissão.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('account_payable_installment_payments', 0);
    }

    public function test_foreign_tenant_installments_cannot_be_paid(): void
    {
        [, $installments] = $this->installments();
        $installments[1]->company_id = Company::factory()->create()->id;

        try {
            $this->register($installments);
            $this->fail('Não deveria permitir parcelas de outra empresa.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('account_payable_installment_payments', 0);
    }

    public function test_invalid_later_installment_rolls_back_the_entire_batch(): void
    {
        [, $installments] = $this->installments();
        $installments[1]->update(['original_amount' => 0]);

        try {
            $this->register($installments);
            $this->fail('A parcela inválida deveria interromper o lote.');
        } catch (ValidationException) {
        }
        $this->assertDatabaseCount('account_payable_installment_payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame(10000, Money::stored($installments[0]->fresh(), 'balance_amount'));
    }

    private function register($installments): array
    {
        return app(BulkRegisterInstallmentPaymentsService::class)->register(
            $installments, $this->company, $this->user,
            ['use_due_date' => true, 'financial_account_id' => $this->bank->id],
            Filament::getCurrentPanel()->getId(), payable: true,
        );
    }
}
