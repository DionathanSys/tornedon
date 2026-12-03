<?php

namespace App\Services\ServiceOrder\Support;

use App\Enums\AttachmentType;
use App\Models\CompanyPreference;
use App\Models\ServiceOrder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ServiceOrderPdfDataFormatter
{
    /** @var array<string, string|null> */
    private array $companyLogos = [];

    public function __construct(private readonly ServiceOrderPdfImageOptimizer $imageOptimizer) {}

    /**
     * @return array<string, mixed>
     */
    public function format(ServiceOrder $serviceOrder, bool $includeServicePhotos = false): array
    {
        $requisition = $serviceOrder->requisition;
        $travelValue = (float) $serviceOrder->travel_value;
        $itemsTotal = round((float) $serviceOrder->services_total_amount - $travelValue, 2);
        $productsTotal = round((float) $serviceOrder->requisition_total_amount, 2);
        $discountTotal = round(
            (float) $serviceOrder->discount_amount + (float) ($requisition?->discount_amount ?? 0),
            2
        );
        $grandTotal = round((float) $serviceOrder->grand_total_amount, 2);
        $invoiceDiscount = round($serviceOrder->invoice_discount_amount + ($requisition?->invoice_discount_amount ?? 0), 2);

        $additionalInfoLabels = [
            'accessories' => 'Acessorios entregues',
            'avaria' => 'Avaria identificada',
            'budget' => 'Orcamento alinhado',
            'cleaning' => 'Limpeza executada',
            'guidance' => 'Orientacoes ao cliente',
            'parts' => 'Pecas substituidas',
            'pending' => 'Pendencia encontrada',
            'test' => 'Teste realizado',
            'warranty' => 'Garantia informada',
            'other' => 'Outro',
        ];

        $headerLines = [
            ['label' => 'Empresa', 'value' => $serviceOrder->company?->name ?? '-', 'class' => 'muted'],
            [
                'label' => 'Cliente',
                'value' => $serviceOrder->customer?->name ?? '-',
                'secondary_value' => $serviceOrder->customer?->document_number,
            ],
        ];

        $responsibles = collect([
            [
                'label' => 'Equipamento',
                'value' => $serviceOrder->equipment?->identifier ?? $serviceOrder->equipment?->name,
                'secondary_value' => filled($serviceOrder->equipment?->identifier)
                    ? $serviceOrder->equipment?->name
                    : null,
            ],
            ['label' => 'Tecnico', 'value' => $serviceOrder->technician?->name],
            ['label' => 'Supervisor', 'value' => $serviceOrder->supervisor?->name],
            ['label' => 'Vendedor', 'value' => $serviceOrder->salesperson?->name],
        ])->filter(fn (array $field) => filled($field['value']) || filled($field['secondary_value'] ?? null))
            ->values()
            ->all();

        $equipmentLines = $this->buildEquipmentLines($serviceOrder->equipment);

        $summaryLines = collect([
            ['label' => 'Serviços', 'value' => $this->formatMoney($itemsTotal)],
            $productsTotal > 0 ? ['label' => 'Produtos', 'value' => $this->formatMoney($productsTotal)] : null,
            $travelValue > 0 ? ['label' => 'Deslocamento', 'value' => $this->formatMoney($travelValue)] : null,
            $discountTotal > 0
                ? ['label' => 'Desconto total', 'value' => $this->formatMoney($discountTotal)]
                : null,
            ['label' => 'Valor total', 'value' => $this->formatMoney($grandTotal)],
            $invoiceDiscount > 0 ? ['label' => 'Desconto de fechamento', 'value' => $this->formatMoney($invoiceDiscount)] : null,
            $invoiceDiscount > 0 ? ['label' => 'Líquido após fechamento', 'value' => $this->formatMoney($grandTotal - $invoiceDiscount)] : null,
        ])->filter()->values()->all();

        $items = $serviceOrder->items->map(fn ($item) => [
            'service' => $item->service?->name ?? '-',
            'quantity' => $this->formatQuantity($item->quantity),
            'unit_price' => $this->formatMoney($item->unit_price),
            'discount_amount' => $this->formatMoney($item->discount_amount),
            'total_amount' => $this->formatMoney($item->total_amount),
            'observations' => $item->observations ?? '-',
        ])->all();

        $requisitionData = null;

        if ($requisition !== null) {
            $requisitionData = [
                'title' => 'Requisição #'.$requisition->number,
                'items' => $requisition->items->map(fn ($item) => [
                    'product' => $item->product?->name ?? '-',
                    'unit_of_measure' => $item->unit_of_measure ?? '-',
                    'quantity' => $this->formatQuantity($item->quantity),
                    'unit_price' => $this->formatMoney($item->unit_price),
                    'discount_amount' => $this->formatMoney($item->discount_amount),
                    'total_amount' => $this->formatMoney($item->total_amount),
                    'observations' => $item->observations ?? '-',
                ])->all(),
            ];
        }

        $additionalInfoText = $this->buildAdditionalInfoText($serviceOrder->additional_info ?? [], $additionalInfoLabels);

        return [
            'title' => '#'.$serviceOrder->number.' - '.$serviceOrder->status?->description(),
            // 'status' => $serviceOrder->status?->description() ?? '-',
            'order_date' => $this->formatDate($serviceOrder->order_date),
            'completion_date' => $this->formatDate($serviceOrder->completion_date),
            'header_lines' => $headerLines,
            'responsibles' => $responsibles,
            'equipment_lines' => $equipmentLines,
            'items' => $items,
            'requisition' => $requisitionData,
            'customer_observations' => $serviceOrder->customer_observations ?? null,
            'solution' => $serviceOrder->solution ?? null,
            'technician_observations' => $serviceOrder->technician_observations ?? null,
            'additional_info_text' => $additionalInfoText,
            'summary_lines' => $summaryLines,
            'follow_up_responsible_name' => $serviceOrder->follow_up_responsible_name,
            // Twice the display resolution keeps signatures readable in print.
            'customer_signature' => $this->imageOptimizer->resizeDataUri($serviceOrder->customer_signature, 520, 220),
            'customer_signed_at' => $this->formatCustomerSignedAt($serviceOrder),
            'customer_signed_by_name' => $serviceOrder->customer_signed_by_name,
            'generated_at' => now()->format('d/m/Y H:i'),
            'company_logo' => $this->resolveCompanyLogo($serviceOrder),
            'company_name' => $serviceOrder->company?->name ?? '-',
            'service_photos' => $includeServicePhotos ? $this->buildServicePhotos($serviceOrder) : [],
        ];
    }

    private function buildServicePhotos(ServiceOrder $serviceOrder): array
    {
        $photos = [];
        $attachments = $serviceOrder->currentAttachmentsOfType(AttachmentType::SERVICE_PHOTO)
            ->where('company_id', $serviceOrder->company_id)
            ->orderBy('id')
            ->get();

        foreach ($attachments as $attachment) {
            try {
                $disk = Storage::disk($attachment->disk);

                if (! $disk->exists($attachment->path)) {
                    continue;
                }

                $contents = $disk->get($attachment->path);
                $dimensions = filled($contents) ? @getimagesizefromstring($contents) : false;

                if (! $dimensions || ! in_array($dimensions['mime'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
                    continue;
                }

                $scale = min(680 / $dimensions[0], (filled($attachment->description) ? 600 : 800) / $dimensions[1], 1);
                $photos[] = [
                    'name' => $attachment->original_name,
                    'description' => $attachment->description,
                    'src' => 'data:'.$dimensions['mime'].';base64,'.base64_encode($contents),
                    'width' => (int) floor($dimensions[0] * $scale),
                    'height' => (int) floor($dimensions[1] * $scale),
                ];
            } catch (\Exception $e) {
                Log::warning('Não foi possível incluir foto do serviço no PDF.', [
                    'service_order_id' => $serviceOrder->id,
                    'attachment_id' => $attachment->id,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return $photos;
    }

    private function formatDate($date): string
    {
        return $date?->format('d/m/Y') ?? '-';
    }

    private function formatCustomerSignedAt(ServiceOrder $serviceOrder): ?string
    {
        if ($serviceOrder->customer_signed_at === null) {
            return null;
        }

        $display = CompanyPreference::get(
            'service_order_signature_date_display',
            $serviceOrder->company_id,
            'date',
        );

        return match ($display) {
            'datetime' => $serviceOrder->customer_signed_at->format('d/m/Y H:i'),
            'none' => null,
            default => $serviceOrder->customer_signed_at->format('d/m/Y'),
        };
    }

    private function formatMoney($value): string
    {
        return 'R$ '.number_format((float) $value, 2, ',', '.');
    }

    private function formatQuantity($value): string
    {
        return number_format((float) $value, 3, ',', '.');
    }

    /**
     * @param  array<int|string, mixed>  $additionalInfo
     * @param  array<string, string>  $labels
     */
    private function buildAdditionalInfoText(array $additionalInfo, array $labels): ?string
    {
        $normalized = collect($additionalInfo);

        if ($normalized->isEmpty()) {
            return null;
        }

        $first = $normalized->first();

        if (is_array($first) && array_key_exists('type', $first)) {
            $normalized = $normalized
                ->map(function ($item) use ($labels) {
                    if (! is_array($item)) {
                        return null;
                    }

                    $type = $item['type'] ?? null;
                    $label = filled($type)
                        ? ($labels[$type] ?? (string) $type)
                        : 'Outro';
                    $observation = $item['observation'] ?? null;

                    return [
                        'label' => $label,
                        'value' => filled($observation) ? $observation : null,
                    ];
                })
                ->filter();
        } else {
            $normalized = $normalized
                ->map(function ($value, $key) use ($labels) {
                    $label = $labels[(string) $key] ?? (string) $key;

                    return [
                        'label' => $label,
                        'value' => is_scalar($value) ? (string) $value : null,
                    ];
                })
                ->filter();
        }

        return $normalized
            ->map(function ($info) {
                if (! is_array($info)) {
                    return null;
                }

                $label = $info['label'] ?? null;
                $value = $info['value'] ?? null;

                if (filled($label) && filled($value)) {
                    return "{$label}: {$value}";
                }

                return $label ?: $value;
            })
            ->filter()
            ->implode(' | ');
    }

    private function resolveCompanyLogo(ServiceOrder $serviceOrder): ?string
    {
        if (! filled($serviceOrder->company?->logo_path)) {
            return null;
        }

        $diskName = config('uploads.logo_disk');
        $logoPath = $serviceOrder->company->logo_path;
        $cacheKey = json_encode([$diskName, $logoPath]);

        if (array_key_exists($cacheKey, $this->companyLogos)) {
            return $this->companyLogos[$cacheKey];
        }

        $logoDisk = Storage::disk($diskName);

        if (! $logoDisk->exists($logoPath)) {
            return $this->companyLogos[$cacheKey] = null;
        }

        $contents = (string) $logoDisk->get($logoPath);
        $dimensions = @getimagesizefromstring($contents);
        $logoMime = $dimensions['mime'] ?? ($logoDisk->mimeType($logoPath) ?: 'image/png');
        $source = 'data:'.$logoMime.';base64,'.base64_encode($contents);

        // Three times the 58px display size is sufficient for the printed logo.
        return $this->companyLogos[$cacheKey] = $this->imageOptimizer->resizeDataUri($source, 174, 174);
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function buildEquipmentLines($equipment): array
    {
        if (! $equipment) {
            return [];
        }

        return collect([
            ['label' => 'Nome', 'value' => $equipment->identifier.' - '.$equipment->name],
        ])->filter(fn (array $field) => filled($field['value']))
            ->values()
            ->all();
    }
}
