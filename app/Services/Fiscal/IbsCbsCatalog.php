<?php

namespace App\Services\Fiscal;

use App\Enum\FiscalDocument\OperationNature;
use App\Enum\Tax\IbsCbsSource;
use App\Enum\Tax\TaxRegime;
use App\Models\FiscalRule;
use Illuminate\Validation\ValidationException;

final class IbsCbsCatalog
{
    private static ?array $entries = null;

    public function entries(): array
    {
        return self::$entries ??= json_decode(file_get_contents(resource_path('ibs-cbs-catalog.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function options(?string $cst, string $day, string $model = 'nfe'): array
    {
        $options = [];
        foreach ($this->entries() as $code => $row) {
            if ($row['cst'] === $cst && ($row[$model] ?? false) && $row['from'] <= $day && $day <= $row['until']) {
                $options[$code] = $code.' — '.$row['name'];
            }
        }

        return $options;
    }

    public function sources(?string $code, ?string $nature, ?string $regime, string $model = 'nfe'): array
    {
        $row = $this->entries()[$code] ?? null;
        if (! $row || ! ($row[$model] ?? false) || $regime === TaxRegime::MEI->value) {
            return [];
        }
        $simples = $regime === TaxRegime::SIMPLES_NACIONAL->value;
        if ($simples && $row['tpRBSN'] === 9) {
            return [];
        }
        if ($model === 'nfe' && $nature === OperationNature::DEVOLUCAO_COMPRA->value) {
            $sources = [IbsCbsSource::ORIGINAL];
        } elseif (in_array($row['cst'], ['400', '410'], true)) {
            $sources = [IbsCbsSource::NONE];
        } elseif (in_array('IndExigeTrib', $row['flags'], true)) {
            $sources = [IbsCbsSource::REGULAR, IbsCbsSource::SPECIFIC];
            if ($simples) {
                array_unshift($sources, IbsCbsSource::CATEGORY);
            }
        } else {
            // Monofasia, transferências e ajustes não são isenções.
            return [];
        }

        return collect($sources)->mapWithKeys(fn ($source) => [$source->value => $source->label()])->all();
    }

    public function validate(FiscalRule $rule, ?string $day = null): array
    {
        $code = $rule->classificacao_tributaria_ibs_cbs;
        $model = $rule->document_type ?? 'nfe';
        $row = $this->entries()[$code] ?? null;
        $from = $day ?? $rule->valid_from?->toDateString();
        $until = $day ?? $rule->valid_until?->toDateString() ?? '9999-12-31';
        if (! $from || $from < '2027-01-01' || $until < $from) {
            throw ValidationException::withMessages(['data.valid_from' => 'Informe uma vigência válida a partir de 01/01/2027.']);
        }
        if (! $row || ! ($row[$model] ?? false) || $row['cst'] !== $rule->cst_ibs_cbs || $from < $row['from'] || $until > $row['until']) {
            throw ValidationException::withMessages(['data.classificacao_tributaria_ibs_cbs' => 'Confira CST, classificação para '.$model.' e vigência da regra.']);
        }
        if (! isset($this->sources($code, $rule->operation_nature?->value, $rule->tax_regime->value, $model)[$rule->ibs_cbs_source])) {
            throw ValidationException::withMessages(['data.ibs_cbs_source' => 'Origem incompatível com a classificação ou operação.']);
        }
        foreach (['aliquota_ibs_estadual', 'aliquota_ibs_municipal', 'aliquota_cbs'] as $field) {
            $value = $rule->getAttributes()[$field] ?? null;
            if ($rule->ibs_cbs_source === IbsCbsSource::SPECIFIC->value) {
                if (! is_numeric($value) || $value < 0 || $value > 100 || ! preg_match('/^\d+(\.\d{1,4})?$/D', (string) $value)) {
                    throw ValidationException::withMessages(['data.'.$field => 'Informe de 0 a 100 com até quatro casas decimais.']);
                }
            } elseif ($value !== null) {
                throw ValidationException::withMessages(['data.ibs_cbs_source' => 'Remova os percentuais fixos ao usar outra origem.']);
            }
        }

        return $row;
    }
}
