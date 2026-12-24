<?php

namespace App\Filament\Clusters\Financial\Resources\FiscalDocuments\Schemas;

use App\Models\FiscalDocument;
use App\Services\FiscalDocument\AcquisitionCostService;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Validation\ValidationException;

class AcquisitionCostsSchema
{
    public static function make(FiscalDocument $document): Section
    {
        return Section::make('Custo de aquisição para o estoque')
            ->columns(['md' => 2, 'xl' => 5])
            ->description('Informe apenas valores adicionais. O cálculo já inclui frete, seguro, despesas e descontos dos itens. Os ajustes não alteram o valor da nota nem geram contas a pagar. Lance cobranças separadas no financeiro.')
            ->schema([
                self::amount('acquisition_costs.freight', 'Frete adicional'),
                self::amount('acquisition_costs.insurance', 'Seguro adicional'),
                self::amount('acquisition_costs.expenses', 'Despesas adicionais'),
                Select::make('acquisition_costs.allocation')->label('Rateio dos valores adicionais')
                    ->options(['value' => 'Proporcional ao valor líquido dos itens', 'weight' => 'Proporcional ao peso bruto', 'manual' => 'Manual por item'])
                    ->default('value')->required()->native(false)->live()->columnSpan(['xl' => 2]),
                Repeater::make('acquisition_costs.items')->label('Complementos tributários e rateio por item')
                    ->default($document->items->map(fn ($item): array => ['id' => $item->id, 'name' => $item->description, 'extra' => 0, 'tax_addition' => 0, 'tax_credit' => 0])->all())
                    ->addable(false)->deletable(false)->reorderable(false)
                    ->columns(['md' => 3])->columnSpanFull()->live(onBlur: true)
                    ->itemLabel(fn (array $state): string => $state['name'] ?? 'Produto')
                    ->collapsible()
                    ->helperText('Adicione apenas tributos não recuperáveis fora do preço, como IPI ou ST, e deduza somente créditos aproveitáveis conforme o regime e a operação.')
                    ->schema([
                        Hidden::make('id')->required(),
                        Hidden::make('name')->dehydrated(false),
                        self::amount('extra', 'Rateio manual adicional'),
                        self::amount('tax_addition', 'Tributos a adicionar ao custo'),
                        self::amount('tax_credit', 'Créditos a deduzir'),
                    ]),
                TextEntry::make('acquisition_cost_preview')->label('Prévia da composição')->columnSpanFull()
                    ->listWithLineBreaks()
                    ->state(function (Get $get) use ($document): array {
                        try {
                            $rows = app(AcquisitionCostService::class)->preview($document, $get('acquisition_costs') ?? ['allocation' => 'value']);

                            return collect($rows)->map(fn (array $row): string => $row['name'].': custo total R$ '.number_format($row['total'], 2, ',', '.')
                                .' (adicional rateado R$ '.number_format($row['extra'], 2, ',', '.').')'
                                .($row['base_unit_cost'] !== null ? ' | Custo/'.$row['base_unit'].': R$ '.number_format($row['base_unit_cost'], 4, ',', '.') : '')
                                .($row['average_cost_after'] !== null ? ' | Média prevista neste item: R$ '.number_format($row['average_cost_after'], 4, ',', '.') : ''))->values()->all();
                        } catch (ValidationException $exception) {
                            return collect($exception->errors())->flatten()->all();
                        }
                    }),
            ]);
    }

    private static function amount(string $name, string $label): TextInput
    {
        return TextInput::make($name)->label($label)->prefix('R$')->numeric()->minValue(0)->step(0.01)->default(0)->live(onBlur: true);
    }
}
