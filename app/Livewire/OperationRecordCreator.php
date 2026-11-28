<?php

namespace App\Livewire;

use App\Enum\Equipment\Type as EquipmentType;
use App\Enum\Requisition\Status;
use App\Enum\ServiceOrder\Priority;
use App\Enum\ServiceOrder\State;
use App\Enum\ServiceOrder\Type;
use App\Enum\Tax\StateTaxIndicator;
use App\Filament\Operation\OperationModules;
use App\Filament\Operation\Pages\Requisitions\RequisitionDetail;
use App\Filament\Operation\Pages\ServiceOrders\ServiceOrderDetail;
use App\Models\Partner;
use App\Services\Cnpj\CnpjConsultationService;
use App\Services\Equipment\EquipmentService;
use App\Services\Partner\CompanyPartnerCnpjImportService;
use App\Services\Partner\PartnerService;
use App\Services\Partner\QuickCreateCustomerPartnerService;
use App\Services\Requisition\RequisitionService;
use App\Services\ServiceOrder\ServiceOrderService;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Mary\Traits\Toast;

class OperationRecordCreator extends Component
{
    use Toast;

    private function authorizeModule(string $kind): void
    {
        abort_unless(in_array($kind, ['service-order', 'requisition'], true)
            && OperationModules::allows($kind === 'service-order' ? 'service_orders' : 'requisitions'), 403);
    }

    public bool $showModal = false;

    #[Locked]
    public string $kind = 'service-order';

    public int|string|null $customerId = null;

    public array $customers = [];

    public int|string|null $equipmentId = null;

    public array $equipments = [];

    public bool $showNewEquipment = false;

    public array $newEquipment = [];

    public bool $showNewCustomer = false;

    public array $newCustomer = [];

    #[Locked]
    public array $cnpjLookup = [];

    #[On('operation-create-record')]
    public function open(string $kind): void
    {
        $this->authorizeModule($kind);
        abort_unless(Filament::getTenant() && in_array($kind, ['service-order', 'requisition'], true), 403);
        $this->resetValidation();
        $this->kind = $kind;
        $this->customerId = null;
        $this->resetEquipment();
        $this->showNewCustomer = false;
        $this->cnpjLookup = [];
        $this->newCustomer = ['name' => '', 'document_type' => 'cnpj', 'document_number' => '', 'state_tax_indicator' => '9', 'state_tax_id' => ''];
        $this->searchCustomers();
        $this->showModal = true;
    }

    public function searchCustomers(string $search = ''): void
    {
        $this->authorizeModule($this->kind);
        $companyId = Filament::getTenant()?->getKey();
        abort_unless($companyId, 403);
        $options = app(PartnerService::class)->searchForSelect($search, $companyId, 'customer');

        if ($this->customerId && $this->customerQuery()->whereKey($this->customerId)->exists()) {
            $options[$this->customerId] = app(PartnerService::class)->getLabelForSelect((int) $this->customerId);
        }

        $this->customers = collect($options)->map(fn ($name, $id): array => ['id' => (int) $id, 'name' => $name])->values()->all();
    }

    public function createCustomer(): void
    {
        $this->authorizeModule($this->kind);
        abort_unless(Filament::getTenant(), 403);
        $data = $this->validate([
            'newCustomer.name' => 'required|string|max:60',
            'newCustomer.document_type' => ['required', Rule::in(['cpf', 'cnpj'])],
            'newCustomer.document_number' => 'required|string|max:20',
            'newCustomer.state_tax_indicator' => ['required', Rule::in(['1', '2', '9'])],
            'newCustomer.state_tax_id' => 'nullable|string|max:30',
        ])['newCustomer'];
        $digits = preg_replace('/\D/', '', $data['document_number']);
        $data['document_number'] = $data['document_type'] === 'cpf'
            ? preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $digits)
            : preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', $digits);
        $service = app(QuickCreateCustomerPartnerService::class);
        $lookup = $data['document_type'] === 'cnpj'
            && ($this->cnpjLookup['document_number'] ?? null) === $data['document_number']
            && ($this->cnpjLookup['company_id'] ?? null) === Filament::getTenant()->getKey()
                ? $this->cnpjLookup
                : null;
        $record = $service->create((int) Auth::id(), Filament::getTenant()->getKey(), [...$data, 'invoice_threshold' => 0], $lookup);

