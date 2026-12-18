<?php

namespace App\Filament\Schemas;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

class ProductPricingSettings
{
    public static function make(string $path): Section
    {
        return Section::make('Impostos e despesas estimados de venda')
            ->description('Configuração gerencial de preço total ao cliente. Tributos usam a mesma base antes dos impostos por fora; base (%) permite redução. Taxas e comissões incidem sobre o total após descontos. Não altera a emissão fiscal.')
            ->schema([
                Repeater::make($path.'.taxes')->label('Alíquotas configuráveis')->default([])->reorderable(false)->live(onBlur: true)
                    ->schema([
                        TextInput::make('name')->label('Tributo')->placeholder('CBS, IBS, ICMS…')->required()->maxLength(80),
                        TextInput::make('rate')->label('Alíquota (%)')->numeric()->minValue(0)->maxValue(100)->required()->default(0),
                        TextInput::make('base_percent')->label('Base de cálculo (%)')->numeric()->minValue(0)->maxValue(100)->required()->default(100),
                        Select::make('calculation')->label('Cálculo')->options(['included' => 'Incluído na base (por dentro)', 'added' => 'Acrescido à base (por fora)'])->required()->default('included')->native(false),
                        DatePicker::make('starts_on')->label('Vigente a partir de')->displayFormat('d/m/Y'),
                        DatePicker::make('ends_on')->label('Vigente até')->displayFormat('d/m/Y'),
                    ])->columns(3)->columnSpanFull()->addActionLabel('Adicionar tributo'),
                TextInput::make($path.'.fee_percent')->label('Taxas de venda (%)')->numeric()->minValue(0)->maxValue(100)->default(0)->live(onBlur: true),
                TextInput::make($path.'.commission_percent')->label('Comissão padrão (%)')->numeric()->minValue(0)->maxValue(100)->default(0)->live(onBlur: true)
                    ->helperText('Uma comissão positiva informada no item da venda substitui este percentual.'),
                TextInput::make($path.'.other_percent')->label('Outras despesas variáveis (%)')->numeric()->minValue(0)->maxValue(100)->default(0)->live(onBlur: true),
            ])->columns(3)->columnSpanFull();
    }
}
