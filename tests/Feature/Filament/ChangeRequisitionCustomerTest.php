<?php

namespace Tests\Feature\Filament;

use App\Enum\Equipment\Type as EquipmentType;
use App\Enum\Requisition\Status;
use App\Enum\User\ManagementRole;
use App\Filament\Clusters\Sales\Resources\Requisitions\Pages\EditRequisition;
use App\Filament\Clusters\Sales\Resources\Requisitions\Pages\ListRequisitions;
use App\Filament\Clusters\Sales\Resources\Requisitions\RequisitionResource;
use App\Models\Company;
use App\Models\CompanyPartner;
use App\Models\Equipment;
use App\Models\Partner;
use App\Models\Requisition;
use App\Models\User;
use App\Services\Requisition\ChangeRequisitionCustomerService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ChangeRequisitionCustomerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private Requisition $requisition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['management_role' => ManagementRole::SUPER_ADMIN]);
        $this->company = Company::factory()->create(['created_by' => $this->user->id]);
        $this->user->companies()->attach($this->company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
        RequisitionResource::registerTenancyModelGlobalScope(Filament::getCurrentPanel());

        $customer = $this->customer();
        $equipment = Equipment::query()->create([
            'company_id' => $this->company->id,
            'owner_id' => $customer->id,
            'name' => 'Equipamento original',
            'type' => EquipmentType::OTHER,
            'created_by' => $this->user->id,
        ]);
        $this->requisition = Requisition::query()->create([
            'number' => 'REQ-00001',
            'company_id' => $this->company->id,
            'customer_id' => $customer->id,
            'equipment_id' => $equipment->id,
            'sale_date' => now(),
            'status' => Status::OPEN,
            'created_by' => $this->user->id,
        ]);
    }

    public function test_super_admin_can_change_customer_and_form_is_refreshed(): void
    {
        $customer = $this->customer();

        Livewire::test(EditRequisition::class, ['record' => $this->requisition->id])
            ->assertActionVisible('changeRequisitionCustomer')
            ->callAction('changeRequisitionCustomer', data: ['customer_id' => $customer->id])
            ->assertHasNoActionErrors()
            ->assertFormSet(['customer_id' => $customer->id, 'equipment_id' => null])
            ->assertNotified('Sucesso');

        $this->assertDatabaseHas('requisitions', [
            'id' => $this->requisition->id,
            'customer_id' => $customer->id,
            'equipment_id' => null,
            'updated_by' => $this->user->id,
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'company_id' => $this->company->id,
            'auditable_type' => 'requisition',
            'auditable_id' => $this->requisition->id,
            'actor_user_id' => $this->user->id,
            'event' => 'requisition.customer_changed',
        ]);
    }

    public function test_customer_can_be_changed_from_grouped_table_action(): void
    {
        $customer = $this->customer();

        Livewire::test(ListRequisitions::class)
            ->callAction(TestAction::make('changeRequisitionCustomer')->table($this->requisition), data: ['customer_id' => $customer->id])
            ->assertHasNoActionErrors();

        $this->assertSame($customer->id, $this->requisition->fresh()->customer_id);
        $this->assertNull($this->requisition->fresh()->equipment_id);
    }

    #[DataProvider('invalidCustomers')]
    public function test_invalid_customer_selection_is_rejected(string $kind): void
    {
        $customer = $this->customer();
        $link = CompanyPartner::where('partner_id', $customer->id)->firstOrFail();

        match ($kind) {
            'other_company' => $link->update(['company_id' => Company::factory()->create()->id]),
            'supplier' => $link->update(['type' => ['supplier']]),
            'inactive_link' => $link->update(['is_active' => false]),
            'unlinked' => $link->delete(),
            'deleted' => $customer->delete(),
        };

        Livewire::test(EditRequisition::class, ['record' => $this->requisition->id])
            ->callAction('changeRequisitionCustomer', data: ['customer_id' => $customer->id])
            ->assertHasActionErrors(['customer_id']);

        $this->assertSame($this->requisition->customer_id, $this->requisition->fresh()->customer_id);
        $this->assertSame($this->requisition->equipment_id, $this->requisition->fresh()->equipment_id);
    }

    public static function invalidCustomers(): array
    {
        return array_map(fn (string $kind): array => [$kind], [
            'other_company', 'supplier', 'inactive_link', 'unlinked', 'deleted',
        ]);
    }

    public function test_company_admin_cannot_see_or_execute_the_action(): void
    {
        $this->user->update(['management_role' => null, 'is_admin' => false]);
        $customer = $this->customer();

        Livewire::test(EditRequisition::class, ['record' => $this->requisition->id])
            ->assertActionHidden('changeRequisitionCustomer');

        $this->expectException(HttpException::class);
        app(ChangeRequisitionCustomerService::class)->change($this->requisition, $customer->id, $this->user);
    }

    public function test_super_admin_without_company_access_cannot_change_customer(): void
    {
        $customer = $this->customer();
        $this->user->companies()->detach($this->company);

        $this->expectException(HttpException::class);
        app(ChangeRequisitionCustomerService::class)->change($this->requisition, $customer->id, $this->user);
    }

    private function customer(): Partner
    {
        $customer = Partner::factory()->create();
        CompanyPartner::create([
            'company_id' => $this->company->id,
            'partner_id' => $customer->id,
            'type' => ['customer'],
            'is_active' => true,
        ]);

        return $customer;
    }
}