        if (! $record) {
            $this->addError('newCustomer.document_number', $service->getMessageUser());

            return;
        }

        $this->customerId = $record->partner_id;
        $this->updatedCustomerId();
        $this->showNewCustomer = false;
        $this->searchCustomers();
        $this->success('Cliente cadastrado.');
    }

    public function updatedCustomerId(): void
    {
        $this->resetEquipment();
        $this->searchEquipments();
    }

    private function resetEquipment(): void
    {
        $this->equipmentId = null;
        $this->equipments = [];
        $this->showNewEquipment = false;
        $this->newEquipment = ['name' => '', 'type' => EquipmentType::OTHER->value, 'placa' => '', 'mark' => '', 'model' => '', 'serial_number' => ''];
        $this->resetValidation(['equipmentId', 'newEquipment.name', 'newEquipment.type', 'newEquipment.placa', 'newEquipment.mark', 'newEquipment.model', 'newEquipment.serial_number']);
    }

    public function searchEquipments(string $search = ''): void
    {
        $this->authorizeModule($this->kind);
        $tenant = Filament::getTenant();
        abort_unless($tenant, 403);
        $this->equipments = [];

        if (! $this->customerQuery()->whereKey($this->customerId)->exists()) {
            return;
        }

        $service = app(EquipmentService::class);
        $options = $service->searchForSelect($search, $tenant->getKey(), (int) $this->customerId);

        if ($this->equipmentId && $tenant->equipments()->where('owner_id', $this->customerId)->whereKey($this->equipmentId)->exists()) {
            $options[$this->equipmentId] = $service->getLabelForSelect((int) $this->equipmentId);
        }

        $this->equipments = collect($options)->map(fn ($name, $id): array => ['id' => (int) $id, 'name' => $name])->values()->all();
    }

    public function createEquipment(): void
    {
        $this->authorizeModule($this->kind);
        $tenant = Filament::getTenant();
        abort_unless($tenant && OperationModules::allows('equipments'), 403);

        $this->validate(['customerId' => ['required', 'integer']]);
        if (! $this->customerQuery()->whereKey($this->customerId)->exists()) {
            $this->addError('customerId', 'Selecione um cliente ativo desta empresa.');

            return;
        }

        $data = $this->validate([
            'newEquipment.name' => ['required', 'string', 'max:255'],
            'newEquipment.type' => ['required', Rule::enum(EquipmentType::class)],
            'newEquipment.placa' => [Rule::requiredIf(in_array($this->newEquipment['type'] ?? null, [EquipmentType::CAR->value, EquipmentType::TRUCK->value], true)), 'nullable', 'string', 'max:7'],
            'newEquipment.mark' => ['nullable', 'string', 'max:255'],
            'newEquipment.model' => ['nullable', 'string', 'max:255'],
            'newEquipment.serial_number' => ['nullable', 'string', 'max:255'],
        ])['newEquipment'];
        $service = app(EquipmentService::class);
        $record = $service->createForCompany($tenant, [...$data, 'owner_id' => $this->customerId, 'created_by' => Auth::id()]);

        if (! $record) {
            $this->addError('newEquipment.name', $service->getMessageUser());

            return;
        }

        $this->resetEquipment();
        $this->equipmentId = $record->getKey();
        $this->searchEquipments();
        $this->success('Equipamento cadastrado.');
    }

    public function lookupCnpj(): void
    {
        $this->authorizeModule($this->kind);
        $tenant = Filament::getTenant();
        abort_unless($tenant, 403);
        $this->cnpjLookup = [];
        $this->resetValidation();
        $this->validate([
            'newCustomer.document_type' => ['required', Rule::in(['cnpj'])],
            'newCustomer.document_number' => ['required', 'regex:/^(\d{14}|\d{2}\.\d{3}\.\d{3}\/\d{4}-\d{2})$/'],
        ], [
            'newCustomer.document_number.regex' => 'Informe um CNPJ completo para realizar a consulta.',
        ]);

        $service = app(CnpjConsultationService::class);
        $vo = $service->consult($this->newCustomer['document_number'], [
            'company_id' => $tenant->getKey(),
            'user_id' => Auth::id(),
            'source' => 'operation_create_customer',
        ]);

        if (! $vo) {
            $this->addError('newCustomer.document_number', $service->getMessageUser() ?: 'Não foi possível consultar o CNPJ informado.');

            return;
        }

        $registration = $vo->getMainStateRegistration();
        $this->newCustomer = array_replace($this->newCustomer, [
            'name' => $vo->companyName,
            'document_number' => $vo->formattedTaxId(),
            'state_tax_id' => $registration?->number ?? '',
            'state_tax_indicator' => $registration?->number
                ? StateTaxIndicator::CONTRIBUINTE_ICMS->value
                : StateTaxIndicator::NAO_CONTRIBUINTE->value,
        ]);
        $this->cnpjLookup = [
            'company_id' => $tenant->getKey(),
            'document_number' => $vo->formattedTaxId(),
            'address' => CompanyPartnerCnpjImportService::mapAddressFromVo($vo),
            'contact' => CompanyPartnerCnpjImportService::mapContactFromVo($vo),
        ];
    }

    public function create(): void
    {
        $this->authorizeModule($this->kind);
        $tenant = Filament::getTenant();
        abort_unless($tenant, 403);
        $this->validate(['customerId' => ['required', 'integer']]);

        if (! $this->customerQuery()->whereKey($this->customerId)->exists()) {
            $this->addError('customerId', 'Selecione um cliente ativo desta empresa.');

            return;
        }

        $this->validate([
            'equipmentId' => ['nullable', 'integer', Rule::exists('equipments', 'id')->where('company_id', $tenant->getKey())->where('owner_id', $this->customerId)->whereNull('deleted_at')],
        ]);

        $data = ['customer_id' => $this->customerId, 'company_id' => $tenant->getKey(), 'equipment_id' => $this->equipmentId ?: null];

        if ($this->kind === 'service-order') {
            $service = app(ServiceOrderService::class);
            $record = $service->create([...$data, 'order_date' => now(), 'status' => State::OPEN, 'priority' => Priority::NORMAL, 'type' => Type::MAINTENANCE], (int) Auth::id());
            $page = ServiceOrderDetail::class;
        } else {
            $service = app(RequisitionService::class);
            $record = $service->create([...$data, 'sale_date' => now(), 'delivery_date' => now(), 'status' => Status::OPEN], (int) Auth::id());
            $page = RequisitionDetail::class;
        }

        if ($service->hasError() || ! $record) {
            $this->addError('customerId', $service->getMessageUser());

            return;
        }

        $this->showModal = false;
        $this->redirect($page::getUrl(['record' => $record], tenant: $tenant), navigate: true);
    }

    public function updatedNewCustomer(mixed $value, ?string $key = null): void
    {
        if (in_array($key, ['document_type', 'document_number'], true)) {
            $this->cnpjLookup = [];
            $this->resetValidation();
        }

        if ($key === 'document_type') {
            $this->newCustomer['document_number'] = '';
        }
    }

    private function customerQuery(): Builder
    {
        return Partner::query()->whereHas('companies', fn ($query) => $query
            ->where('companies.id', Filament::getTenant()?->getKey())
            ->where('company_partner.is_active', true)
            ->whereJsonContains('company_partner.type', 'customer'));
    }

    public function render(): View
    {
        return view('livewire.operation-record-creator');
    }
}
