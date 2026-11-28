<?php

namespace Tests\Feature\Filament\Operation;

use App\Enum\Equipment\Type;
use App\Filament\Operation\OperationModules;
use App\Filament\Operation\Resources\Equipments\EquipmentResource;
use App\Filament\Operation\Resources\Equipments\Pages\CreateEquipment;
use App\Filament\Operation\Resources\Equipments\Pages\EditEquipment;
use App\Filament\Operation\Resources\Equipments\Pages\ListEquipments;
use App\Livewire\OperationMenu;
use App\Livewire\OperationRecordCreator;
use App\Models\Company;
use App\Models\CompanyPartner;
use App\Models\Equipment;
use App\Models\Partner;
use App\Models\Requisition;
use App\Models\ServiceOrder;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OperationEquipmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_equipment_lists_and_edit_pages_are_scoped_to_the_current_company(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $otherCompany = Company::factory()->create(['created_by' => $user->id]);
        $owner = $this->createOwner($company, $user, 'Proprietário Operação');
        $otherOwner = $this->createOwner($otherCompany, $user, 'Proprietário Outro');

        $own = Equipment::query()->create([
            'company_id' => $company->id, 'owner_id' => $owner->id, 'name' => 'Equipamento da empresa',
            'type' => Type::TRUCK, 'placa' => 'ABC1234', 'serial_number' => 'OP-001', 'created_by' => $user->id,
        ]);
        $foreign = Equipment::query()->create([
            'company_id' => $otherCompany->id, 'owner_id' => $otherOwner->id, 'name' => 'Equipamento oculto',
            'type' => Type::TRUCK, 'placa' => 'XYZ9876', 'serial_number' => 'OP-002', 'created_by' => $user->id,
        ]);

        $this->get(EquipmentResource::getUrl('index', tenant: $company))
            ->assertOk()
            ->assertSee('operation-ui', false)
            ->assertSee('operation-fab', false)
            ->assertSee('operation-bottom-sheet-panel', false)
            ->assertDontSee('fi-ta-table', false)
            ->assertSee('Equipamento da empresa')
            ->assertDontSee('Equipamento oculto');

        foreach (['create' => [], 'edit' => ['record' => $own]] as $page => $parameters) {
            $this->get(EquipmentResource::getUrl($page, $parameters, tenant: $company))
                ->assertOk()
                ->assertSee('Dados do equipamento')
                ->assertSee('aria-label="Ações do registro"', false)
                ->assertDontSee('aria-label="Navegação principal"', false)
                ->assertDontSee('fi-fo-field', false);
        }
        $this->get(EquipmentResource::getUrl('edit', ['record' => $foreign], tenant: $company))->assertNotFound();
    }

    public function test_equipment_created_in_operation_belongs_to_the_current_company(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $owner = $this->createOwner($company, $user, 'Proprietário Cadastro');

        Livewire::test(CreateEquipment::class)
            ->set('data', [
                'owner_id' => $owner->id,
                'name' => 'Caminhão cadastrado na operação',
                'type' => Type::TRUCK->value,
                'placa' => 'OPX1234',
                'mark' => 'Mercedes',
                'model' => 'Atego',
                'serial_number' => 'OP-CREATE-001',
            ])
            ->call('create')
            ->assertHasNoErrors();

        $equipment = Equipment::query()->where('name', 'Caminhão cadastrado na operação')->sole();
        $this->assertSame($company->id, $equipment->company_id);
        $this->assertSame($user->id, $equipment->created_by);
        $this->assertSame('OPX1234', $equipment->placa);
    }

    public function test_equipment_module_can_be_hidden_and_blocked_by_permission(): void
    {
        [$user, $company] = $this->authenticateTenant();

        $user->companyAccesses()->updateOrCreate(['company_id' => $company->id], [
            'permissions' => ['requisitions.access'],
            'panels' => ['operation' => true],
            'navigation' => ['operation' => ['home', 'requisitions']],
        ]);

        $this->assertSame(['home', 'requisitions'], array_column(OperationModules::navigation(), 'key'));
        $this->get(EquipmentResource::getUrl('index', tenant: $company))->assertForbidden();
        $this->get(EquipmentResource::getUrl('create', tenant: $company))->assertForbidden();
        Livewire::test(CreateEquipment::class)->assertForbidden();
        Livewire::test(OperationMenu::class)->assertDontSee('Equipamentos');
    }

    public static function recordKinds(): array
    {
        return ['ordem de serviço' => ['service-order', ServiceOrder::class, 'service_orders'], 'requisição' => ['requisition', Requisition::class, 'requisitions']];
    }

    #[DataProvider('recordKinds')]
    public function test_order_creator_filters_equipment_by_customer_and_company_and_resets_selection(string $kind): void
    {
        [$user, $company] = $this->authenticateTenant();
        $owner = $this->createOwner($company, $user, 'Cliente A');
        $otherOwner = $this->createOwner($company, $user, 'Cliente B');
        $otherCompany = Company::factory()->create(['created_by' => $user->id]);
        $equipment = Equipment::query()->create([
            'company_id' => $company->id, 'owner_id' => $owner->id, 'name' => 'Equipamento selecionável',
            'type' => Type::OTHER, 'serial_number' => 'SELECT-001', 'created_by' => $user->id,
        ]);
        Equipment::query()->create([
            'company_id' => $otherCompany->id, 'owner_id' => $owner->id, 'name' => 'Equipamento externo',
            'type' => Type::OTHER, 'created_by' => $user->id,
        ]);
        $otherEquipment = Equipment::query()->create([
            'company_id' => $company->id, 'owner_id' => $otherOwner->id, 'name' => 'Equipamento de outro cliente',
            'type' => Type::OTHER, 'created_by' => $user->id,
        ]);

        Livewire::test(OperationRecordCreator::class)
            ->call('open', $kind)
            ->assertSee('Equipamento')
            ->assertSet('equipments', [])
            ->set('customerId', $owner->id)
            ->assertSet('equipments', fn ($options) => array_column($options, 'id') === [$equipment->id])
            ->call('searchEquipments', 'SELECT-001')
            ->assertSet('equipments', fn ($options) => array_column($options, 'id') === [$equipment->id])
            ->set('equipmentId', $equipment->id)
            ->set('customerId', $otherOwner->id)
            ->assertSet('equipmentId', null)
            ->assertSet('equipments', fn ($options) => array_column($options, 'id') === [$otherEquipment->id])
            ->set('customerId', null)
            ->assertSet('equipments', []);
    }

    #[DataProvider('recordKinds')]
    public function test_order_creator_can_register_and_select_equipment_for_the_customer(string $kind, string $model): void
    {
        [$user, $company] = $this->authenticateTenant();
        $owner = $this->createOwner($company, $user, 'Cliente Cadastro na OS');

        $creator = Livewire::test(OperationRecordCreator::class)
            ->call('open', $kind)
            ->set('customerId', $owner->id)
            ->set('showNewEquipment', true)
            ->assertSee('Cadastro de equipamento')
            ->assertSee('operation-bottom-sheet-panel', false)
            ->set('newEquipment.name', 'Caminhão cadastrado na OS')
            ->set('newEquipment.type', Type::TRUCK->value)
            ->call('createEquipment')->assertHasErrors(['newEquipment.placa'])
            ->set('newEquipment.placa', 'ABC1D34')
            ->call('createEquipment')->assertHasNoErrors()
            ->assertSet('showNewEquipment', false);

        $equipment = Equipment::query()->where('name', 'Caminhão cadastrado na OS')->sole();
        $this->assertSame($company->id, $equipment->company_id);
        $this->assertSame($owner->id, $equipment->owner_id);
        $this->assertSame($user->id, $equipment->created_by);

        $creator->assertSet('equipmentId', $equipment->id)->call('create')->assertHasNoErrors();
        $this->assertSame($equipment->id, $model::query()->sole()->equipment_id);
    }

    #[DataProvider('recordKinds')]
    public function test_order_creator_rejects_equipment_outside_the_customer_or_company_and_deleted_equipment(string $kind, string $model): void
    {
        [$user, $company] = $this->authenticateTenant();
        $owner = $this->createOwner($company, $user, 'Cliente OS');
        $otherOwner = $this->createOwner($company, $user, 'Outro cliente OS');
        $otherCompany = Company::factory()->create(['created_by' => $user->id]);

        foreach ([
            ['company_id' => $company->id, 'owner_id' => $otherOwner->id],
            ['company_id' => $otherCompany->id, 'owner_id' => $owner->id],
            ['company_id' => $company->id, 'owner_id' => $owner->id, 'deleted_at' => now()],
        ] as $attributes) {
            $equipment = Equipment::query()->create([
                'company_id' => $attributes['company_id'], 'owner_id' => $attributes['owner_id'],
                'name' => 'Equipamento indisponível', 'type' => Type::OTHER, 'created_by' => $user->id,
            ]);
            if (isset($attributes['deleted_at'])) {
                $equipment->delete();
            }

            Livewire::test(OperationRecordCreator::class)
                ->call('open', $kind)
                ->set('customerId', $owner->id)
                ->set('equipmentId', $equipment->id)
                ->call('create')->assertHasErrors(['equipmentId']);
        }

        $this->assertSame(0, $model::query()->count());
    }

    #[DataProvider('recordKinds')]
    public function test_inline_equipment_creation_requires_equipment_access_and_an_active_tenant_customer(string $kind, string $model, string $module): void
    {
        [$user, $company] = $this->authenticateTenant();
        $otherCompany = Company::factory()->create(['created_by' => $user->id]);
        $owner = $this->createOwner($otherCompany, $user, 'Cliente externo OS');

        Livewire::test(OperationRecordCreator::class)
            ->call('open', $kind)
            ->set('customerId', $owner->id)
            ->set('newEquipment.name', 'Cadastro inválido')
            ->call('createEquipment')->assertHasErrors(['customerId']);

        $user->companyAccesses()->create([
            'company_id' => $company->id, 'permissions' => [$module.'.access'],
            'panels' => ['operation' => true], 'navigation' => [],
        ]);

        Livewire::test(OperationRecordCreator::class)
            ->call('open', $kind)
            ->assertDontSee('Novo equipamento')
            ->call('createEquipment')->assertForbidden();

        $this->assertDatabaseCount('equipments', 0);
    }

    public function test_equipment_creation_rejects_an_owner_from_another_company(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $otherCompany = Company::factory()->create(['created_by' => $user->id]);
        $owner = $this->createOwner($otherCompany, $user, 'Proprietário externo');

        Livewire::test(CreateEquipment::class)
            ->set('data', [
                'owner_id' => $owner->id,
                'name' => 'Equipamento inválido',
                'type' => Type::OTHER->value,
            ])
            ->call('create')
            ->assertHasErrors(['data.owner_id']);

        $this->assertDatabaseMissing('equipments', ['company_id' => $company->id, 'name' => 'Equipamento inválido']);
    }

    public function test_equipment_can_be_edited_without_changing_its_company_or_author(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $owner = $this->createOwner($company, $user, 'Proprietário Edição');
        $equipment = Equipment::query()->create([
            'company_id' => $company->id, 'owner_id' => $owner->id,
            'name' => 'Equipamento original', 'type' => Type::OTHER, 'created_by' => $user->id,
        ]);

        Livewire::test(EditEquipment::class, ['record' => $equipment->id])
            ->set('data.name', 'Equipamento atualizado')
            ->set('data.serial_number', 'EDIT-001')
            ->set('data.company_id', 999999)
            ->set('data.created_by', 999999)
            ->set('data.owner_id', 999999)
            ->call('save')
            ->assertHasNoErrors();

        $equipment->refresh();
        $this->assertSame('Equipamento atualizado', $equipment->name);
        $this->assertSame('EDIT-001', $equipment->serial_number);
        $this->assertSame($company->id, $equipment->company_id);
        $this->assertSame($user->id, $equipment->created_by);
        $this->assertSame($owner->id, $equipment->owner_id);
    }

    public function test_revoking_equipment_access_blocks_an_already_mounted_create_page(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $owner = $this->createOwner($company, $user, 'Proprietário Revogação');
        $page = Livewire::test(CreateEquipment::class)->set('data', [
            'owner_id' => $owner->id, 'name' => 'Cadastro revogado', 'type' => Type::OTHER->value,
        ]);

        $user->companyAccesses()->create([
            'company_id' => $company->id, 'permissions' => [], 'panels' => ['operation' => true], 'navigation' => [],
        ]);

        $page->call('create')->assertForbidden();
        $this->assertDatabaseMissing('equipments', ['name' => 'Cadastro revogado']);
    }

    public function test_equipment_can_be_created_in_the_list_bottom_sheet(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $owner = $this->createOwner($company, $user, 'Proprietário Gaveta');

        $page = Livewire::test(ListEquipments::class)
            ->call('openCreate')
            ->assertSet('showCreate', true)
            ->assertSee('operation-bottom-sheet-panel', false)
            ->assertSee('Número de série')
            ->set('data.owner_id', $owner->id)
            ->set('data.name', 'Equipamento pela gaveta')
            ->set('data.type', Type::CAR->value)
            ->call('create')
            ->assertHasErrors(['data.placa'])
            ->set('data.placa', 'GAV1234')
            ->set('data.company_id', 999999)
            ->set('data.created_by', 999999)
            ->call('create')->assertHasNoErrors()
            ->assertSet('showCreate', false);

        $record = Equipment::where('name', 'Equipamento pela gaveta')->sole();
        $this->assertSame($company->id, $record->company_id);
        $this->assertSame($user->id, $record->created_by);
        $page->assertRedirect(EquipmentResource::getUrl('edit', ['record' => $record]));
    }

    public function test_equipment_search_filters_and_pagination_use_the_operation_list(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $owner = $this->createOwner($company, $user, 'Proprietário Filtro');
        $otherOwner = $this->createOwner($company, $user, 'Segundo Proprietário');
        foreach (range(1, 16) as $number) {
            Equipment::create([
                'company_id' => $company->id, 'owner_id' => $owner->id,
                'name' => 'Caminhão '.str_pad($number, 2, '0', STR_PAD_LEFT),
                'type' => Type::TRUCK, 'placa' => 'AAA1234', 'created_by' => $user->id,
            ]);
        }
        Equipment::create([
            'company_id' => $company->id, 'owner_id' => $otherOwner->id,
            'name' => 'Equipamento eletrônico', 'serial_number' => 'SERIE-FILTRO',
            'type' => Type::GENERAL_ELECTRONIC, 'created_by' => $user->id,
        ]);

        Livewire::test(ListEquipments::class)
            ->assertSee('Caminhão 16')->assertDontSee('Caminhão 01')
            ->call('gotoPage', 2)->assertSee('Caminhão 01')
            ->set('search', 'SERIE-FILTRO')
            ->assertSee('Equipamento eletrônico')->assertDontSee('Caminhão 16')
            ->set('search', '')->set('type', Type::TRUCK->value)
            ->assertSee('Caminhão 16')->assertDontSee('Equipamento eletrônico')
            ->set('type', null)->set('ownerId', $otherOwner->id)
            ->assertSee('Equipamento eletrônico')->assertDontSee('Caminhão 16');
    }

    /**
     * @return array{User, Company}
     */
    private function authenticateTenant(): array
    {
        $user = User::factory()->create();
        $company = Company::factory()->create(['created_by' => $user->id]);
        $user->companies()->attach($company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel('operation');
        Filament::setTenant($company);

        return [$user, $company];
    }

    private function createOwner(Company $company, User $user, string $name): Partner
    {
        $owner = Partner::query()->create([
            'name' => $name.' '.Str::uuid(),
            'document_type' => 'CPF',
            'document_number' => fake()->numerify('###########'),
            'created_by' => $user->id,
        ]);
        CompanyPartner::query()->create([
            'company_id' => $company->id,
            'partner_id' => $owner->id,
            'type' => ['customer'],
            'is_active' => true,
        ]);

        return $owner;
    }
}
