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
        return Section::make('Custo de aquisição para o estoque')->columns(3)
            ->description('Frete, seguro, despesas e descontos já presentes nos itens são considerados automaticamente. Informe abaixo somente valores adicionais. Estes valores não alteram a nota nem geram uma segunda conta a pagar; cobranças separadas devem ser lançadas no financeiro.')
            ->schema([
                self::amount('acquisition_costs.freight', 'Frete adicional (R$)'),
                self::amount('acquisition_costs.insurance', 'Seguro adicional (R$)'),
                self::amount('acquisition_costs.expenses', 'Despesas adicionais (R$)'),
                Select::make('acquisition_costs.allocation')->label('Rateio dos valores adicionais')
                    ->options(['value' => 'Proporcional ao valor líquido dos itens', 'weight' => 'Proporcional ao peso bruto', 'manual' => 'Manual por item'])
                    ->default('value')->required()->native(false)->live()->columnSpanFull(),
                Repeater::make('acquisition_costs.items')->label('Complementos tributários e rateio por item')
                    ->default($document->items->map(fn ($item): array => ['id' => $item->id, 'name' => $item->description, 'extra' => 0, 'tax_addition' => 0, 'tax_credit' => 0])->all())
                    ->addable(false)->deletable(false)->reorderable(false)->columns(3)->columnSpanFull()->live(onBlur: true)
                    ->schema([
                        Hidden::make('id')->required(),
                        TextInput::make('name')->label('Produto')->disabled()->dehydrated(false)->columnSpanFull(),
                        self::amount('extra', 'Rateio manual adicional (R$)'),
                        self::amount('tax_addition', 'Tributos a adicionar ao custo (R$)')
                            ->helperText('Somente valores não recuperáveis ainda não incluídos no preço, como IPI/ST quando aplicáveis.'),
                        self::amount('tax_credit', 'Créditos aproveitáveis a deduzir (R$)')
                            ->helperText('Informe os créditos efetivamente aproveitáveis conforme o regime e a operação.'),
                    ]),
                TextEntry::make('acquisition_cost_preview')->label('Prévia da composição')->columnSpanFull()
                    ->state(function (Get $get) use ($document): string {
                        try {
                            $rows = app(AcquisitionCostService::class)->preview($document, $get('acquisition_costs') ?? ['allocation' => 'value']);

                            return collect($rows)->map(fn (array $row): string => $row['name'].': custo total R$ '.number_format($row['total'], 2, ',', '.')
                                .' (adicional rateado R$ '.number_format($row['extra'], 2, ',', '.').')'
                                .($row['base_unit_cost'] !== null ? ' | Custo/'.$row['base_unit'].': R$ '.number_format($row['base_unit_cost'], 4, ',', '.') : '')
                                .($row['average_cost_after'] !== null ? ' | Média prevista neste item: R$ '.number_format($row['average_cost_after'], 4, ',', '.') : ''))->implode(' || ');
                        } catch (ValidationException $exception) {
                            return collect($exception->errors())->flatten()->implode(' ');
                        }
                    }),
            ]);
    }

    private static function amount(string $name, string $label): TextInput
    {
        return TextInput::make($name)->label($label)->numeric()->minValue(0)->step(0.01)->default(0)->live(onBlur: true);
    }
}
