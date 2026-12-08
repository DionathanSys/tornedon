<?php

namespace Tests\Feature\Services\Financial;

use App\Filament\Clusters\Financial\Resources\FinancialAccounts\Pages\ListFinancialAccounts;
use App\Models\Company;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class FinancialAccountModalTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->user->forceFill(['scoped_access_enabled' => true])->save();
        $this->company = Company::factory()->create();
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->user->companyAccesses()->create([
            'company_id' => $this->company->id,
            'permissions' => ['cash_movements.access'],
            'panels' => ['admin' => true],
            'navigation' => [],
        ]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
    }

    public function test_modal_creates_bank_account_in_current_company(): void
    {
        Livewire::test(ListFinancialAccounts::class)
            ->callAction(TestAction::make('create')->table(), [
                'name' => 'Conta principal',
                'type' => 'bank',
                'institution_name' => 'Banco de teste',
            ])
            ->assertSuccessful()
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('financial_accounts', [
            'name' => 'Conta principal',
            'company_id' => $this->company->id,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);
    }

    public function test_modal_uses_current_company_and_user_instead_of_hidden_form_values(): void
    {
        $otherCompany = Company::factory()->create();
        $otherUser = User::factory()->create();

        Livewire::test(ListFinancialAccounts::class)
            ->callAction(TestAction::make('create')->table(), [
                'name' => 'Conta protegida',
                'type' => 'bank',
                'company_id' => $otherCompany->id,
                'created_by' => $otherUser->id,
                'updated_by' => $otherUser->id,
            ])
            ->assertSuccessful()
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('financial_accounts', [
            'name' => 'Conta protegida',
            'company_id' => $this->company->id,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);
        $this->assertDatabaseMissing('financial_accounts', ['company_id' => $otherCompany->id]);
    }

    public function test_list_rejects_user_without_financial_permission(): void
    {
        $this->user->companyAccesses()->update(['permissions' => []]);

        Livewire::test(ListFinancialAccounts::class)->assertForbidden();

        $this->assertDatabaseCount('financial_accounts', 0);
    }
}
