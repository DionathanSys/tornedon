<?php

namespace App\Filament\Schemas;

use App\Enum\Tax\FiscalActivity;
use App\Models\FiscalRevenueCategory;
use App\Services\Fiscal\IbsCbsCatalog;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

final class FiscalRevenueFields
{
    public static function categorySelect(string $type, string $field = 'fiscal_revenue_category_id', ?FiscalActivity $activity = null): Select
    {
        return Select::make($field)->label($activity?->label() ?? 'Enquadramento específico')
            ->searchable()->native(false)->nullable()->placeholder('Utilizar padrão da empresa')
            ->options(fn () => FiscalRevenueCategory::where('company_id', Filament::getTenant()->id)
                ->where('is_active', true)->where('item_type', $type)
                ->when($activity, fn ($query) => $query->where(fn ($q) => $q->whereNull('activity_scope')->orWhere('activity_scope', $activity->value)))
                ->orderBy('name')->get()->mapWithKeys(fn ($row) => [$row->id => $row->code.' — '.$row->name])->all());
    }

    public static function section(string $type): Section
    {
        $model = $type === 'product' ? 'nfe' : 'nfse';
        $fields = [self::categorySelect($type)->columnSpanFull()];
        if ($type === 'product') {
            $fields[] = Select::make('fiscal_activity')->label('Atividade fiscal do produto')->nullable()
                ->options(FiscalActivity::options('product'))->placeholder('Automática conforme origem')
                ->helperText('Sem seleção: usa a OP de origem, o indicador de fabricação ou revenda. Divergências exigem revisão.')->columnSpanFull();
        }
        $fields[] = Select::make('ibs_cbs_classification_code')->label('cClassTrib específico (opcional)')->searchable()->nullable()
            ->placeholder('Determinar pela regra fiscal')
            ->options(function () use ($model) {
                $options = [];
                foreach (app(IbsCbsCatalog::class)->entries() as $code => $entry) {
                    if ($entry[$model] && $entry['until'] >= today()->toDateString()) {
                        $options[$code] = $code.' — '.$entry['name'].' (CST '.$entry['cst'].')';
                    }
                }

                return $options;
            })->columnSpanFull();
        if ($type === 'service') {
            $fields[] = Select::make('iss_withheld')->label('ISS retido neste serviço')->nullable()
                ->options(['1' => 'Sim', '0' => 'Não'])->placeholder('Herdar do Perfil Fiscal')
                ->formatStateUsing(fn ($state) => $state === null ? null : ($state ? '1' : '0'))
                ->dehydrateStateUsing(fn ($state) => filled($state) ? (bool) (int) $state : null);
            $fields[] = Select::make('ibs_cbs_personal_use')->label('Uso ou consumo pessoal (IBS/CBS)')->nullable()
                ->options(['1' => 'Sim', '0' => 'Não'])->placeholder('Não informado')
                ->helperText('Informe com o contador. Consumidor final não determina automaticamente uso pessoal.')
                ->formatStateUsing(fn ($state) => $state === null ? null : ($state ? '1' : '0'))
                ->dehydrateStateUsing(fn ($state) => filled($state) ? (bool) (int) $state : null);
            $fields[] = TextInput::make('ibs_cbs_operation_code')->label('Indicador de operação (cIndOp)')
                ->nullable()->maxLength(6)->rule('regex:/^[0-9]{6}$/D')
                ->helperText('Seis dígitos, conforme orientação fiscal.')->columnSpanFull();
        }

        return Section::make('Reforma tributária — enquadramento')
            ->description('Deixe em branco para herdar os padrões da empresa e da regra fiscal. Não há alíquotas neste cadastro.')
            ->schema($fields)->columnSpanFull();
    }
}
