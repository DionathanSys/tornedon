<?php

namespace Tests\Feature\Filament\Mobile;

use App\Enum\Equipment\Type;
use App\Filament\Mobile\Resources\Equipments\Pages\CreateEquipment;
use App\Models\Company;
use App\Models\CompanyRole;
use App\Models\Equipment;
use App\Models\Partner;
use App\Models\User;
use App\Services\Access\CompanyTeamService;
use App\Services\Access\PermissionCatalog;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MobileEquipmentCreationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private CompanyRole $role;

    private Partner $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $administrator = User::factory()->create();
        $this->company = Company::factory()->create(['created_by' => $administrator->id]);
        $administrator->companies()->attach($this->company, ['role' => 'owner', 'is_active' => true]);
        $this->owner = Partner::factory()->create();
        $this->owner->companies()->attach($this->company, ['type' => json_encode(['customer']), 'is_active' => true]);

        $teams = app(CompanyTeamService::class);
        $this->role = $teams->saveRole($administrator, $this->company, [
            'name' => 'Administrador da empresa',
            'permissions' => PermissionCatalog::templates()['Administrador da empresa'],
            'panels' => ['mobile'],
        ]);
        $this->user = User::factory()->create();
        $teams->assign($administrator, $this->company, $this->user, [$this->role->id]);

        $this->actingAs($this->user);
        Filament::setCurrentPanel('mobile');
        Filament::setTenant($this->company);
    }

    public function test_company_administrator_can_create_equipment_in_mobile(): void
    {
        Livewire::test(CreateEquipment::class)
            ->fillForm($this->equipmentData())
            ->call('create')
            ->assertSuccessful()
            ->assertHasNoFormErrors();

        $equipment = Equipment::query()->sole();
        $this->assertSame($this->company->id, $equipment->company_id);
        $this->assertSame($this->user->id, $equipment->created_by);
        $this->assertSame($this->owner->id, $equipment->owner_id);
    }

    public function test_user_without_creation_permission_cannot_open_mobile_equipment_creation(): void
    {
        $this->revokeCreationPermission();

        Livewire::test(CreateEquipment::class)->assertForbidden();
        $this->assertDatabaseCount('equipments', 0);
    }

    public function test_revoking_creation_permission_blocks_an_already_open_mobile_form(): void
    {
        $page = Livewire::test(CreateEquipment::class)->fillForm($this->equipmentData());

        $this->revokeCreationPermission();

        $page->call('create')->assertForbidden();
        $this->assertDatabaseCount('equipments', 0);
    }

    private function equipmentData(): array
    {
        return [
            'owner_id' => $this->owner->id,
            'name' => 'Equipamento mobile',
            'type' => Type::OTHER->value,
            'serial_number' => 'MOBILE-001',
        ];
    }

    private function revokeCreationPermission(): void
    {
        $permissions = $this->role->permissions;
        unset($permissions['equipments.create']);
        $this->role->update(['permissions' => $permissions]);
    }
}
