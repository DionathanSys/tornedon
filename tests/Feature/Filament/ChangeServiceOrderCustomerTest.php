<?php

namespace Tests\Feature\Filament;

use App\Enum\Equipment\Type as EquipmentType;
use App\Enum\User\ManagementRole;
use App\Filament\Clusters\Sales\Resources\ServiceOrders\Pages\EditServiceOrder;
use App\Filament\Clusters\Sales\Resources\ServiceOrders\Pages\ListServiceOrders;
use App\Filament\Clusters\Sales\Resources\ServiceOrders\ServiceOrderResource;
use App\Models\Company;
use App\Models\CompanyPartner;
use App\Models\Equipment;
use App\Models\Partner;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Services\ServiceOrder\ChangeServiceOrderCustomerService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ChangeServiceOrderCustomerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private ServiceOrder $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['management_role' => ManagementRole::SUPER_ADMIN]);
        $this->company = Company::factory()->create(['created_by' => $this->user->id]);
        $this->user->companies()->attach($this->company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
        ServiceOrderResource::registerTenancyModelGlobalScope(Filament::getCurrentPanel());

        $customer = $this->customer();
        $equipment = Equipment::query()->create([
            'company_id' => $this->company->id,
            'owner_id' => $customer->id,
            'name' => 'Equipamento original',
            'type' => EquipmentType::OTHER,
            'created_by' => $this->user->id,
        ]);
        $this->order = ServiceOrder::factory()->create([
            'company_id' => $this->company->id,
            'customer_id' => $customer->id,
            'equipment_id' => $equipment->id,
            'entry_mileage' => 12000,
            'created_by' => $this->user->id,
        ]);
    }

    public function test_super_admin_can_change_customer_and_form_is_refreshed(): void
    {
        $customer = $this->customer();

        Livewire::test(EditServiceOrder::class, ['record' => $this->order->id])
            ->assertActionVisible('changeServiceOrderCustomer')
            ->callAction('changeServiceOrderCustomer', data: ['customer_id' => $customer->id])
            ->assertHasNoActionErrors()
            ->assertFormSet(['customer_id' => $customer->id, 'equipment_id' => null])
            ->assertNotified('Sucesso');

        $this->assertDatabaseHas('service_orders', [
            'id' => $this->order->id,
            'customer_id' => $customer->id,
            'equipment_id' => null,
            'entry_mileage' => null,
            'updated_by' => $this->user->id,
        ]);
    }

    public function test_customer_can_be_changed_from_grouped_table_action(): void
    {
        $customer = $this->customer();

        Livewire::test(ListServiceOrders::class)
            ->set('activeTab', 'all')
            ->callAction(TestAction::make('changeServiceOrderCustomer')->table($this->order), data: ['customer_id' => $customer->id])
            ->assertHasNoActionErrors();

        $this->assertSame($customer->id, $this->order->fresh()->customer_id);
        $this->assertNull($this->order->fresh()->equipment_id);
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

        Livewire::test(EditServiceOrder::class, ['record' => $this->order->id])
            ->callAction('changeServiceOrderCustomer', data: ['customer_id' => $customer->id])
            ->assertHasActionErrors(['customer_id']);

        $this->assertSame($this->order->customer_id, $this->order->fresh()->customer_id);
        $this->assertSame($this->order->equipment_id, $this->order->fresh()->equipment_id);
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

        Livewire::test(EditServiceOrder::class, ['record' => $this->order->id])
            ->assertActionHidden('changeServiceOrderCustomer');

        $this->assertSame($this->order->customer_id, $this->order->fresh()->customer_id);

        $this->expectException(HttpException::class);
        app(ChangeServiceOrderCustomerService::class)->change($this->order, $customer->id, $this->user);
    }

    public function test_super_admin_without_company_access_cannot_change_customer(): void
    {
        $customer = $this->customer();
        $this->user->companies()->detach($this->company);

        $this->expectException(HttpException::class);
        app(ChangeServiceOrderCustomerService::class)->change($this->order, $customer->id, $this->user);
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
