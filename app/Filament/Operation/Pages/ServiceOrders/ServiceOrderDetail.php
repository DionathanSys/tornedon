<?php

namespace App\Filament\Operation\Pages\ServiceOrders;

use App\Enum\ServiceOrder\State;
use App\Exceptions\ServiceOrderSignatureException;
use App\Filament\Operation\Concerns\HasOperationActions;
use App\Filament\Operation\Concerns\HasServiceOrderProducts;
use App\Filament\Operation\OperationPage;
use App\Models\Equipment;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Services\ServiceDiscount\ServiceDiscountService;
use App\Services\ServiceOrder\CloseServiceOrderWorkflow;
use App\Services\ServiceOrder\OperationalSheetPdfService;
use App\Services\ServiceOrder\ServiceOrderService;
use App\Services\ServiceOrder\ServiceOrderSignatureLinkService;
use App\Services\ServiceOrderItem\ServiceOrderItemService;
use App\Support\OperationMoney;
use App\Support\ServiceOrderOperationalSheet;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Mary\Traits\Toast;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ServiceOrderDetail extends OperationPage
{
    use HasOperationActions, HasServiceOrderProducts, Toast;

    protected static ?string $title = 'Detalhe da OS';

    protected static ?string $slug = 'ordens/{record}';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.operation.pages.service-order-detail';

    public ?array $order = null;

    #[Locked]
    public string $order_id = '';

    public array $formData = [];

    public bool $showServiceModal = false;

    #[Locked]
    public ?int $editingItemId = null;

    public array $serviceData = ['service_id' => null, 'quantity' => 1, 'unit_price' => '', 'discount_percentage' => 0, 'discount_amount' => 0, 'observations' => ''];

    public array $services = [];

    public bool $showDefectModal = false;

    #[Locked]
    public ?int $editingDefectId = null;

    public array $defectData = ['report' => ''];

    public bool $showSignatureModal = false;

    public bool $showReplaceSignatureModal = false;

    public bool $showSignatureLinkModal = false;

    public bool $showSignatureViewModal = false;

    public bool $showReuseSignatureModal = false;

    public ?string $signatureTargetId = null;

    // Accept Livewire updates from pages opened before search moved into the select.
    public string $signatureTargetSearch = '';

    public array $reusableSignatureTargets = [];

    public string $signatureReuseSignedAt = '';

    #[Locked]
    public array $signatureReusePreview = [];

    #[Locked]
    public ?string $sourceSignatureRevision = null;

    public array $signatureData = ['name' => '', 'signature' => null];

    #[Locked]
    public bool $replaceSignature = false;

    #[Locked]
    public ?string $signatureRevision = null;

    #[Locked]
    public array $signatureLink = [];

    #[Locked]
    public array $signaturePreview = [];

    public bool $showPdfModal = false;

    public bool $includeServicePhotos = false;

    #[Locked]
    public ?string $pdfPreviewUrl = null;

    protected function getOperationActions(): array
    {
        $order = $this->tenantOrder();
        $actions = [['label' => 'Voltar', 'icon' => 'o-arrow-left', 'url' => ServiceOrderQueue::getUrl(tenant: Filament::getTenant())]];
        if ($order) {
            $actions[] = ['label' => 'PDF da ordem', 'icon' => 'o-document-text', 'method' => 'downloadServiceOrderPdf', 'more' => true];
        }
        if ($order && $this->operationalSheetEnabled) {
            $actions[] = ['label' => 'Imprimir ficha operacional', 'icon' => 'o-printer', 'method' => 'printOperationalSheet', 'more' => true];
        }

        if ($order && in_array($order->status, [State::OPEN, State::CLOSED], true)) {
            $actions[] = ['label' => 'Salvar', 'icon' => 'o-check', 'method' => 'save', 'primary' => true];
        }

        if ($order?->status === State::OPEN) {
            $actions[] = ['label' => 'Encerrar', 'icon' => 'o-check-circle', 'method' => 'close', 'confirm' => true];
            $actions[] = ['label' => 'Cancelar', 'icon' => 'o-x-circle', 'method' => 'cancel', 'confirm' => true];
        }

        if ($order && filled($order->customer_signature)) {
            $actions[] = ['label' => 'Ver assinatura', 'icon' => 'o-eye', 'method' => 'viewSignature', 'more' => true];
        }

        if ($order && $order->status !== State::CANCELLED) {
            $actions[] = ['label' => filled($order->customer_signature) ? 'Assinar novamente' : 'Assinar agora', 'icon' => 'o-pencil-square', 'method' => 'openSignatureCapture', 'more' => true];
            if (filled($order->customer_signature)) {
                $actions[] = ['label' => 'Reutilizar assinatura', 'icon' => 'o-document-duplicate', 'method' => 'openSignatureReuse', 'more' => true];
            }

            if (blank($order->customer_signature)) {
                $actions[] = ['label' => 'Link para assinatura', 'icon' => 'o-link', 'method' => 'generateSignatureLink', 'more' => true];
            }
        }

        return $actions;
    }

    public function mount(int|string $record): void
    {
        $this->order_id = (string) $record;
        $this->loadOrder();
    }

    public function loadOrder(bool $preserveForm = false): void
    {
        $order = $this->tenantOrder()?->load(['customer', 'technician', 'equipment', 'items.service', 'requisition.items.product']);

        if (! $order) {
            $this->order = null;

            return;
        }

        $this->order = [
            'id' => $order->id,
            'number' => $order->number,
            'status' => $order->status?->value,
            'status_label' => $order->status?->description() ?? '-',
            'status_color' => $order->status?->color() ?? 'gray',
            'priority' => $order->priority?->description() ?? '-',
            'type' => $order->type?->description() ?? '-',
            'order_date' => $order->order_date?->format('d/m/Y') ?? '-',
            'location' => $order->location ?? '-',
            'customer_name' => $order->customer?->name ?? '-',
            'customer_doc' => $order->customer?->document_number ?? '-',
            'technician_name' => $order->technician?->name ?? 'Não atribuído',
            'equipment_name' => $order->equipment?->name ?? '-',
            'equipment_identifier' => $order->equipment?->identifier ?? '-',
            'solution' => $order->solution ?? '',
            'technician_observations' => $order->technician_observations ?? '',
            'customer_observations' => $order->customer_observations ?? '',
            'items_received' => $order->items_received ?? '',
            'general_observations' => $order->general_observations ?? '',
            'items' => $order->items->map(fn ($item): array => [
                'id' => $item->id,
                'name' => $item->service?->name ?? '-',
                'quantity' => number_format((float) $item->quantity, 2, ',', '.'),
                'unit_price' => 'R$ '.number_format((float) $item->unit_price, 2, ',', '.'),
                'total' => 'R$ '.number_format((float) $item->total_amount, 2, ',', '.'),
                'observations' => $item->observations,
            ])->all(),
            'total' => 'R$ '.number_format((float) $order->grand_total_amount, 2, ',', '.'),
            'services_total' => 'R$ '.number_format((float) $order->services_total_amount, 2, ',', '.'),
            'products_total' => 'R$ '.number_format((float) $order->requisition_total_amount, 2, ',', '.'),
            'can_edit_products' => $order->state()->canEdit() && (! $order->requisition || ($order->requisition->company_id === $order->company_id && $order->requisition->state()->canEdit())),
            'requisition_label' => $order->requisition ? 'Requisição #'.$order->requisition->number.' · '.$order->requisition->status->description() : null,
            'products' => $order->requisition?->items->map(fn ($item): array => [
                'id' => $item->id,
                'name' => $item->product?->name ?? '-',
                'code' => $item->product?->product_code ?? '-',
                'quantity' => number_format((float) $item->quantity, 3, ',', '.'),
                'unit' => $item->unit_of_measure,
                'unit_price' => 'R$ '.number_format((float) $item->unit_price, 2, ',', '.'),
                'discount' => 'R$ '.number_format((float) $item->discount_amount, 2, ',', '.'),
                'total' => 'R$ '.number_format((float) $item->total_amount, 2, ',', '.'),
                'observations' => $item->observations,
            ])->all() ?? [],
            'can_edit' => in_array($order->status, [State::OPEN, State::CLOSED], true),
            'is_open' => $order->status === State::OPEN,
            'signature_present' => filled($order->customer_signature),
            'signed_by_name' => $order->customer_signed_by_name,
            'signed_at' => $order->customer_signed_at?->format('d/m/Y H:i'),
        ];

        if ($this->operationalSheetEnabled) {
            $this->order['defects'] = $order->defects->map(fn ($defect): array => $defect->only(['id', 'report']))->all();
            $this->order['entry_mileage'] = $order->equipment?->isVehicle() ? $order->entry_mileage : null;
        }

        if (! $preserveForm) {
            $this->formData = $order->only(['technician_id', 'equipment_id', 'customer_observations', 'items_received', 'general_observations', 'solution', 'technician_observations']);
            if ($this->operationalSheetEnabled) {
                $this->formData['defects'] = $this->order['defects'];
                if ($order->equipment?->isVehicle()) {
                    $this->formData['entry_mileage'] = $order->entry_mileage;
                }
            }
        }
    }

    #[Computed]
    public function operationalSheetEnabled(): bool
    {
        return ServiceOrderOperationalSheet::enabled(Filament::getTenant()?->getKey());
    }

    #[Computed]
    public function selectedEquipmentIsVehicle(): bool
    {
        return $this->operationalSheetEnabled && ServiceOrderOperationalSheet::isVehicle(
            Filament::getTenant()?->getKey(), $this->formData['equipment_id'] ?? null, $this->tenantOrder()?->customer_id,
        );
    }

    public function updatedFormData(mixed $value, ?string $key = null): void
    {
        if ($key === 'equipment_id') {
            unset($this->formData['entry_mileage']);
            if ($this->operationalSheetEnabled) {
                $this->formData['entry_mileage'] = null;
            }
            unset($this->selectedEquipmentIsVehicle);
        }
    }

    public function addDefect(): void
    {
        $this->editableDefectOrder();
        $this->resetValidation();
        $this->editingDefectId = null;
        $this->defectData = ['report' => ''];
        $this->showDefectModal = true;
    }

    public function openEditDefect(int $defectId): void
    {
        $order = $this->editableDefectOrder();
        $defect = $order->defects()->find($defectId);
        abort_unless($defect, 404);
        $this->resetValidation();
        $this->editingDefectId = $defect->id;
        $this->defectData = $defect->only(['report']);
        $this->showDefectModal = true;
    }

    public function saveDefect(bool $createAnother = false): void
    {
        $order = $this->editableDefectOrder();
        $data = $this->validate(['defectData.report' => 'required|string|max:10000'], [
            'defectData.report.required' => 'Descreva o defeito relatado.',
        ])['defectData'];
        $defects = $order->defects()->get()->map(fn ($defect): array => $defect->only(['id', 'report']));

        if ($this->editingDefectId !== null) {
            abort_unless($defects->contains('id', $this->editingDefectId), 404);
            $defects = $defects->map(fn (array $defect): array => $defect['id'] === $this->editingDefectId ? array_replace($defect, $data) : $defect);
        } else {
            $defects->push($data);
        }

        if ($this->persistDefects($order, $defects->all())) {
            if ($createAnother) {
                $this->addDefect();
            } else {
                $this->showDefectModal = false;
            }
        }
    }

    public function removeDefect(int $defectId): void
    {
        $order = $this->editableDefectOrder();
        abort_unless($order->defects()->whereKey($defectId)->exists(), 404);
        $defects = $order->defects()->whereKeyNot($defectId)->get()->map(fn ($defect): array => $defect->only(['id', 'report']))->all();
        $this->persistDefects($order, $defects);
    }

    private function editableDefectOrder(): ServiceOrder
    {
        $order = $this->tenantOrder();
        abort_unless($order, 404);
        abort_unless($this->operationalSheetEnabled, 403);
        abort_unless(in_array($order->status, [State::OPEN, State::CLOSED], true), 403);

        return $order;
    }

    private function persistDefects(ServiceOrder $order, array $defects): bool
    {
        $service = app(ServiceOrderService::class);
        $updated = $service->update($order, ['defects' => $defects], (int) Auth::id());

        if ($service->hasError() || ! $updated) {
            $this->error($service->getMessageUser());

            return false;
        }

        $this->loadOrder(preserveForm: true);
        $this->formData['defects'] = $this->order['defects'];
        $this->success('Defeitos atualizados.');

        return true;
    }

    #[Computed]
    public function floatingActions(): array
    {
        $actions = [];

        if ($this->order['can_edit_products'] ?? false) {
            $actions[] = ['label' => 'Adicionar produto', 'icon' => 'o-cube', 'method' => 'openAddProduct'];
        }

        if ($this->operationalSheetEnabled && ($this->order['can_edit'] ?? false)) {
            $actions[] = ['label' => 'Adicionar defeito', 'icon' => 'o-wrench-screwdriver', 'method' => 'addDefect'];
        }

        return array_merge($actions, array_values(array_filter($this->getOperationActions(), fn ($action) => ($action['method'] ?? null) !== 'printOperationalSheet')));
    }

    public function printOperationalSheet(): StreamedResponse
    {
        $order = $this->tenantOrder();
        abort_unless($order, 404);

        return app(OperationalSheetPdfService::class)->download($order);
    }

    public function openServiceOrderPdf(): void
    {
        $this->includeServicePhotos = false;
        $this->showPdfModal = true;
        $this->refreshServiceOrderPdf();
    }

    public function updatedIncludeServicePhotos(): void
    {
        if ($this->showPdfModal) {
            $this->refreshServiceOrderPdf();
        }
    }

    private function refreshServiceOrderPdf(): void
    {
        $order = $this->tenantOrder();
        abort_unless($order, 404);
        $this->pdfPreviewUrl = null;
        $service = app(ServiceOrderService::class);
        $data = $service->preview($order, (int) Auth::id(), $this->includeServicePhotos);

        if (! ($data['pdf'] ?? null)) {
            $this->error($service->getMessage() ?: 'Não foi possível gerar o PDF da ordem de serviço.');

            return;
        }

        $token = (string) Str::uuid();
        Cache::put('pdf_preview:'.$token, [
            'pdf' => $data['pdf'],
            'filename' => 'ordem-servico-'.$order->number.'.pdf',
        ], now()->addMinutes(5));
        $this->pdfPreviewUrl = URL::temporarySignedRoute('pdf-preview.show', now()->addMinutes(5), ['token' => $token]);
    }

    public function downloadServiceOrderPdf(): ?StreamedResponse
    {
        $order = $this->tenantOrder();
        abort_unless($order, 404);
        $service = app(ServiceOrderService::class);
        $pdf = $service->pdf($order, (int) Auth::id(), $this->includeServicePhotos);

        if (! $pdf) {
            $this->error($service->getMessage() ?: 'Não foi possível gerar o PDF da ordem de serviço.');

            return null;
        }

        return response()->streamDownload(function () use ($pdf): void {
            echo base64_decode($pdf);
        }, 'ordem-servico-'.$order->number.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function generateSignatureLink(): void
    {
        $order = $this->signatureOrder();

        try {
            $generated = app(ServiceOrderSignatureLinkService::class)->create($order, (int) Auth::id());
        } catch (ServiceOrderSignatureException $exception) {
            $this->error($exception->getMessage());
            $this->loadOrder(preserveForm: true);

            return;
        } catch (\Throwable $exception) {
            report($exception);
            $this->error('Não foi possível gerar o link de assinatura. Tente novamente.');

            return;
        }

        $this->signatureLink = ['url' => $generated['url'], 'expires_at' => $generated['expires_at']->format('d/m/Y H:i')];
        $this->showSignatureLinkModal = true;
    }

    public function openSignatureCapture(): void
    {
        $order = $this->signatureOrder();
        $this->resetValidation();
        $this->signatureData = ['name' => '', 'signature' => null];
        $this->replaceSignature = false;
        $this->signatureRevision = filled($order->customer_signature) ? hash('sha256', $order->customer_signature) : null;
        $this->showSignatureModal = false;
        $this->loadOrder(preserveForm: true);

        if ($this->signatureRevision !== null) {
            $this->showReplaceSignatureModal = true;
        } else {
            $this->showReplaceSignatureModal = false;
            $this->showSignatureModal = true;
        }
    }

    public function confirmSignatureReplacement(): void
    {
        abort_unless($this->showReplaceSignatureModal && $this->signatureRevision !== null, 403);
        $order = $this->signatureOrder();

        if (hash('sha256', (string) $order->customer_signature) !== $this->signatureRevision) {
            $this->showReplaceSignatureModal = false;
            $this->error('A assinatura da OS mudou. Reabra a coleta para conferir e tentar novamente.');
            $this->loadOrder(preserveForm: true);

            return;
        }

        $this->replaceSignature = true;
        $this->showReplaceSignatureModal = false;
        $this->showSignatureModal = true;
    }

    public function saveCustomerSignature(): void
    {
        abort_unless($this->showSignatureModal, 403);
        $order = $this->signatureOrder();
        if (is_string($this->signatureData['name'] ?? null)) {
            $this->signatureData['name'] = trim($this->signatureData['name']);
        }
        $data = $this->validate([
            'signatureData.name' => ['required', 'string', 'max:255'],
            'signatureData.signature' => ['required', 'string', 'starts_with:data:image/png;base64,', 'max:2500000'],
        ], [
            'signatureData.name.required' => 'Informe o nome de quem está assinando.',
            'signatureData.name.max' => 'O nome deve ter no máximo 255 caracteres.',
            'signatureData.signature.required' => 'Faça a assinatura no campo indicado.',
            'signatureData.signature.starts_with' => 'A assinatura deve estar no formato PNG.',
            'signatureData.signature.max' => 'A assinatura excede o tamanho máximo permitido.',
        ])['signatureData'];

        try {
            app(ServiceOrderSignatureLinkService::class)->signInPerson($order, $data['name'], $data['signature'], (int) Auth::id(), request(), $this->replaceSignature, $this->signatureRevision);
        } catch (ServiceOrderSignatureException $exception) {
            $this->addError('signatureData.signature', $exception->getMessage());
            $this->loadOrder(preserveForm: true);

            return;
        } catch (\Throwable $exception) {
            report($exception);
            $this->error('Não foi possível salvar a assinatura. Tente novamente.');

            return;
        }

        $this->showSignatureModal = false;
        $this->signatureData = ['name' => '', 'signature' => null];
        $this->replaceSignature = false;
        $this->signatureRevision = null;
        $this->signatureLink = [];
        $this->signaturePreview = [];
        $this->loadOrder(preserveForm: true);
        $this->success('Assinatura salva com sucesso.');
    }

    public function openSignatureReuse(): void
    {
        $order = $this->signatureOrder();
        abort_unless(filled($order->customer_signature), 403);
        $this->resetValidation();
        $this->signatureTargetId = null;
        $this->signatureTargetSearch = '';
        $this->signatureReuseSignedAt = now()->format('Y-m-d\TH:i');
        $this->sourceSignatureRevision = hash('sha256', $order->customer_signature);
        $this->signatureReusePreview = ['image' => $order->customer_signature, 'name' => $order->customer_signed_by_name, 'number' => $order->number];
        $this->showReuseSignatureModal = true;
        $this->searchSignatureTargets();
        $this->loadOrder(preserveForm: true);
    }

    private function signatureTargetQuery(): Builder
    {
        $order = $this->signatureOrder();

        return ServiceOrder::query()->where('company_id', $order->company_id)
            ->where('customer_id', $order->customer_id)->whereNotNull('customer_id')
            ->whereKeyNot($order->id)->where('status', '!=', State::CANCELLED->value)
            ->where(fn (Builder $query) => $query->whereNull('customer_signature')->orWhere('customer_signature', ''));
    }

    public function updatedSignatureTargetSearch(): void
    {
        if (! $this->showReuseSignatureModal) {
            return;
        }

        $this->signatureTargetId = null;
        $this->resetValidation('signatureTargetId');
        $this->searchSignatureTargets($this->signatureTargetSearch);
    }

    public function searchSignatureTargets(string $search = ''): void
    {
        abort_unless($this->showReuseSignatureModal, 403);
        $query = $this->signatureTargetQuery();
        $records = (clone $query)
            ->when(trim($search) !== '', fn (Builder $query) => $query->where('number', 'like', '%'.trim($search).'%'))
            ->orderByDesc('order_date')->orderByDesc('id')->limit(50)->get(['id', 'number', 'status', 'order_date']);

        if ($selected = (clone $query)->find($this->signatureTargetId)) {
            $records = $records->push($selected)->unique('id');
        }

        $this->reusableSignatureTargets = $records
            ->map(fn (ServiceOrder $target): array => ['id' => $target->id, 'name' => 'OS #'.$target->number.' · '.$target->status->description().' · '.($target->order_date?->format('d/m/Y') ?? 'Data não informada')])->values()->all();
    }

    public function reuseCustomerSignature(): void
    {
        abort_unless($this->showReuseSignatureModal, 403);
        $order = $this->signatureOrder();
        $this->validate([
            'signatureTargetId' => ['required', 'integer'],
            'signatureReuseSignedAt' => ['required', 'date_format:Y-m-d\TH:i'],
        ], [
            'signatureTargetId.required' => 'Selecione a OS que receberá a assinatura.',
            'signatureReuseSignedAt.required' => 'Informe a data e hora da assinatura.',
            'signatureReuseSignedAt.date_format' => 'Informe uma data e hora válidas para a assinatura.',
        ]);

        try {
            $signedAt = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $this->signatureReuseSignedAt, config('app.timezone'));
            $target = app(ServiceOrderSignatureLinkService::class)->reuseSignature($order, (int) $this->signatureTargetId, (int) Auth::id(), request(), $signedAt, $this->sourceSignatureRevision);
        } catch (ServiceOrderSignatureException $exception) {
            $this->addError('signatureTargetId', $exception->getMessage());
            $this->loadOrder(preserveForm: true);

            return;
        } catch (\Throwable $exception) {
            report($exception);
            $this->error('Não foi possível reutilizar a assinatura. Tente novamente.');

            return;
        }

        $this->showReuseSignatureModal = false;
        $this->signatureTargetId = null;
        $this->signatureTargetSearch = '';
        $this->signatureReuseSignedAt = '';
        $this->reusableSignatureTargets = [];
        $this->sourceSignatureRevision = null;
        $this->signatureReusePreview = [];
        $this->loadOrder(preserveForm: true);
        $this->success('Assinatura aplicada à OS #'.$target->number.' com sucesso.');
    }

    public function viewSignature(): void
    {
        $order = $this->tenantOrder();
        abort_unless($order && filled($order->customer_signature), 404);
        $this->signaturePreview = ['image' => $order->customer_signature, 'name' => $order->customer_signed_by_name, 'signed_at' => $order->customer_signed_at?->format('d/m/Y H:i')];
        $this->showSignatureViewModal = true;
    }

    private function signatureOrder(): ServiceOrder
    {
        $order = $this->tenantOrder();
        abort_unless($order, 404);
        abort_if($order->status === State::CANCELLED, 403);

        return $order;
    }

    #[Computed]
    public function technicians(): array
    {
        return User::query()->whereHas('companies', fn ($query) => $query->where('companies.id', Filament::getTenant()?->getKey()))
            ->orderBy('name')->get(['id', 'name'])->toArray();
    }

    #[Computed]
    public function equipments(): array
    {
        return Equipment::query()->where('company_id', Filament::getTenant()?->getKey())->where('owner_id', $this->tenantOrder()?->customer_id)
            ->orderBy('name')->get()->map(fn ($equipment): array => ['id' => $equipment->id, 'name' => trim($equipment->name.' '.$equipment->identifier)])->all();
    }

    public function save(): bool
    {
        $order = $this->tenantOrder();

        if (! $order || ! in_array($order->status, [State::OPEN, State::CLOSED], true)) {
            return false;
        }

        if (! $this->operationalSheetEnabled) {
            abort_if((bool) array_intersect(['defects', 'entry_mileage'], array_keys($this->formData)), 403);
        }

        $rules = [
            'formData.technician_id' => ['nullable', 'integer', Rule::in(array_column($this->technicians, 'id'))],
            'formData.equipment_id' => ['nullable', 'integer', Rule::exists('equipments', 'id')->where('company_id', $order->company_id)->where('owner_id', $order->customer_id)->whereNull('deleted_at')],
            'formData.customer_observations' => 'nullable|string',
            'formData.items_received' => 'nullable|string',
            'formData.general_observations' => 'nullable|string',
            'formData.solution' => 'nullable|string',
            'formData.technician_observations' => 'nullable|string',
        ];
        if ($this->operationalSheetEnabled) {
            $rules += [
                'formData.entry_mileage' => $this->selectedEquipmentIsVehicle ? 'nullable|integer|min:0|max:4294967295' : 'prohibited',
                'formData.defects' => 'present|array|max:100',
                'formData.defects.*' => 'array:id,report',
                'formData.defects.*.id' => ['nullable', 'integer', 'distinct', Rule::exists('service_order_defects', 'id')->where('service_order_id', $order->id)],
                'formData.defects.*.report' => 'required|string|max:10000',
            ];
        }
        $data = $this->validate($rules)['formData'];
        $service = app(ServiceOrderService::class);
        $updated = $service->update($order, $data, (int) Auth::id());

        if ($service->hasError() || ! $updated) {
            $this->error($service->getMessageUser());

            return false;
        }

        $this->loadOrder();
        $this->success($service->getMessage());

        return true;
    }

    public function openAddService(): void
    {
        abort_unless($this->tenantOrder()?->status === State::OPEN, 403);
        $this->resetValidation();
        $this->editingItemId = null;
        $this->serviceData = ['service_id' => null, 'quantity' => 1, 'unit_price' => '', 'discount_percentage' => 0, 'discount_amount' => 0, 'observations' => ''];
        $this->searchServices();
        $this->showServiceModal = true;
    }

    public function openEditService(int $itemId): void
    {
        $order = $this->tenantOrder();
        abort_unless($order?->status === State::OPEN, 403);
        $item = $order->items()->find($itemId);
        abort_unless($item, 404);
        $this->resetValidation();
        $this->editingItemId = $item->id;
        $this->serviceData = $item->only(['service_id', 'quantity', 'unit_price', 'discount_percentage', 'discount_amount', 'observations']);
        $this->searchServices();
        $this->showServiceModal = true;
    }

    public function searchServices(string $search = ''): void
    {
        abort_unless(Filament::getTenant(), 403);
        $query = Service::query()->where('company_id', Filament::getTenant()->getKey());
        $records = (clone $query)->where(fn ($query) => $query->where('name', 'like', "%{$search}%")->orWhere('service_code', 'like', "%{$search}%"))->orderBy('name')->limit(30)->get();

        if ($selected = (clone $query)->find($this->serviceData['service_id'] ?? null)) {
            $records = $records->push($selected)->unique('id');
        }

        $this->services = $records->map(fn ($service): array => ['id' => $service->id, 'name' => "[{$service->service_code}] {$service->name}"])->values()->all();
    }

    public function updatedServiceData(mixed $value, ?string $key = null): void
    {
        $order = $this->tenantOrder();
        abort_unless($order?->status === State::OPEN, 403);

        if ($key === 'service_id') {
            $service = Service::query()->where('company_id', $order->company_id)->find($value);

            if (! $service) {
                return;
            }

            $this->serviceData['unit_price'] = (float) $service->price;
            $discount = app(ServiceDiscountService::class)->resolveAutomaticDiscount(
                companyId: $order->company_id, customerId: $order->customer_id, service: $service,
                quantity: max(0.001, OperationMoney::amount($this->serviceData['quantity'] ?? 1)), unitPrice: (float) $service->price,
            );
            $this->serviceData['discount_percentage'] = $discount['discount_percentage'];
            $this->serviceData['discount_amount'] = $discount['discount_amount'];
        } elseif (in_array($key, ['quantity', 'unit_price', 'discount_percentage', 'discount_amount'], true)) {
            $subtotal = OperationMoney::amount($this->serviceData['quantity']) * OperationMoney::amount($this->serviceData['unit_price']);

            if ($key === 'discount_amount') {
                $this->serviceData['discount_percentage'] = $subtotal > 0 ? round(OperationMoney::amount($value) / $subtotal * 100, 2) : 0;
            } else {
                $this->serviceData['discount_amount'] = round($subtotal * OperationMoney::amount($this->serviceData['discount_percentage']) / 100, 2);
            }
        }
    }

    #[Computed]
    public function minimumServicePrice(): ?string
    {
        $service = Service::query()->where('company_id', Filament::getTenant()?->getKey())->find($this->serviceData['service_id'] ?? null);
        $minimum = (float) ($service?->min_sale_price ?? 0);

        return $minimum > 0 ? 'Preço mínimo após desconto: R$ '.number_format($minimum, 2, ',', '.') : null;
    }

    #[Computed]
    public function serviceTotal(): string
    {
        $total = OperationMoney::amount($this->serviceData['quantity'] ?? 0) * OperationMoney::amount($this->serviceData['unit_price'] ?? 0) - OperationMoney::amount($this->serviceData['discount_amount'] ?? 0);

        return 'R$ '.number_format($total, 2, ',', '.');
    }

    public function saveService(bool $createAnother = false): void
    {
        $order = $this->tenantOrder();
        abort_unless($order?->status === State::OPEN, 403);

        foreach (['quantity', 'unit_price', 'discount_percentage', 'discount_amount'] as $field) {
            $this->serviceData[$field] = OperationMoney::normalize($this->serviceData[$field] ?? null);
        }

        $data = $this->validate([
            'serviceData.service_id' => ['required', 'integer', Rule::exists('services', 'id')->where('company_id', $order->company_id)->whereNull('deleted_at')],
            'serviceData.quantity' => 'required|numeric|min:0.001',
            'serviceData.unit_price' => 'required|numeric|min:0',
            'serviceData.discount_percentage' => 'required|numeric|min:0|max:100',
            'serviceData.discount_amount' => 'required|numeric|min:0',
            'serviceData.observations' => 'nullable|string|max:1000',
        ])['serviceData'];
        $service = app(ServiceOrderItemService::class);

        if ($this->editingItemId) {
            $item = $order->items()->find($this->editingItemId);
            abort_unless($item, 404);
            $result = $service->update($item, $data, (int) Auth::id());
        } else {
            $result = $service->create([...$data, 'service_order_id' => $order->id], (int) Auth::id());
        }

        if ($service->hasError() || ! $result) {
            $this->addError('serviceData.unit_price', $service->getMessageUser());

            return;
        }

        $this->showServiceModal = false;
        $this->loadOrder(preserveForm: true);
        $this->success($service->getMessage());

        if ($createAnother) {
            $this->openAddService();
        }
    }

    public function close(): void
    {
        $order = $this->tenantOrder();

        if (! $order || $order->status !== State::OPEN) {
            return;
        }

        $workflow = app(CloseServiceOrderWorkflow::class);

        if (! $workflow->execute($order, (int) Auth::id(), false)) {
            $this->error($workflow->getMessageUser());

            return;
        }

        $this->loadOrder();
        $this->success($workflow->getMessage());
    }

    public function cancel(): void
    {
        $order = $this->tenantOrder();

        if (! $order || $order->status !== State::OPEN) {
            return;
        }

        $service = app(ServiceOrderService::class);
        $result = $service->cancel($order, (int) Auth::id());

        if ($service->hasError() || ! $result) {
            $this->error($service->getMessageUser());

            return;
        }

        $this->loadOrder();
        $this->success($service->getMessage());
    }

    private function tenantOrder(): ?ServiceOrder
    {
        $tenant = Filament::getTenant();

        return $tenant ? ServiceOrder::query()->where('company_id', $tenant->getKey())->whereKey($this->order_id)->first() : null;
    }
}
