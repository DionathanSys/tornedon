<?php

namespace App\Services\Fiscal;

use App\Enum\Tax\IbsCbsRegime;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/** Only provider keys verified in the IntegraNotas NF-e v1 create schema. */
final class NfeRtcTaxAdapter
{
    public function group(array $memory): array
    {
        $parameters = $memory['parameters'] ?? [];
        $entry = app(IbsCbsCatalog::class)->entries()[$parameters['classification'] ?? ''] ?? null;
        if (! $entry || ! $entry['nfe'] || $entry['cst'] !== ($parameters['cst'] ?? null)
            || ($memory['issued_at'] ?? '') < $entry['from'] || ($memory['issued_at'] ?? '') > $entry['until']) {
            $this->fail('CST/cClassTrib indisponíveis para NF-e na data da memória de cálculo.');
        }
        $group = ['situacao_tributaria' => $parameters['cst'], 'classificacao_tributaria' => $parameters['classification']];
        if (($parameters['donation_indicator'] ?? null) !== null) {
            $group['indicador_doacao'] = $parameters['donation_indicator'];
        }
        if (($memory['status'] ?? null) === 'not_applicable') {
            if (! in_array($entry['cst'], ['400', '410'], true)) {
                $this->fail('Inaplicabilidade não comprovada para a classificação.');
            }

            return $group;
        }
        if (($memory['status'] ?? null) !== 'calculated' || $parameters['classification'] !== '000001') {
            $this->fail('Tratamento IBS/CBS não suportado pelo adaptador de NF-e.');
        }
        $regime = IbsCbsRegime::tryFrom($memory['regime'] ?? '');
        if ($regime === IbsCbsRegime::SIMPLES_DAS) {
            $ibs = $this->tax($memory, 'ibs');
            $cbs = $this->tax($memory, 'cbs');
            $group['simples_nacional'] = ['aliquota_ibs' => $ibs['rate'], 'valor_ibs' => $ibs['amount'],
                'aliquota_cbs' => $cbs['rate'], 'valor_cbs' => $cbs['amount']];
        } elseif ($regime === IbsCbsRegime::REGULAR) {
            $state = $this->tax($memory, 'ibs_state');
            $city = $this->tax($memory, 'ibs_city');
            $cbs = $this->tax($memory, 'cbs');
            if ($state['base'] !== $city['base'] || $state['base'] !== $cbs['base']) {
                $this->fail('O grupo regular do contrato exige uma base comum de IBS/CBS; não combinar bases distintas nesse grupo.');
            }
            $group['grupo_ibs_cbs'] = ['valor_base_calculo' => $state['base'],
                'valor_total_ibs' => bcadd($state['amount'], $city['amount'], 2),
                'ibs_estadual' => ['aliquota' => $state['rate'], 'valor' => $state['amount']],
                'ibs_municipal' => ['aliquota' => $city['rate'], 'valor' => $city['amount']],
                'cbs' => ['aliquota' => $cbs['rate'], 'valor' => $cbs['amount']]];
        } else {
            $this->fail('Regime misto IBS regular/CBS no DAS depende de contrato verificado: o grupo regular exige CBS e o grupo SN exige IBS. Não preencher tributo inaplicável com zero.');
        }

        return $group;
    }

    public function taxData(array $memory): array
    {
        if (! is_array($memory['transition'] ?? null)) {
            $this->fail('Confirme a política de PIS/Cofins/IPI e recalcule o rascunho; a memória interna ainda não contém a transição para emissão.');
        }
        $data = $memory['transition']['tax_data'];
        $data['imposto']['ibs_cbs'] = $this->group($memory);

        return $data;
    }

    public function validateGroup(array $group): void
    {
        $entry = app(IbsCbsCatalog::class)->entries()[$group['classificacao_tributaria'] ?? ''] ?? null;
        if (! $entry || ! $entry['nfe'] || ($group['situacao_tributaria'] ?? null) !== $entry['cst']) {
            $this->fail('Confira a combinação CST/cClassTrib do grupo IBS/CBS.');
        }
        if (in_array($entry['cst'], ['400', '410'], true)) {
            if (array_diff(array_keys($group), ['situacao_tributaria', 'classificacao_tributaria', 'indicador_doacao'])) {
                $this->fail('Classificação sem cálculo não pode receber grupo tributado de IBS/CBS.');
            }

            return;
        }
        if ($group['classificacao_tributaria'] !== '000001') {
            $this->fail('Grupo especial IBS/CBS sem validação de emissão implementada.');
        }
        $sn = $group['simples_nacional'] ?? null;
        $regular = $group['grupo_ibs_cbs'] ?? null;
        if (array_diff(array_keys($group), ['situacao_tributaria', 'classificacao_tributaria', 'indicador_doacao', 'simples_nacional', 'grupo_ibs_cbs'])) {
            $this->fail('Grupo especial adicional sem suporte de emissão RTC.');
        }
        if (is_array($sn) === is_array($regular)) {
            $this->fail('Informe exatamente o grupo SN ou regular compatível com o tratamento, sem misturar grupos.');
        }
        $required = is_array($sn) ? ['aliquota_ibs', 'valor_ibs', 'aliquota_cbs', 'valor_cbs']
            : ['valor_base_calculo', 'valor_total_ibs', 'ibs_estadual.aliquota', 'ibs_estadual.valor', 'ibs_municipal.aliquota', 'ibs_municipal.valor', 'cbs.aliquota', 'cbs.valor'];
        foreach ($required as $field) {
            $value = data_get($sn ?? $regular, $field);
            $rate = str_contains($field, 'aliquota');
            if ($value === null || ! preg_match($rate ? '/^[0-9]{1,3}(\.[0-9]{1,4})?$/D' : '/^[0-9]{1,13}(\.[0-9]{1,2})?$/D', (string) $value)
                || ($rate && bccomp((string) $value, '100', 4) > 0)) {
                $this->fail('IBS/CBS incompleto ou decimal inválido: '.$field.'. Ausência não equivale a zero.');
            }
        }
        if (array_diff(array_keys(Arr::dot($sn ?? $regular)), $required)) {
            $this->fail('Redução/diferimento ou grupo adicional exige tratamento verificado antes de emitir.');
        }
    }

    private function tax(array $memory, string $name): array
    {
        $tax = $memory['taxes'][$name] ?? [];
        if (($tax['status'] ?? null) !== 'calculated' || ! isset($tax['base'], $tax['rate'], $tax['amount'])
            || ! preg_match('/^[0-9]{1,13}\.[0-9]{2}$/D', $tax['base']) || ! preg_match('/^[0-9]{1,3}\.[0-9]{4}$/D', $tax['rate'])
            || ! preg_match('/^[0-9]{1,13}\.[0-9]{2}$/D', $tax['amount']) || bccomp($tax['rate'], '100', 4) > 0) {
            $this->fail('Memória incompleta para '.$name.'. Não converter ausência em zero.');
        }
        // Return amounts were prorated from the original rounded amounts, not recalculated at today's rates.
        if (($memory['parameters']['source'] ?? '') !== 'original' && FiscalDecimal::percent($tax['base'], $tax['rate']) !== $tax['amount']) {
            $this->fail('Valor de '.$name.' diverge da base/alíquota da memória fiscal.');
        }

        return $tax;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['ibs_cbs' => $message]);
    }
}
