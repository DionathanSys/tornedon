<?php

namespace App\Filament\Clusters\Financial\Resources\FiscalDocuments\Schemas;

use App\Models\FiscalDocument;
use App\Services\FiscalDocument\AcquisitionCostService;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Illuminate\Validation\ValidationException;

class AcquisitionCostsSchema
{
    public static function make(FiscalDocument $document, bool $hasReceipts): Section
    {
        $document->loadMissing('items.product');
        $labels = $document->items->mapWithKeys(function ($item) use ($document): array {
            $product = $item->product?->company_id === $document->company_id ? $item->product : null;
            $code = filled($item->product_code) ? $item->product_code : $product?->product_code;
            $description = filled($item->description) ? $item->description : $product?->name;

            return [$item->id => collect(['Item '.($item->item_number ?? $item->id), $code, $description])
                ->filter(fn ($part): bool => filled($part))->implode(' — ')];
        });

        $costPreviewComponents = $hasReceipts
            ? ['acquisition_cost_preview', '../receipt_reconciliation']
            : ['acquisition_cost_preview'];

        return Section::make('Custo de aquisição para o estoque')
            ->collapsed()
            ->description('Informe apenas valores adicionais. O cálculo já inclui frete, seguro, despesas e descontos dos itens. Os ajustes não alteram o valor da nota nem geram contas a pagar. Lance cobranças separadas no financeiro.')
            ->schema([
                Hidden::make('cost_fields_loaded')->default(false)->dehydrated(false)
                    ->partiallyRenderComponentsAfterStateUpdated(['cost_fields']),
                Group::make()->key('cost_fields')->view('filament.financial.acquisition-cost-fields')
                    ->columns(['md' => 2, 'xl' => 5])
                    ->schema([
                        self::amount('acquisition_costs.freight', 'Frete adicional')->partiallyRenderComponentsAfterStateUpdated($costPreviewComponents),
                        self::amount('acquisition_costs.insurance', 'Seguro adicional')->partiallyRenderComponentsAfterStateUpdated($costPreviewComponents),
                        self::amount('acquisition_costs.expenses', 'Despesas adicionais')->partiallyRenderComponentsAfterStateUpdated($costPreviewComponents),
                        Select::make('acquisition_costs.allocation')->label('Rateio dos valores adicionais')
                            ->options(['value' => 'Proporcional ao valor líquido dos itens', 'weight' => 'Proporcional ao peso bruto', 'manual' => 'Manual por item'])
                            ->default('value')->required()->native(false)->live()->columnSpan(['xl' => 2])
                            ->partiallyRenderComponentsAfterStateUpdated($costPreviewComponents),
                        Repeater::make('acquisition_costs.items')->label('Complementos tributários e rateio por item')
                            ->default($document->items->map(fn ($item): array => ['id' => $item->id, 'extra' => 0, 'tax_addition' => 0, 'tax_credit' => 0])->all())
                            ->addable(false)->deletable(false)->reorderable(false)
                            ->columns(['md' => 3])->columnSpanFull()->live(onBlur: true)
                            ->partiallyRenderComponentsAfterStateUpdated($costPreviewComponents)
                            ->itemLabel(fn (array $state): string => $labels->get($state['id'] ?? null, 'Item não identificado'))
                            ->collapsible()
                            ->helperText('Adicione apenas tributos não recuperáveis fora do preço, como IPI ou ST, e deduza somente créditos aproveitáveis conforme o regime e a operação.')
                            ->schema([
                                Hidden::make('id')->required(),
                                self::amount('extra', 'Rateio manual adicional'),
                                self::amount('tax_addition', 'Tributos a adicionar ao custo'),
                                self::amount('tax_credit', 'Créditos a deduzir'),
                            ]),
                        View::make('filament.financial.acquisition-cost-preview')->key('acquisition_cost_preview')->columnSpanFull()
                            ->viewData(function (Get $get) use ($document, $labels): array {
                                try {
                                    $rows = app(AcquisitionCostService::class)->preview($document, $get('acquisition_costs') ?? ['allocation' => 'value']);

                                    return ['rows' => $rows, 'labels' => $labels];
                                } catch (ValidationException $exception) {
                                    return ['messages' => collect($exception->errors())->flatten()->unique()];
                                }
                            }),
                    ]),
            ]);
    }

    private static function amount(string $name, string $label): TextInput
    {
        return TextInput::make($name)->label($label)->prefix('R$')->numeric()->minValue(0)->step(0.01)->default(0)->live(onBlur: true);
    }
}
