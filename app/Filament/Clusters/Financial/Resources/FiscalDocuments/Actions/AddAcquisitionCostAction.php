<?php

namespace App\Filament\Clusters\Financial\Resources\FiscalDocuments\Actions;

use App\Models\FiscalDocument;
use App\Models\StockMovement;
use App\Services\FiscalDocument\AdditionalAcquisitionCostService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;

class AddAcquisitionCostAction
{
    public static function make(): Action
    {
        return Action::make('addAcquisitionCost')->label('Adicionar custo à entrada')->icon('heroicon-o-currency-dollar')
            ->visible(fn (FiscalDocument $record): bool => Filament::auth()->user() && Filament::getTenant()
                && app(AdditionalAcquisitionCostService::class)->canAdd(Filament::auth()->user(), Filament::getTenant(), $record))
            ->modalDescription('Registre frete ou despesas recebidos depois da entrada, por item. A parcela retida atualiza o estoque; a parcela já consumida aparece separadamente no relatório pela data deste lançamento. Quantidades e vendas anteriores são preservadas. Lance ou vincule a cobrança no financeiro separadamente, sem duplicar o custo.')
            ->schema([
                Hidden::make('request_key')->default(fn () => (string) Str::uuid())->required(),
                Select::make('entry_movement_id')->label('Item da entrada')->options(fn (FiscalDocument $record) => StockMovement::where('company_id', $record->company_id)
                    ->where('source_type', 'fiscal_document')->where('source_id', $record->id)->where('type', 'entry')->with('product')
                    ->get()->mapWithKeys(fn (StockMovement $movement): array => [$movement->id => '#'.$movement->id.' — '.$movement->product?->name]))->required()->native(false),
                TextInput::make('amount')->label('Custo adicional (R$)')->numeric()->minValue(0.01)->step(0.01)->required(),
                TextInput::make('reason')->label('Motivo / referência da cobrança')->maxLength(500)->required(),
            ])->action(function (FiscalDocument $record, array $data): void {
                $adjustment = app(AdditionalAcquisitionCostService::class)->add($record, $data, Filament::auth()->user(), Filament::getTenant());
                Notification::make()->success()->title('Custo registrado')
                    ->body('Estoque: R$ '.number_format($adjustment->inventory_amount, 2, ',', '.').' | Parcela já consumida: R$ '.number_format($adjustment->consumed_amount, 2, ',', '.'))->send();
            });
    }
}
