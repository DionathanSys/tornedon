<?php

namespace Tests\Feature\Filament;

use App\Filament\Clusters\Financial\Resources\CashMovements\Pages\ListCashMovements;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\CompanyRoleAssignment;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\User;
use App\Services\Access\CompanyTeamService;
use App\Services\Access\PermissionCatalog;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class CashMovementsListingPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private function setupTenant(array $permissions, ?User &$member = null): Company
    {
        $company = Company::factory()->create();
        $owner = User::factory()->create();
        $company->users()->attach($owner, ['role' => 'owner', 'is_active' => true]);
        $teams = app(CompanyTeamService::class);
        $role = $teams->saveRole($owner, $company, ['name' => 'Caixa', 'panels' => ['admin'], 'permissions' => $permissions]);
        $member = User::factory()->create();
        $teams->assign($owner, $company, $member, [$role->id]);

        return $company;
    }

    private function movement(Company $company, int $createdBy): CashMovement
    {
        $account = FinancialAccount::firstOrCreate(['company_id' => $company->id, 'name' => 'Banco'], [
            'type' => 'bank', 'is_active' => true,
        ]);
        $category = FinancialCategory::firstOrCreate(['company_id' => $company->id, 'name' => 'Operacional'], [
            'is_active' => true, 'allow_cash_movement' => true,
        ]);

        return CashMovement::create([
            'company_id' => $company->id,
            'financial_account_id' => $account->id,
            'financial_category_id' => $category->id,
            'direction' => 'inflow',
            'origin_type' => 'manual',
            'transaction_date' => today()->toDateString(),
            'amount' => 10000,
            'description' => 'Movimento',
            'created_by' => $createdBy,
        ]);
    }

    private function editAction(Testable $page): Action
    {
        return collect($page->instance()->getTable()->getRecordActions())
            ->flatMap(fn ($group) => $group->getActions())
            ->first(fn ($action) => $action->getName() === 'edit');
    }

    public function test_extrato_authorization_cost_does_not_grow_with_listed_rows(): void
    {
        $member = null;
        $company = $this->setupTenant(PermissionCatalog::templates()['Financeiro'], $member);
        for ($i = 1; $i <= 300; $i++) {
            $this->movement($company, $member->id);
        }
        $this->actingAs($member);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $page = Livewire::test(ListCashMovements::class)->set('tableRecordsPerPage', 50);
        $this->assertCount(50, $page->instance()->getTableRecords());
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();

        $membershipQueries = $queries->filter(fn (array $query): bool => str_contains($query['query'], 'from "company_user"'));
        $this->assertLessThan(500, $queries->count(), json_encode(['total' => $queries->count(), 'membership' => $membershipQueries->count()]));
        $this->assertLessThan(150, $membershipQueries->count(), json_encode(['total' => $queries->count(), 'membership' => $membershipQueries->count()]));
    }

    public function test_extrato_actions_keep_record_scopes_and_reload_revocations(): void
    {
        $member = null;
        $company = $this->setupTenant(['cash_movements.view' => 'company', 'cash_movements.update' => 'own', 'cash_movements.create' => 'company'], $member);
        $own = $this->movement($company, $member->id);
        $other = $this->movement($company, User::factory()->create()->id);
        $this->actingAs($member);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $page = Livewire::test(ListCashMovements::class);
        $edit = $this->editAction($page);
        $this->assertTrue($edit->record($own)->isAuthorized());
        $this->assertFalse($edit->record($other)->isAuthorized());

        $role = CompanyRoleAssignment::query()->where('user_id', $member->id)->where('company_id', $company->id)->firstOrFail()->role;
        $role->update(['permissions' => ['cash_movements.view' => 'company', 'cash_movements.update' => 'none', 'cash_movements.create' => 'company']]);

        $page->call('$refresh');
        $this->assertFalse($this->editAction($page)->record($own)->isAuthorized());
    }
}
