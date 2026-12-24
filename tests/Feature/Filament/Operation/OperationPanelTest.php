<?php

namespace Tests\Feature\Filament\Operation;

use App\Domain\DTO\Cnpj\CnpjVO;
use App\Enum\Requisition\Status as RequisitionStatus;
use App\Enum\ServiceOrder\Priority;
use App\Enum\ServiceOrder\State;
use App\Enum\ServiceOrder\Type;
use App\Filament\Operation\Pages\OperationDashboard;
use App\Filament\Operation\Pages\Requisitions\RequisitionDetail;
use App\Filament\Operation\Pages\Requisitions\RequisitionList;
use App\Filament\Operation\Pages\ServiceOrders\ServiceOrderDetail;
use App\Filament\Operation\Pages\ServiceOrders\ServiceOrderQueue;
use App\Livewire\OperationMenu;
use App\Livewire\OperationRecordCreator;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\CompanyPartner;
use App\Models\Equipment;
use App\Models\Partner;
use App\Models\Requisition;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderSignatureLink;
use App\Models\User;
use App\Services\Address\AddressService;
use App\Services\Cnpj\CnpjConsultationService;
use App\Services\ServiceOrder\ServiceOrderSignatureLinkService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OperationPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_operation_dashboard_is_accessible_and_has_only_mvp_shortcuts(): void
    {
        [$user, $company] = $this->authenticateTenant();

        $this->assertTrue($user->fresh()->canAccessTenant($company));

        $url = OperationDashboard::getUrl(['tenant' => $company]);

        $this->assertStringContainsString('/operation/', $url);

        $response = $this->get($url);

        $response
            ->assertOk()
            ->assertDontSee('Nova OS')
            ->assertDontSee('Nova Requisição')
            ->assertSee('Menu')
            ->assertSee('Mudar empresa')
            ->assertSee('Nova ordem')
            ->assertSee('Nova requisição')
            ->assertSee('Acesso rápido')
            ->assertSee('Ordens de Serviço')
            ->assertSee('Requisições')
            ->assertSee('Equipamentos');

        Livewire::test(OperationDashboard::class)
            ->assertActionDoesNotExist('createServiceOrder')
            ->assertActionDoesNotExist('createRequisition');
    }

    public function test_operation_dashboard_allows_switching_between_companies(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $otherCompany = $this->createCompany($user, 'Outra Empresa');

        $user->companies()->attach($otherCompany, [
            'role' => 'admin',
            'is_active' => true,
        ]);

        $response = $this->get(OperationDashboard::getUrl(tenant: $company));

        $response->assertOk();

        Livewire::test(OperationMenu::class)
            ->call('openTenantModal')
            ->set('tenantId', $otherCompany->getKey())
            ->call('switchTenant')
            ->assertRedirect(Filament::getUrl($otherCompany));

        Livewire::test(OperationMenu::class)
            ->assertSee('Nova ordem')
            ->assertSee('Nova requisição')
            ->assertSee('x-teleport="body"', false)
            ->assertSee('modal-box', false);
    }

    public function test_operation_lists_expose_their_create_actions(): void
    {
        [, $company] = $this->authenticateTenant();

        Livewire::test(OperationRecordCreator::class)
            ->call('open', 'service-order')
            ->assertSet('showModal', true)
            ->assertSee('Nova ordem de serviço')
            ->assertSee('operation-bottom-sheet-panel', false)
            ->assertDontSee('Criar outro');

        $this->get(ServiceOrderQueue::getUrl(tenant: $company))
            ->assertOk()
            ->assertSee('operation-fab', false)
            ->assertSee('Nova OS');

        $this->get(RequisitionList::getUrl(tenant: $company))
            ->assertOk()
            ->assertSee('Nova requisição');
    }

    public function test_operation_create_actions_use_the_current_company(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $customer = $this->createCustomer($user, 'Cliente Operação');

        Livewire::test(OperationRecordCreator::class)
            ->call('open', 'service-order')
            ->set('customerId', $customer->id)
            ->call('create')
            ->assertHasNoErrors();

        $serviceOrder = ServiceOrder::query()->latest('id')->firstOrFail();

        $this->assertSame($company->id, $serviceOrder->company_id);
        $this->assertSame(State::OPEN, $serviceOrder->status);

        Livewire::test(OperationRecordCreator::class)
            ->call('open', 'requisition')
            ->set('customerId', $customer->id)
            ->call('create')
            ->assertHasNoErrors();

        $requisition = Requisition::query()->latest('id')->firstOrFail();

        $this->assertSame($company->id, $requisition->company_id);
        $this->assertSame(RequisitionStatus::OPEN, $requisition->status);
    }

    public function test_operation_creator_registers_customer_with_queried_cnpj_address_and_contact(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $vo = $this->customerCnpjResult();
        $this->mock(CnpjConsultationService::class, function ($mock) use ($vo, $user, $company): void {
            $mock->shouldReceive('consult')->once()->with('12.345.678/0001-95', [
                'company_id' => $company->id, 'user_id' => $user->id, 'source' => 'operation_create_customer',
            ])->andReturn($vo);
        });

        $creator = Livewire::test(OperationRecordCreator::class)
            ->call('open', 'service-order')
            ->set('showNewCustomer', true)
            ->assertSee('Buscar CNPJ')
            ->set('newCustomer.document_number', '12.345.678/0001-95')
            ->call('lookupCnpj')->assertHasNoErrors()
            ->assertSet('newCustomer.name', 'Cliente consultado')
            ->assertSet('newCustomer.state_tax_id', '123456789')
            ->assertSet('newCustomer.state_tax_indicator', '1')
            ->call('createCustomer')->assertHasNoErrors()
            ->assertSet('showNewCustomer', false);

        $partner = Partner::where('document_number', '12.345.678/0001-95')->firstOrFail();
        $creator->assertSet('customerId', $partner->id);
        $link = CompanyPartner::where('partner_id', $partner->id)->where('company_id', $company->id)->firstOrFail();
        $this->assertDatabaseHas('addresses', ['company_partner_id' => $link->id, 'street' => 'Rua Teste', 'postal_code' => '01001-000']);
        $this->assertDatabaseHas('contacts', ['company_partner_id' => $link->id, 'email' => 'cliente@example.com']);
    }

    public function test_operation_creator_handles_cnpj_validation_failure_and_document_changes(): void
    {
        $this->authenticateTenant();
        $this->mock(CnpjConsultationService::class, function ($mock): void {
            $mock->shouldReceive('consult')->once()->withArgs(fn ($cnpj, $context) => $cnpj === '12345678000195')->andReturn(null);
            $mock->shouldReceive('getMessageUser')->andReturn('Consulta indisponível.');
        });

        Livewire::test(OperationRecordCreator::class)
            ->call('open', 'service-order')->set('showNewCustomer', true)
            ->set('newCustomer.document_number', '123')
            ->call('lookupCnpj')->assertHasErrors(['newCustomer.document_number'])
            ->set('newCustomer.document_number', '12345678000195')
            ->call('lookupCnpj')->assertHasErrors(['newCustomer.document_number'])
            ->assertSee('Consulta indisponível.')
            ->assertSet('cnpjLookup', []);
    }

    public function test_operation_creator_discards_lookup_when_document_changes(): void
    {
        $this->authenticateTenant();
        $this->mock(CnpjConsultationService::class, function ($mock): void {
            $mock->shouldReceive('consult')->once()->andReturn($this->customerCnpjResult());
        });

        Livewire::test(OperationRecordCreator::class)
            ->call('open', 'requisition')->set('showNewCustomer', true)
            ->set('newCustomer.document_number', '12345678000195')
            ->call('lookupCnpj')->assertHasNoErrors()
            ->assertSet('cnpjLookup.document_number', '12.345.678/0001-95')
            ->set('newCustomer.document_type', 'cpf')
            ->assertSet('cnpjLookup', [])
            ->assertSet('newCustomer.document_number', '')
            ->assertDontSee('Buscar CNPJ');
    }

    public function test_operation_cnpj_registration_rolls_back_when_address_cannot_be_saved(): void
    {
        $this->authenticateTenant();
        $this->mock(CnpjConsultationService::class, function ($mock): void {
            $mock->shouldReceive('consult')->once()->andReturn($this->customerCnpjResult());
        });
        $this->mock(AddressService::class, function ($mock): void {
            $mock->shouldReceive('create')->once()->andReturn(null);
            $mock->shouldReceive('getMessageUser')->andReturn('Endereço inválido.');
        });

        Livewire::test(OperationRecordCreator::class)
            ->call('open', 'service-order')->set('showNewCustomer', true)
            ->set('newCustomer.document_number', '12345678000195')
            ->call('lookupCnpj')->assertHasNoErrors()
            ->call('createCustomer')->assertHasErrors(['newCustomer.document_number'])
            ->assertSet('showNewCustomer', true);

        $this->assertDatabaseMissing('partners', ['document_number' => '12.345.678/0001-95']);
    }

    private function customerCnpjResult(): CnpjVO
    {
        return CnpjVO::fromApiResponse([
            'taxId' => '12345678000195',
            'company' => ['name' => 'Cliente consultado'],
            'address' => ['street' => 'Rua Teste', 'number' => '10', 'city' => 'São Paulo', 'state' => 'SP', 'zip' => '01001000'],
            'registrations' => [['number' => '123456789', 'state' => 'SP', 'enabled' => true]],
            'emails' => [['address' => 'cliente@example.com']],
        ]);
    }

    public function test_service_order_queue_is_scoped_to_the_current_tenant(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $otherCompany = $this->createCompany($user, 'Outra Empresa');

        $this->createServiceOrder($user, $company, 'OS-OP-A');
        $otherOrder = $this->createServiceOrder($user, $otherCompany, 'OS-OP-B');

        Livewire::test(ServiceOrderQueue::class)
            ->assertSee('OS-OP-A')
            ->assertDontSee($otherOrder->number);
    }

    public function test_operation_creator_rejects_customers_outside_the_current_company(): void
    {
        [$user] = $this->authenticateTenant();
        $otherCompany = $this->createCompany($user, 'Outra Empresa');
        $customer = Partner::query()->create([
            'name' => 'Cliente de outra empresa', 'document_type' => 'CPF',
            'document_number' => fake()->numerify('###########'), 'created_by' => $user->id,
        ]);
        CompanyPartner::query()->create(['company_id' => $otherCompany->id, 'partner_id' => $customer->id, 'type' => ['customer'], 'is_active' => true]);

        Livewire::test(OperationRecordCreator::class)
            ->call('open', 'service-order')
            ->call('searchCustomers', 'Cliente de outra empresa')
            ->assertSet('customers', [])
            ->set('customerId', $customer->id)
            ->call('create')->assertHasErrors(['customerId']);

        $this->assertSame(0, ServiceOrder::query()->count());
    }

    public static function operationLists(): array
    {
        return [
            'ordens' => [ServiceOrderQueue::class, 'orders'],
            'requisicoes' => [RequisitionList::class, 'requisitions'],
        ];
    }

    #[DataProvider('operationLists')]
    public function test_list_date_filters_include_bounds_and_combine_with_status_and_search(string $pageClass, string $recordsProperty): void
    {
        [$user, $company] = $this->authenticateTenant();
        $otherCompany = $this->createCompany($user, 'Outra empresa');
        $this->createDatedListRecord($pageClass, $user, $company, 'DATE-BEFORE', '2026-03-09');
        $this->createDatedListRecord($pageClass, $user, $company, 'DATE-FIRST', '2026-03-10');
        $this->createDatedListRecord($pageClass, $user, $company, 'DATE-LAST', '2026-03-20', 'closed');
        $this->createDatedListRecord($pageClass, $user, $company, 'DATE-AFTER', '2026-03-21');
        $this->createDatedListRecord($pageClass, $user, $company, 'DATE-CANCELLED', '2026-03-15', 'cancelled');
        $this->createDatedListRecord($pageClass, $user, $otherCompany, 'DATE-FOREIGN', '2026-03-15');

        $page = Livewire::test($pageClass)
            ->set('dateFilter', ['from' => '2026-03-10', 'until' => '2026-03-20'])
            ->call('applyDateFilters')->assertHasNoErrors()
            ->assertSet('openCount', 1)->assertSet('closedCount', 1)->assertSet('allCount', 2)
            ->assertSee('DATE-FIRST')->assertDontSee('DATE-LAST')
            ->assertDontSee('DATE-BEFORE')->assertDontSee('DATE-AFTER')
            ->assertDontSee('DATE-CANCELLED')->assertDontSee('DATE-FOREIGN')
            ->call('setTab', 'all')->assertSee('DATE-FIRST')->assertSee('DATE-LAST');

        $page->set('search', 'DATE-FIRST')->assertSet($recordsProperty, fn ($records): bool => count($records) === 1 && $records[0]['number'] === 'DATE-FIRST')
            ->call('setTab', 'closed')->assertSet($recordsProperty, []);

        $page->set('search', '')->call('setTab', 'all')
            ->set('dateFilter', ['from' => null, 'until' => '2026-03-10'])
            ->call('applyDateFilters')->assertHasNoErrors()->assertSet('allCount', 2)
            ->assertSee('DATE-BEFORE')->assertSee('DATE-FIRST')->assertDontSee('DATE-LAST');

        $page->set('dateFilter', ['from' => '2026-03-20', 'until' => null])
            ->call('applyDateFilters')->assertHasNoErrors()->assertSet('allCount', 2)
            ->assertSee('DATE-LAST')->assertSee('DATE-AFTER')->assertDontSee('DATE-FIRST');
    }

    #[DataProvider('operationLists')]
    public function test_list_date_filters_persist_by_user_company_and_list_and_can_be_cleared(string $pageClass, string $recordsProperty): void
    {
        [$user, $company] = $this->authenticateTenant();
        $otherCompany = $this->createCompany($user, 'Outra empresa');
        $user->companies()->attach($otherCompany, ['role' => 'admin', 'is_active' => true]);

        Livewire::test($pageClass)->set('dateFilter', ['from' => '2026-03-10', 'until' => '2026-03-20'])->call('applyDateFilters')->assertHasNoErrors();
        Livewire::test($pageClass)->assertSet('dateFrom', '2026-03-10')->assertSet('dateUntil', '2026-03-20')->assertSee('10/03/2026 até 20/03/2026');

        $otherList = $pageClass === ServiceOrderQueue::class ? RequisitionList::class : ServiceOrderQueue::class;
        Livewire::test($otherList)->assertSet('dateFrom', null)->assertSet('dateUntil', null);

        Filament::setTenant($otherCompany);
        Livewire::test($pageClass)->assertSet('dateFrom', null)->assertSet('dateUntil', null)
            ->set('dateFilter', ['from' => '2026-04-01', 'until' => '2026-04-15'])->call('applyDateFilters')->assertHasNoErrors();

        Filament::setTenant($company);
        Livewire::test($pageClass)->assertSet('dateFrom', '2026-03-10')->call('clearDateFilters')
            ->assertSet('dateFrom', null)->assertSet('dateUntil', null);
        Livewire::test($pageClass)->assertSet('dateFilter', ['from' => null, 'until' => null]);

        Filament::setTenant($otherCompany);
        Livewire::test($pageClass)->assertSet('dateFrom', '2026-04-01')->assertSet('dateUntil', '2026-04-15');

        $otherUser = User::factory()->create();
        $otherUser->companies()->attach($otherCompany, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($otherUser);
        Auth::setUser($otherUser);
        Livewire::test($pageClass)->assertSet('dateFrom', null)->assertSet('dateUntil', null);
    }

    #[DataProvider('operationLists')]
    public function test_lists_paginate_fifteen_records_without_a_sixty_record_limit_and_reset_page_when_filtering(string $pageClass, string $recordsProperty): void
    {
        [$user, $company] = $this->authenticateTenant();

        for ($i = 1; $i <= 61; $i++) {
            $this->createDatedListRecord($pageClass, $user, $company, sprintf('PAGE-%03d', $i), '2026-03-15');
        }

        $page = Livewire::test($pageClass)->assertSet('allCount', 61)
            ->assertSet($recordsProperty, fn ($records): bool => count($records) === 15)
            ->assertSee('1–15 de 61 registros')->assertSee('Página 1 de 5');
        $firstIds = array_column($page->get($recordsProperty), 'id');

        $page->call('nextPage')->assertSet('paginators.page', 2)
            ->assertSet($recordsProperty, fn ($records): bool => count($records) === 15)->assertSee('16–30 de 61 registros');
        $this->assertSame([], array_values(array_intersect($firstIds, array_column($page->get($recordsProperty), 'id'))));

        $page->call('setPage', 5)->assertSet($recordsProperty, fn ($records): bool => count($records) === 1)
            ->assertSee('PAGE-001')->assertSee('61–61 de 61 registros')
            ->set('search', 'PAGE-061')->assertSet('paginators.page', 1)->assertSee('PAGE-061')
            ->assertSet($recordsProperty, fn ($records): bool => count($records) === 1);

        $page->set('search', '')->call('setPage', 2)->call('setTab', 'all')->assertSet('paginators.page', 1)
            ->call('setPage', 2)->set('dateFilter', ['from' => '2026-03-15', 'until' => '2026-03-15'])
            ->call('applyDateFilters')->assertSet('paginators.page', 1)
            ->call('setPage', 2)->call('clearDateFilters')->assertSet('paginators.page', 1);
    }

    #[DataProvider('operationLists')]
    public function test_invalid_date_filters_preserve_the_last_applied_period(string $pageClass, string $recordsProperty): void
    {
        $this->authenticateTenant();

        Livewire::test($pageClass)->set('dateFilter', ['from' => '2026-03-10', 'until' => '2026-03-20'])
            ->call('applyDateFilters')->assertHasNoErrors()
            ->set('dateFilter', ['from' => '2026-03-21', 'until' => '2026-03-10'])
            ->call('applyDateFilters')->assertHasErrors(['dateFilter.until'])
            ->assertSet('dateFrom', '2026-03-10')->assertSet('dateUntil', '2026-03-20');

        Livewire::test($pageClass)->assertSet('dateFrom', '2026-03-10')->assertSet('dateUntil', '2026-03-20')
            ->set('dateFilter.from', '2026-02-30')->call('applyDateFilters')->assertHasErrors(['dateFilter.from']);
    }

    public function test_operation_creator_preserves_quick_customer_registration(): void
    {
        [, $company] = $this->authenticateTenant();

        $creator = Livewire::test(OperationRecordCreator::class)
            ->call('open', 'service-order')
            ->set('showNewCustomer', true)
            ->set('newCustomer', [
                'name' => 'Novo cliente Mary', 'document_type' => 'cpf',
                'document_number' => '52998224725', 'state_tax_indicator' => '9', 'state_tax_id' => null,
            ])
            ->call('createCustomer')->assertHasNoErrors()
            ->assertSet('showNewCustomer', false);

        $customerId = $creator->get('customerId');
        $this->assertNotNull($customerId);
        $this->assertDatabaseHas('company_partner', ['company_id' => $company->id, 'partner_id' => $customerId, 'is_active' => true]);
    }

    public function test_operation_styles_are_not_loaded_on_other_panels(): void
    {
        [, $company] = $this->authenticateTenant();
        $this->get(OperationDashboard::getUrl(tenant: $company))->assertOk()->assertSee('/build/assets/operation-', false);
        Auth::logout();
        $this->get('/admin/login')->assertOk()->assertDontSee('/build/assets/operation-', false);
    }

    public function test_service_order_detail_updates_through_the_service_layer(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-SAVE');

        Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])
            ->set('formData.solution', 'Solução registrada pela operação')
            ->set('formData.technician_observations', 'Teste de observação')
            ->call('save');

        $this->assertSame('Solução registrada pela operação', $order->fresh()->solution);
        $this->assertSame('Teste de observação', $order->fresh()->technician_observations);
    }

    public function test_service_order_record_replaces_navigation_with_three_actions_and_more(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-BOTTOM-ACTIONS');

        $this->get(ServiceOrderDetail::getUrl(['record' => $order], tenant: $company))
            ->assertOk()
            ->assertDontSee('aria-label="Navegação principal"', false)
            ->assertSee('aria-label="Ações do registro"', false)
            ->assertSee('--operation-columns: 4', false)
            ->assertSee('Mais')
            ->assertSee('Voltar')
            ->assertSee('Salvar')
            ->assertSee('Encerrar');

        $order->update(['status' => State::INVOICED]);

        $this->get(ServiceOrderDetail::getUrl(['record' => $order], tenant: $company))
            ->assertOk()
            ->assertSee('--operation-columns: 2', false)
            ->assertDontSee('aria-label="Navegação principal"', false);
    }

    public function test_service_order_detail_cannot_access_another_tenant_record(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $otherCompany = $this->createCompany($user, 'Outra Empresa');
        $otherOrder = $this->createServiceOrder($user, $otherCompany, 'OS-OP-HIDDEN');

        Livewire::test(ServiceOrderDetail::class, ['record' => $otherOrder->id])
            ->assertSet('order', null)
            ->assertSee('Ordem de serviço não encontrada.');
    }

    public static function signatureStates(): array
    {
        return ['aberta' => [State::OPEN->value], 'encerrada' => [State::CLOSED->value], 'faturada' => [State::INVOICED->value]];
    }

    #[DataProvider('signatureStates')]
    public function test_signature_actions_are_always_in_more(string $status): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-SIGNATURE-MENU');
        $order->update(['status' => State::from($status)]);

        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])->assertSee('Mais');
        $actions = collect($page->instance()->getFooter()->getData()['actions']);
        $this->assertTrue($actions->firstWhere('method', 'generateSignatureLink')['more']);
        $this->assertTrue($actions->firstWhere('method', 'openSignatureCapture')['more']);
        $this->assertNull($actions->firstWhere('method', 'openSignatureReuse'));

        $order->update(['customer_signature' => 'data:image/png;base64,signature']);
        $page->call('$refresh');
        $actions = collect($page->instance()->getFooter()->getData()['actions']);
        $this->assertTrue($actions->firstWhere('method', 'openSignatureReuse')['more']);
    }

    public function test_operation_generates_a_public_signature_link_and_replaces_the_previous_link(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-SIGNATURE-LINK');
        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])->call('generateSignatureLink')->assertSet('showSignatureLinkModal', true);
        $firstUrl = $page->get('signatureLink')['url'];
        $firstLink = $order->signatureLinks()->sole();
        $this->assertSame($user->id, $firstLink->created_by);
        $this->assertSame(now()->addDays(7)->toDateString(), $firstLink->expires_at->toDateString());
        $this->get($firstUrl)->assertOk()->assertSee($order->number);

        $page->call('generateSignatureLink');
        $this->assertNotSame($firstUrl, $page->get('signatureLink')['url']);
        $this->assertNotNull($firstLink->fresh()->revoked_at);
        $this->get($firstUrl)->assertStatus(410);
        $this->get($page->get('signatureLink')['url'])->assertOk();
    }

    public function test_operation_can_sign_immediately_and_preserves_unsaved_attendance(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-SIGN-NOW');
        $signature = 'data:image/png;base64,'.base64_encode('signature');

        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])
            ->set('formData.customer_observations', 'Anotação ainda não salva')
            ->call('openSignatureCapture')->assertSet('showSignatureModal', true)
            ->set('signatureData', ['name' => ' Maria da Silva ', 'signature' => $signature])
            ->call('saveCustomerSignature')->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)->assertSet('order.signature_present', true)
            ->assertSet('formData.customer_observations', 'Anotação ainda não salva');

        $order->refresh();
        $this->assertSame($signature, $order->customer_signature);
        $this->assertSame('Maria da Silva', $order->customer_signed_by_name);
        $this->assertNotNull($order->customer_signed_at);
        $this->assertSame($user->id, $order->updated_by);
        $this->assertSame('operation_panel', $order->customer_signature_metadata['channel']);
        $this->assertSame(0, $order->signatureLinks()->count());
        $this->assertDatabaseHas('audit_entries', ['auditable_id' => $order->id, 'event' => 'service_order.customer_signed', 'actor_user_id' => $user->id, 'source' => 'web']);

        $page->call('viewSignature')->assertSet('showSignatureViewModal', true)
            ->assertSet('signaturePreview.image', $signature)->assertSet('signaturePreview.name', 'Maria da Silva');
    }

    public function test_operation_validates_signer_and_signature(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-SIGN-VALIDATE');

        Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])
            ->call('openSignatureCapture')->call('saveCustomerSignature')->assertHasErrors(['signatureData.name', 'signatureData.signature'])
            ->set('signatureData', ['name' => 'Maria', 'signature' => 'not-a-png'])
            ->call('saveCustomerSignature')->assertHasErrors(['signatureData.signature']);

        $this->assertNull($order->fresh()->customer_signature);
    }

    public function test_operation_requires_confirmation_to_replace_a_signature_and_records_the_change(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-SIGN-REPLACE');
        $oldSignature = 'data:image/png;base64,'.base64_encode('first-signature');
        $newSignature = 'data:image/png;base64,'.base64_encode('second-signature');
        $order->update(['customer_signature' => $oldSignature, 'customer_signed_by_name' => 'Primeiro signatário', 'customer_signed_at' => now()->subDay()]);

        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])
            ->call('openSignatureCapture')->assertSet('showReplaceSignatureModal', true)->assertSet('showSignatureModal', false)
            ->set('showSignatureModal', true)->set('signatureData', ['name' => 'Segundo signatário', 'signature' => $newSignature])
            ->call('saveCustomerSignature')->assertHasErrors(['signatureData.signature']);
        $this->assertSame($oldSignature, $order->fresh()->customer_signature);

        $page->call('confirmSignatureReplacement')->assertSet('replaceSignature', true)
            ->call('saveCustomerSignature')->assertHasNoErrors()->assertSet('showSignatureModal', false);

        $this->assertSame($newSignature, $order->fresh()->customer_signature);
        $this->assertSame('Segundo signatário', $order->fresh()->customer_signed_by_name);
        $audit = AuditEntry::query()->where('auditable_id', $order->id)->where('event', 'service_order.customer_signature_replaced')->sole();
        $this->assertSame($user->id, $audit->actor_user_id);
        $this->assertSame('Primeiro signatário', $audit->diff['customer_signed_by_name']['before']);
        $this->assertSame(hash('sha256', $newSignature), $audit->diff['customer_signature_hash']['after']);
    }

    public function test_operation_does_not_overwrite_a_signature_received_while_collecting(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-SIGN-RACE');
        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])->call('openSignatureCapture');
        $signature = 'data:image/png;base64,'.base64_encode('public-signature');
        $generated = app(ServiceOrderSignatureLinkService::class)->create($order, $user->id);
        $this->post($generated['url'], ['customer_signed_by_name' => 'Cliente via link', 'customer_signature' => $signature, 'agreement' => '1'])->assertOk();

        $page->set('signatureData', ['name' => 'Outra pessoa', 'signature' => 'data:image/png;base64,'.base64_encode('other-signature')])
            ->call('saveCustomerSignature')->assertHasErrors(['signatureData.signature']);
        $this->assertSame($signature, $order->fresh()->customer_signature);
        $this->assertSame('Cliente via link', $order->fresh()->customer_signed_by_name);
    }

    public static function operationSignatureMethods(): array
    {
        return [['generateSignatureLink'], ['openSignatureCapture'], ['viewSignature'], ['openSignatureReuse']];
    }

    #[DataProvider('operationSignatureMethods')]
    public function test_signature_actions_cannot_access_another_company(string $method): void
    {
        [$user] = $this->authenticateTenant();
        $otherCompany = $this->createCompany($user, 'Outra empresa');
        $order = $this->createServiceOrder($user, $otherCompany, 'OS-OP-SIGN-FOREIGN');
        Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])->call($method)->assertStatus(404);
        $this->assertSame(0, ServiceOrderSignatureLink::query()->count());
        $this->assertNull($order->fresh()->customer_signature);
    }

    public function test_cancelled_orders_cannot_generate_links_or_collect_signatures(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-SIGN-CANCELLED');
        $order->update(['status' => State::CANCELLED]);

        foreach (['generateSignatureLink', 'openSignatureCapture', 'openSignatureReuse'] as $method) {
            Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])->call($method)->assertStatus(403);
        }

        $this->assertNull($order->fresh()->customer_signature);
        $this->assertSame(0, $order->signatureLinks()->count());
    }

    public function test_operation_reuses_signature_with_current_date_and_audits_origin(): void
    {
        $this->freezeTime();
        $defaultSignedAt = now()->startOfMinute()->toDateTimeString();
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-REUSE-TARGET');
        $source = $this->createSignatureSource($user, $company, $order);
        $original = $source->fresh()->only(['customer_signature', 'customer_signed_at', 'customer_signed_by_name', 'customer_signature_metadata']);
        app(ServiceOrderSignatureLinkService::class)->create($order, $user->id);

        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $source->id])
            ->set('formData.customer_observations', 'Anotação pendente')
            ->call('openSignatureReuse')->assertSet('showReuseSignatureModal', true)
            ->assertSet('signatureReuseSignedAt', now()->format('Y-m-d\TH:i'))
            ->assertSee('OS #'.$order->number)
            ->set('signatureTargetId', (string) $order->id)
            ->assertSee('Assinatura a reutilizar');
        $this->travel(5)->minutes();
        $page->call('reuseCustomerSignature')->assertHasNoErrors()
            ->assertSet('showReuseSignatureModal', false)->assertSet('order.signature_present', true)
            ->assertSet('formData.customer_observations', 'Anotação pendente');

        $order->refresh();
        $this->assertSame($source->customer_signature, $order->customer_signature);
        $this->assertSame($source->customer_signed_by_name, $order->customer_signed_by_name);
        $this->assertSame($defaultSignedAt, $order->customer_signed_at->toDateTimeString());
        $this->assertFalse($source->customer_signed_at->equalTo($order->customer_signed_at));
        $this->assertEquals($original, $source->fresh()->only(array_keys($original)));
        $metadata = $order->customer_signature_metadata;
        $this->assertSame('operation_signature_reuse', $metadata['channel']);
        $this->assertSame($source->id, $metadata['source_service_order_id']);
        $this->assertSame($source->number, $metadata['source_service_order_number']);
        $this->assertSame($source->customer_signed_at->toIso8601String(), $metadata['source_signed_at']);
        $this->assertSame($user->id, $metadata['reused_by']);
        $this->assertSame(now()->toIso8601String(), $metadata['reused_at']);
        $this->assertDatabaseHas('audit_entries', ['auditable_id' => $order->id, 'event' => 'service_order.customer_signature_reused', 'actor_user_id' => $user->id]);
        $link = $order->signatureLinks()->sole();
        $this->assertFalse($link->isUsable());
    }

    public function test_operation_can_edit_signature_date_while_preserving_actual_reuse_time(): void
    {
        $this->freezeTime();
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-REUSE-DATE');
        $source = $this->createSignatureSource($user, $company, $order);
        $chosenDate = now()->subDays(5)->setTime(14, 35);
        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $source->id])
            ->call('openSignatureReuse')->set('signatureTargetId', (string) $order->id)
            ->set('signatureReuseSignedAt', $chosenDate->format('Y-m-d\TH:i'))
            ->call('reuseCustomerSignature')->assertHasNoErrors();

        $order->refresh();
        $this->assertSame($chosenDate->toDateTimeString(), $order->customer_signed_at->toDateTimeString());
        $this->assertSame(now()->toIso8601String(), $order->customer_signature_metadata['reused_at']);
        $this->assertSame($source->customer_signed_at->toIso8601String(), $order->customer_signature_metadata['source_signed_at']);
        $audit = AuditEntry::query()->where('auditable_id', $order->id)->where('event', 'service_order.customer_signature_reused')->sole();
        $this->assertSame($chosenDate->toIso8601String(), $audit->diff['customer_signed_at']['after']);
        $page->call('openSignatureReuse')->assertSet('signatureReuseSignedAt', now()->format('Y-m-d\TH:i'));
    }

    public static function invalidReuseDates(): array
    {
        return [[''], ['invalid'], ['2026-02-30T10:30'], ['2026-12-24T25:00']];
    }

    #[DataProvider('invalidReuseDates')]
    public function test_operation_validates_reused_signature_date(string $date): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-REUSE-INVALID-DATE');
        $source = $this->createSignatureSource($user, $company, $order);
        Livewire::test(ServiceOrderDetail::class, ['record' => $source->id])
            ->call('openSignatureReuse')->set('signatureTargetId', (string) $order->id)
            ->set('signatureReuseSignedAt', $date)->call('reuseCustomerSignature')
            ->assertHasErrors(['signatureReuseSignedAt']);
        $this->assertNull($order->fresh()->customer_signature);
        $this->assertDatabaseMissing('audit_entries', ['auditable_id' => $order->id, 'event' => 'service_order.customer_signature_reused']);
    }

    public function test_operation_never_overwrites_a_signed_destination(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-REUSE-REPLACE');
        $source = $this->createSignatureSource($user, $company, $order);
        $order->update(['customer_signature' => 'data:image/png;base64,old', 'customer_signed_by_name' => 'Anterior', 'customer_signed_at' => now()]);

        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $source->id])->call('openSignatureReuse');
        $this->assertNotContains($order->id, array_column($page->instance()->reusableSignatureTargets, 'id'));
        $page->set('signatureTargetId', (string) $order->id)
            ->call('reuseCustomerSignature')->assertHasErrors(['signatureTargetId']);
        $this->assertSame('data:image/png;base64,old', $order->fresh()->customer_signature);
        $this->assertDatabaseMissing('audit_entries', ['auditable_id' => $order->id, 'event' => 'service_order.customer_signature_reused']);
    }

    public static function invalidSignatureTargets(): array
    {
        return [['other_customer'], ['other_company'], ['cancelled'], ['self']];
    }

    #[DataProvider('invalidSignatureTargets')]
    public function test_operation_rejects_ineligible_signature_targets(string $kind): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-REUSE-INVALID');
        $source = $this->createSignatureSource($user, $company, $order);
        match ($kind) {
            'other_customer' => $order->update(['customer_id' => $this->createCustomer($user, 'Outro cliente')->id]),
            'other_company' => $order->update(['company_id' => $this->createCompany($user, 'Outra empresa')->id]),
            'cancelled' => $order->update(['status' => State::CANCELLED]),
            'self' => null,
        };

        $targetId = $kind === 'self' ? $source->id : $order->id;
        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $source->id])->call('openSignatureReuse');
        $this->assertNotContains($targetId, array_column($page->instance()->reusableSignatureTargets, 'id'));
        $page->set('signatureTargetId', (string) $targetId)
            ->call('reuseCustomerSignature')->assertHasErrors(['signatureTargetId']);
        $this->assertNull($order->fresh()->customer_signature);
    }

    public static function signatureReuseChanges(): array
    {
        return [['target_signature'], ['source_signature'], ['source_unsigned'], ['source_customer'], ['target_customer'], ['target_cancelled']];
    }

    #[DataProvider('signatureReuseChanges')]
    public function test_operation_rechecks_signature_reuse_at_save(string $change): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-REUSE-RACE');
        $source = $this->createSignatureSource($user, $company, $order);
        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $source->id])
            ->call('openSignatureReuse')->set('signatureTargetId', (string) $order->id);
        $changedSignature = 'data:image/png;base64,changed';
        match ($change) {
            'target_signature' => $order->update(['customer_signature' => $changedSignature]),
            'source_signature' => $source->update(['customer_signature' => $changedSignature]),
            'source_unsigned' => $source->update(['customer_signature' => null]),
            'source_customer' => $source->update(['customer_id' => $this->createCustomer($user, 'Outro')->id]),
            'target_customer' => $order->update(['customer_id' => $this->createCustomer($user, 'Outro')->id]),
            'target_cancelled' => $order->update(['status' => State::CANCELLED]),
        };
        $page->call('reuseCustomerSignature')->assertHasErrors(['signatureTargetId']);
        $this->assertSame($change === 'target_signature' ? $changedSignature : null, $order->fresh()->customer_signature);
    }

    public function test_operation_searches_unsigned_destinations_by_number(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $first = $this->createServiceOrder($user, $company, 'OS-12345');
        $source = $this->createSignatureSource($user, $company, $first);
        $second = $this->createServiceOrder($user, $company, 'OS-67890');
        $second->update(['customer_id' => $first->customer_id, 'customer_signature' => '']);
        $foreign = $this->createServiceOrder($user, $company, 'OS-12345-OUTRO');

        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $source->id])->call('openSignatureReuse')
            ->assertSee('Buscar pelo número da OS')->assertSee($first->number)->assertSee($second->number)
            ->assertDontSee('Pesquisar pelo número da ordem')
            ->assertDontSee($foreign->number)
            ->call('searchSignatureTargets', ' 12345 ')
            ->assertSee($first->number)->assertDontSee($second->number)->assertDontSee($foreign->number)
            ->call('searchSignatureTargets', 'INEXISTENTE')->assertSee('Nenhum resultado encontrado');
        $this->assertSame([], $page->get('reusableSignatureTargets'));
        $page->call('reuseCustomerSignature')->assertHasErrors(['signatureTargetId'])
            ->call('searchSignatureTargets')
            ->set('signatureTargetId', (string) $second->id)
            ->call('searchSignatureTargets', '12345')->assertSet('signatureTargetId', (string) $second->id)
            ->assertSee($first->number)->assertSee($second->number)->assertDontSee($foreign->number);
    }

    public function test_signature_search_accepts_updates_from_pages_opened_before_search_select_upgrade(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $target = $this->createServiceOrder($user, $company, 'OS-LEGACY-12345');
        $source = $this->createSignatureSource($user, $company, $target);
        $other = $this->createServiceOrder($user, $company, 'OS-LEGACY-67890');
        $other->update(['customer_id' => $target->customer_id]);
        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $source->id])->call('openSignatureReuse')
            ->set('signatureTargetId', (string) $other->id)
            ->set('signatureTargetSearch', '12345')->assertHasNoErrors()
            ->assertSet('signatureTargetId', null)->assertSee($target->number)->assertDontSee($other->number)
            ->assertSee('Buscar pelo número da OS');
        $this->assertSame([$target->id], array_column($page->get('reusableSignatureTargets'), 'id'));
        $page->set('showReuseSignatureModal', false)->set('signatureTargetSearch', '67890')->assertHasNoErrors();
    }

    public function test_unsigned_orders_cannot_start_signature_reuse(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-SEM-ASSINATURA');
        Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])->call('openSignatureReuse')->assertForbidden();
    }

    private function createSignatureSource(User $user, Company $company, ServiceOrder $target): ServiceOrder
    {
        $source = $this->createServiceOrder($user, $company, 'OS-REUSE-SOURCE');
        $source->update([
            'customer_id' => $target->customer_id,
            'customer_signature' => 'data:image/png;base64,'.base64_encode('source-signature'),
            'customer_signed_by_name' => 'Maria da Silva',
            'customer_signed_at' => now()->subDays(2)->startOfMinute(),
            'customer_signature_metadata' => ['channel' => 'public_signature_link'],
        ]);

        return $source;
    }

    public function test_service_order_detail_adds_and_edits_services_and_refreshes_totals(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-ITEMS');
        $service = Service::factory()->create(['company_id' => $company->id, 'created_by' => $user->id, 'price' => 150]);

        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])
            ->set('formData.customer_observations', 'Anotação ainda não salva')
            ->call('openAddService')
            ->set('serviceData', [
                'service_id' => $service->id,
                'quantity' => '2',
                'unit_price' => '150,00',
                'discount_percentage' => '0,00',
                'discount_amount' => '0,00',
                'observations' => 'Serviço de manutenção',
            ])
            ->call('saveService')
            ->assertHasNoErrors()
            ->assertSet('showServiceModal', false)
            ->assertSet('formData.customer_observations', 'Anotação ainda não salva')
            ->assertSet('order.total', 'R$ 300,00');

        $item = $order->items()->sole();
        $this->assertSame($service->id, $item->service_id);
        $this->assertSame('Serviço de manutenção', $item->observations);

        $page->call('openEditService', $item->id)
            ->set('serviceData', [
                'service_id' => $service->id,
                'quantity' => '3',
                'unit_price' => '150,00',
                'discount_percentage' => '10,00',
                'discount_amount' => '45,00',
                'observations' => 'Serviço atualizado',
            ])
            ->call('saveService')
            ->assertHasNoErrors()
            ->assertSet('order.total', 'R$ 405,00');

        $this->assertSame('Serviço atualizado', $item->fresh()->observations);
        $this->assertSame(405.0, (float) $item->fresh()->total_amount);

        $page->call('openEditService', $item->id)->set('serviceData.observations', 'Somente observação')->call('saveService')
            ->assertHasNoErrors()
            ->assertSet('order.total', 'R$ 405,00');

        $page->call('openEditService', $item->id)
            ->set('serviceData.quantity', '1,50')
            ->set('serviceData.discount_percentage', '0,00')
            ->set('serviceData.discount_amount', '0,00')
            ->call('saveService')->assertHasNoErrors()
            ->assertSet('order.total', 'R$ 225,00');
    }

    public function test_service_order_detail_saves_attendance_equipment_and_technician(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-ATTENDANCE');
        $equipment = Equipment::query()->create([
            'company_id' => $company->id, 'owner_id' => $order->customer_id,
            'name' => 'Equipamento do cliente', 'created_by' => $user->id,
        ]);

        Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])
            ->set('formData.technician_id', $user->id)
            ->set('formData.equipment_id', $equipment->id)
            ->set('formData.customer_observations', 'Falha relatada pelo cliente')
            ->set('formData.items_received', 'Equipamento e cabo')
            ->set('formData.general_observations', 'Verificar conexões')
            ->call('save')->assertHasNoErrors();

        $order->refresh();
        $this->assertSame($user->id, $order->technician_id);
        $this->assertSame($equipment->id, $order->equipment_id);
        $this->assertSame('Falha relatada pelo cliente', $order->customer_observations);
        $this->assertSame('Equipamento e cabo', $order->items_received);
        $this->assertSame('Verificar conexões', $order->general_observations);
    }

    public function test_service_modal_recalculates_values_and_enforces_minimum_price(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-MINIMUM');
        $service = Service::factory()->create(['company_id' => $company->id, 'created_by' => $user->id, 'price' => 150, 'min_sale_price' => 140]);

        $page = Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])
            ->call('openAddService')->set('serviceData.service_id', $service->id)
            ->assertSet('serviceData.unit_price', 150)
            ->set('serviceData.quantity', 2)
            ->set('serviceData.discount_percentage', 10)
            ->assertSet('serviceData.discount_amount', 30)
            ->call('saveService')->assertHasErrors(['serviceData.unit_price'])
            ->assertSet('showServiceModal', true);

        $this->assertSame(0, $order->items()->count());

        $page->set('serviceData.discount_percentage', 5)->call('saveService')
            ->assertHasNoErrors()->assertSet('showServiceModal', false)
            ->assertSet('order.total', 'R$ 285,00');
    }

    public function test_service_order_detail_rejects_services_from_another_company(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-SERVICE-SCOPE');
        $otherCompany = $this->createCompany($user, 'Outra Empresa');
        $service = Service::factory()->create(['company_id' => $otherCompany->id, 'created_by' => $user->id]);

        Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])
            ->call('openAddService')
            ->set('serviceData', [
                'service_id' => $service->id, 'quantity' => '1', 'unit_price' => '150,00',
                'discount_percentage' => 0, 'discount_amount' => 0,
            ])->call('saveService')->assertHasErrors(['serviceData.service_id']);

        $this->assertSame(0, $order->items()->count());
    }

    public function test_service_order_detail_rejects_unrelated_equipment_and_technicians(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-SELECTION-SCOPE');
        $otherCustomer = $this->createCustomer($user, 'Outro cliente');
        $equipment = Equipment::query()->create([
            'company_id' => $company->id, 'owner_id' => $otherCustomer->id,
            'name' => 'Equipamento de outro cliente', 'created_by' => $user->id,
        ]);
        $otherUser = User::factory()->create();

        Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])
            ->set('formData.equipment_id', $equipment->id)
            ->set('formData.technician_id', $otherUser->id)
            ->call('save')->assertHasErrors(['formData.equipment_id', 'formData.technician_id']);

        $this->assertNull($order->fresh()->equipment_id);
        $this->assertSame($user->id, $order->fresh()->technician_id);
    }

    public function test_service_order_detail_does_not_allow_service_changes_when_closed(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-CLOSED');
        $order->update(['status' => State::CLOSED]);

        Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])
            ->assertDontSee('aria-label="Adicionar serviço"', false)
            ->call('openAddService')->assertStatus(403);
    }

    public function test_service_order_detail_cannot_edit_an_item_from_another_order(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $order = $this->createServiceOrder($user, $company, 'OS-OP-OWN-ITEM');
        $otherOrder = $this->createServiceOrder($user, $company, 'OS-OP-OTHER-ITEM');
        $service = Service::factory()->create(['company_id' => $company->id, 'created_by' => $user->id]);
        $item = $otherOrder->items()->create([
            'service_id' => $service->id, 'quantity' => 1, 'unit_price' => 150, 'created_by' => $user->id,
        ]);

        Livewire::test(ServiceOrderDetail::class, ['record' => $order->id])
            ->call('openEditService', $item->id)->assertStatus(404);

        $this->assertSame(150.0, (float) $item->fresh()->unit_price);
    }

    public function test_requisition_detail_can_cancel_an_open_requisition(): void
    {
        [$user, $company] = $this->authenticateTenant();
        $customer = $this->createCustomer($user, 'Cliente Requisição');
        $requisition = Requisition::query()->create([
            'number' => 'REQ-OP-001',
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'sale_date' => today()->toDateString(),
            'status' => RequisitionStatus::OPEN,
            'stock_reserved' => false,
            'stock_consumed' => false,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);

        Livewire::test(RequisitionDetail::class, ['record' => $requisition->id])
            ->call('requestOperationConfirmation', 'cancel')
            ->assertSet('showConfirmation', true)
            ->call('confirmOperation')->assertHasNoErrors();

        $this->assertSame(RequisitionStatus::CANCELLED, $requisition->fresh()->status);
    }

    /**
     * @return array{User, Company}
     */
    private function authenticateTenant(): array
    {
        $user = User::factory()->create();
        $company = $this->createCompany($user, 'Empresa Operação');

        $user->companies()->attach($company, [
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);
        Auth::setUser($user);
        Filament::setCurrentPanel('operation');
        Filament::setTenant($company);

        return [$user, $company];
    }

    private function createCompany(User $user, string $name): Company
    {
        return Company::query()->create([
            'name' => $name.' '.Str::uuid(),
            'document_number' => fake()->numerify('########000199'),
            'address' => ['city' => 'Sao Paulo', 'state' => 'SP'],
            'email' => Str::slug($name).'-'.Str::lower(Str::random(6)).'@example.com',
            'is_active' => true,
            'created_by' => $user->id,
        ]);
    }

    private function createCustomer(User $user, string $name): Partner
    {
        $partner = Partner::query()->create([
            'name' => $name,
            'document_type' => 'CPF',
            'document_number' => fake()->numerify('###########'),
            'created_by' => $user->id,
        ]);

        CompanyPartner::query()->create([
            'partner_id' => $partner->id,
            'company_id' => Filament::getTenant()->getKey(),
            'type' => ['customer'],
            'is_active' => true,
        ]);

        return $partner;
    }

    private function createServiceOrder(User $user, Company $company, string $number): ServiceOrder
    {
        $customer = $this->createCustomer($user, 'Cliente '.$number);

        return ServiceOrder::query()->create([
            'number' => $number,
            'customer_id' => $customer->id,
            'company_id' => $company->id,
            'order_date' => today()->toDateString(),
            'status' => State::OPEN,
            'priority' => Priority::NORMAL,
            'type' => Type::MAINTENANCE,
            'technician_id' => $user->id,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
    }

    private function createDatedListRecord(string $pageClass, User $user, Company $company, string $number, string $date, string $status = 'open'): ServiceOrder|Requisition
    {
        $customer = $this->createCustomer($user, 'Cliente '.$number);
        $data = ['number' => $number, 'company_id' => $company->id, 'customer_id' => $customer->id, 'created_by' => $user->id, 'updated_by' => $user->id];

        return $pageClass === ServiceOrderQueue::class
            ? ServiceOrder::query()->create([...$data, 'order_date' => $date, 'status' => constant(State::class.'::'.strtoupper($status)), 'priority' => Priority::NORMAL, 'type' => Type::MAINTENANCE])
            : Requisition::query()->create([...$data, 'sale_date' => $date, 'delivery_date' => $date, 'status' => RequisitionStatus::from($status)]);
    }
}
