<?php

namespace App\Filament\Clusters\Sales\Resources\ServiceOrders\Pages\Actions;

use App\Models\ServiceOrder;
use App\Services\ServiceOrder\ServiceOrderService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class FindServiceOrderPdfAction
{
    public static function make(): Action
    {
        return Action::make('findServiceOrderPdf')
            ->label('PDF ordem de serviço')
            ->icon(Heroicon::DocumentArrowDown)
            ->modalHeading('PDF da ordem de serviço')
            ->modalSubmitActionLabel('Baixar PDF')
            ->modalSubmitAction(fn (Action $action, $livewire): Action => $action->disabled(
                fn (): bool => ! self::find(data_get(collect($livewire->mountedActions)->last(), 'data.number')),
            ))
            ->schema([
                TextInput::make('number')
                    ->label('Número da ordem de serviço')
                    ->required()
                    ->maxLength(255)
                    ->autofocus()
                    ->live(debounce: 300)
                    ->helperText(function (?string $state): string|HtmlString {
                        if (blank($state)) {
                            return 'Digite o número da ordem para consultar.';
                        }

                        $order = self::find($state);

                        if (! $order) {
                            return 'Ordem de serviço não encontrada.';
                        }

                        $details = '<span class="text-success-600">Ordem de serviço encontrada.</span><br>Cliente: '.e($order->customer?->name ?? 'Não informado');

                        if ($order->equipment) {
                            $details .= '<br>Equipamento: '.e(collect([$order->equipment->name, $order->equipment->identifier])->filter()->unique()->implode(' — '));
                        }

                        return new HtmlString($details);
                    }),
                Toggle::make('include_service_photos')
                    ->label('Incluir fotos do serviço no PDF')
                    ->default(false),
            ])
            ->action(function (array $data, Action $action): ?StreamedResponse {
                $order = self::find($data['number'] ?? null);

                if (! $order) {
                    throw ValidationException::withMessages([
                        'mountedActions.'.$action->getNestingIndex().'.data.number' => 'Ordem de serviço não encontrada.',
                    ]);
                }

                $service = app(ServiceOrderService::class);
                $pdf = $service->pdf($order, (int) Auth::id(), (bool) ($data['include_service_photos'] ?? false));

                if (! $pdf) {
                    Notification::make()->title($service->getMessage() ?: 'Não foi possível gerar o PDF.')->danger()->send();

                    return null;
                }

                return response()->streamDownload(function () use ($pdf): void {
                    echo base64_decode($pdf);
                }, 'ordem-servico-'.$order->number.'.pdf', ['Content-Type' => 'application/pdf']);
            });
    }

    private static function find(?string $number): ?ServiceOrder
    {
        $tenant = Filament::getTenant();

        if (! $tenant || blank($number)) {
            return null;
        }

        $number = trim($number);
        $query = ServiceOrder::query()
            ->where('company_id', $tenant->getKey())
            ->with(['customer', 'equipment']);

        return (clone $query)->where('number', $number)->first()
            ?? (ctype_digit($number) ? $query->where('number', str_pad($number, 5, '0', STR_PAD_LEFT))->first() : null);
    }
}
