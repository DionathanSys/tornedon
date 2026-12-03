<?php

namespace Tests\Feature\Services\Financial;

use App\Filament\Clusters\Financial\Resources\AccountPayableInstallments\Pages\ListAccountPayableInstallments;
use App\Filament\Clusters\Financial\Resources\Components\FinancialRecordAudit;
use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\AuditEntry;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\User;
use App\Services\AccountPayable\AccountPayableService;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Services\Audit\FinancialRecordHistory;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FinancialRecordAuthorshipTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->creator = User::factory()->create(['is_admin' => true]);
        $this->company = Company::factory()->create();
        $this->creator->companies()->attach($this->company, ['role' => 'owner', 'is_active' => true]);
        $this->actingAs($this->creator);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
    }

    public static function types(): array
    {
        return ['pagar' => [true], 'receber' => [false]];
    }

    private function workflow(bool $payable): array
    {
        $account = FinancialAccount::create([
            'company_id' => $this->company->id, 'name' => 'Caixa autoria',
            'type' => 'cash', 'opening_balance' => 0, 'is_active' => true,
        ]);
        $category = FinancialCategory::create([
            'company_id' => $this->company->id, 'name' => 'Categoria autoria',
            'allow_payable' => true, 'allow_receivable' => true, 'allow_cash_movement' => true, 'is_active' => true,
        ]);
        $service = app($payable ? AccountPayableService::class : AccountReceivableService::class);
        $title = $service->create([
            'company_id' => $this->company->id, 'manual_counterparty_name' => 'Parceiro autoria',
            'description' => 'Documento autoria', 'due_date' => today()->toDateString(),
            'due_amount' => 100, 'installment_count' => 1,
        ], $this->creator->id);
        $this->assertNotNull($title, $service->getMessage());
        $installment = $title->installments()->first();
        $installment->update(['financial_category_id' => $category->id]);
        $payment = $service->registerInstallmentPayment($installment, 30, today()->toDateString(), [
            'financial_account_id' => $account->id, 'user_id' => $this->creator->id,
        ]);
        $this->assertNotNull($payment, $service->getMessage());
        $movement = CashMovement::where('origin_type', $payment->getMorphClass())->where('origin_id', $payment->id)->sole();

        return [$title->fresh(), $installment->fresh(), $payment->fresh(), $movement, $account];
    }

    #[DataProvider('types')]
    public function test_workflow_records_creator_editor_and_changes_for_every_financial_record(bool $payable): void
    {
        $records = $this->workflow($payable);
        $editor = User::factory()->create();
        $this->actingAs($editor);
        $this->travel(1)->minutes();

        foreach ($records as $record) {
            $this->assertSame($this->creator->id, $record->created_by);
            $this->assertSame($this->creator->name, $record->created_by_name);
            $field = $record instanceof FinancialAccount ? 'name' : 'description';
            $before = $record->{$field};
            $record->{$field} = 'Alteração por outro usuário';
            $record->created_by = $editor->id;
            $record->save();
            $record->refresh();

            $this->assertSame($this->creator->id, $record->created_by);
            $this->assertSame($editor->id, $record->updated_by);
            $this->assertSame($editor->name, $record->updated_by_name);
            $entry = AuditEntry::where('auditable_type', $record->getMorphClass())
                ->where('auditable_id', $record->id)->where('event', 'financial_record.updated')->latest('id')->firstOrFail();
            $this->assertSame($editor->id, $entry->actor_user_id);
            $this->assertSame(['before' => $before, 'after' => 'Alteração por outro usuário'], $entry->diff[$field]);
            $this->assertEquals($record->updated_at, $entry->occurred_at);
        }
    }

    public function test_system_update_does_not_reuse_the_previous_human_actor_and_noop_does_not_add_history(): void
    {
        $account = $this->workflow(true)[4];
        $count = AuditEntry::count();
        $account->save();
        $this->assertSame($count, AuditEntry::count());
        Auth::logout();
        $account->update(['name' => 'Atualização automática']);
        $this->assertNull($account->fresh()->updated_by);
        $this->assertSame('Sistema', $account->fresh()->updated_by_name);
        $this->assertSame('Sistema', AuditEntry::latest('id')->first()->actor_name);
    }

    #[DataProvider('types')]
    public function test_history_includes_legacy_events_and_deleted_children_without_mixing_record_types(bool $payable): void
    {
        [$title, $installment, $payment] = $this->workflow($payable);
        $history = app(FinancialRecordHistory::class);
        $this->assertTrue($history->query($payment)->where('event', $payable ? 'account_payable.payment_registered' : 'account_receivable.payment_registered')->exists());
        $other = AuditEntry::create([
            'company_id' => $this->company->id, 'auditable_type' => $payable ? AccountReceivable::class : AccountPayable::class,
            'auditable_id' => $title->id, 'event' => 'financial_record.updated', 'action' => 'updated',
            'summary' => 'Outro tipo com mesmo ID', 'source' => 'web', 'occurred_at' => now(),
        ]);
        $this->assertFalse($history->query($title)->whereKey($other->id)->exists());
        $this->assertTrue($history->query($installment)->where('auditable_type', $payment->getMorphClass())->exists());
        $payment->delete();
        $this->assertTrue($history->query($title)->where('auditable_type', $payment->getMorphClass())->where('event', 'financial_record.deleted')->exists());
        $this->assertTrue($history->query($installment)->where('auditable_type', $payment->getMorphClass())->where('event', 'financial_record.deleted')->exists());
    }

    public function test_history_rejects_foreign_tenants_and_users_without_audit_permission(): void
    {
        $title = $this->workflow(true)[0];
        $foreign = Company::factory()->create();
        Filament::setTenant($foreign);
        try {
            app(FinancialRecordHistory::class)->query($title);
            $this->fail('Histórico de outra empresa não deve ser acessível.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        Filament::setTenant($this->company);
        $user = User::factory()->create();
        $user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($user);
        $this->assertFalse(FinancialRecordAudit::historyAction()->isVisible());
        $this->expectException(HttpException::class);
        app(FinancialRecordHistory::class)->query($title);
    }

    public function test_history_modal_renders_and_authorship_columns_are_available(): void
    {
        $title = $this->workflow(true)[1];
        $page = Livewire::test(ListAccountPayableInstallments::class)
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$title])
            ->assertTableColumnExists('created_by_name')
            ->assertTableColumnExists('updated_by_name')
            ->assertActionVisible(TestAction::make('financial_history')->table($title))
            ->mountAction(TestAction::make('financial_history')->table($title))
            ->assertActionMounted(TestAction::make('financial_history')->table($title));
        $content = $page->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString(e($this->creator->name), $content);
        $this->assertStringContainsString('Registro financeiro criado', $content);
        $this->assertStringContainsString('Ver alterações', $content);
    }

    public function test_rolled_back_changes_leave_no_authorship_or_audit_event(): void
    {
        $account = $this->workflow(true)[4];
        $count = AuditEntry::count();
        DB::beginTransaction();
        $account->update(['name' => 'Alteração descartada']);
        DB::rollBack();
        $this->assertSame('Caixa autoria', $account->fresh()->name);
        $this->assertSame($count, AuditEntry::count());
    }
}
