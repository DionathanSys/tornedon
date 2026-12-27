<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocumentItem;
use Illuminate\Validation\ValidationException;

/** Explicit, narrow transition support. Never calls the legacy strategy's PIS/Cofins defaults. */
final class NfeTransitionTaxes
{
    public function resolve(FiscalDocumentItem $item, FiscalResolutionData $data, array $parameters): ?array
    {
        $policy = $parameters['base_policy'] ?? [];
        if (! isset($policy['contributions'])) {
            return null; // Internal phase-05 calculations remain available; emission reports the missing policy.
        }
        if ($policy['contributions'] !== 'omit_2027') {
            $this->fail('Confirme a inaplicabilidade de PIS/Cofins para esta operação de 2027 com o contador.');
        }
        $input = $item->tax_data ?? [];
        if (array_diff(array_keys($input), ['imposto', 'informacoes_adicionais'])) {
            $this->fail('Há grupos fiscais adicionais no item sem adaptação de totalização verificada. Revise-os antes de emitir RTC.');
        }
        foreach (['pis', 'cofins'] as $tax) {
            if (isset($input['imposto'][$tax])) {
                $this->fail('Remova ou revise o grupo '.$tax.' informado no item: ele conflita com a política de transição de 2027.');
            }
        }
        $rule = $data->rules->firstWhere('id', $parameters['rule_id']);
        $productTax = $data->products->get($item->product_id)?->tax;
        $profile = $data->profile;
        $sn = $data->period->tax_regime->usaCsosn();
        $manual = $input['imposto']['icms'] ?? null;
        $productIcms = $productTax?->icms ?? [];
        $status = $manual['situacao_tributaria'] ?? ($sn ? ($productIcms['csosn'] ?? $productIcms['situacao_tributaria'] ?? $rule->csosn ?? $profile->icms_csosn_default)
            : ($productIcms['situacao_tributaria'] ?? $rule->cst_icms ?? $profile->icms_cst_default));
        if (! is_string($status) || ! preg_match($sn ? '/^[0-9]{3}$/D' : '/^[0-9]{2}$/D', $status)) {
            $this->fail('Informe '.($sn ? 'CSOSN' : 'CST ICMS').' manual compatível com o regime vigente.');
        }
        $icms = ['situacao_tributaria' => $status];
        $baseMemory = null;
        if (in_array($status, $sn ? ['102', '103', '300', '400'] : ['40', '41', '50'], true)) {
            if (bccomp((string) ($productIcms['aliquota'] ?? '0'), '0', 4) > 0 || bccomp((string) ($rule->aliquota_icms ?? '0'), '0', 4) > 0) {
                $this->fail('A regra/cadastro informa alíquota própria de ICMS para situação sem destaque. Revise o enquadramento, sem reclassificação automática.');
            }
            if (is_array($manual) && array_diff(array_keys($manual), ['situacao_tributaria'])) {
                $this->fail('ICMS sem destaque próprio contém valores/grupos incompatíveis. Não haverá reclassificação automática para CSOSN 900.');
            }
        } elseif (! $sn && $status === '00') {
            if (is_array($manual)) {
                $this->validateTaxableIcms($manual);
                $icms = $manual;
                $icms['valor_base_calculo'] = FiscalDecimal::money((string) $icms['valor_base_calculo']);
                $icms['valor'] = FiscalDecimal::money((string) $icms['valor']);
                $icms['aliquota'] = bcadd((string) $icms['aliquota'], '0', 4);
            } else {
                if (bccomp((string) ($productIcms['reducao_base'] ?? '0'), '0', 4) > 0
                    || bccomp((string) ($profile->icms_reducao_base ?? '0'), '0', 4) > 0
                    || bccomp((string) ($profile->icms_st_aliquota ?? '0'), '0', 4) > 0) {
                    $this->fail('Redução/ST de ICMS exige tratamento próprio verificado; não aplicar ao ICMS integral.');
                }
                $rate = $productIcms['aliquota'] ?? $rule->aliquota_icms ?? $profile->getRawOriginal('icms_aliquota_interna');
                $modality = $productIcms['modalidade_base_calculo'] ?? $profile->icms_modalidade_base_calculo;
                if ($rate === null || ! in_array((string) $modality, ['0', '1', '2', '3'], true)) {
                    $this->fail('Informe alíquota e modalidade da base do ICMS, sem presumir percentual ausente.');
                }
                $baseMemory = app(FiscalBaseDeterminer::class)->determine($item, $policy, ['icms']);
                $base = $baseMemory['bases']['icms']['amount'];
                $icms += ['modalidade_base_calculo' => (string) $modality, 'valor_base_calculo' => $base,
                    'aliquota' => bcadd((string) $rate, '0', 4), 'valor' => FiscalDecimal::percent($base, (string) $rate)];
            }
        } else {
            $this->fail('ICMS '.$status.' exige crédito, ST ou outro tratamento ainda não verificado para emissão RTC.');
        }
        $taxData = $input;
        $taxData['imposto'] = ['icms' => $icms];
        if (($policy['ipi'] ?? null) === 'provided') {
            $ipi = $input['imposto']['ipi'] ?? null;
            if (! is_array($ipi) || ! in_array($ipi['situacao_tributaria'] ?? null, ['51', '52', '53', '54', '55'], true)
                || ! preg_match('/^[0-9]{3}$/D', (string) ($ipi['codigo_enquadramento_legal'] ?? ''))
                || array_diff(array_keys($ipi), ['situacao_tributaria', 'codigo_enquadramento_legal'])) {
                $this->fail('Informe IPI sem destaque com CST/cEnq válidos; IPI tributado exige adequação própria de bases e totalização.');
            }
            $taxData['imposto']['ipi'] = $ipi;
        } elseif (($policy['ipi'] ?? null) !== 'not_applicable' || isset($input['imposto']['ipi'])) {
            $this->fail('Confirme a inaplicabilidade de IPI ou informe seu grupo manual sem destaque.');
        }
        if (array_diff(array_keys($input['imposto'] ?? []), ['icms', 'ipi', 'ibs_cbs'])) {
            $this->fail('Há outros grupos tributários no item que exigem conferência antes de adaptar a NF-e RTC.');
        }

        return ['input_tax_data' => $input, 'tax_data' => $taxData, 'icms_base' => $baseMemory,
            'source' => $manual !== null ? 'item_tax_data' : 'manual_configuration',
            'configuration' => ['product_tax_id' => $productTax?->id, 'rule_id' => $rule->id,
                'icms' => $productIcms, 'csosn' => $rule->csosn, 'cst_icms' => $rule->cst_icms,
                'aliquota_icms' => $rule->aliquota_icms, 'profile' => $profile->only(['icms_csosn_default', 'icms_cst_default',
                    'icms_aliquota_interna', 'icms_modalidade_base_calculo', 'icms_reducao_base', 'icms_st_aliquota'])]];
    }

    public function fromOriginal(FiscalDocumentItem $item): ?array
    {
        $origin = $item->originItems->first();
        $transition = data_get($origin?->fiscal_snapshot, 'metadata.rtc.transition');
        if (! is_array($transition)) {
            return null;
        }
        $result = $transition;
        $result['source'] = 'original';
        $result['input_tax_data'] = $item->tax_data ?? [];
        foreach ($result['tax_data']['imposto'] as &$tax) {
            foreach (['valor_base_calculo', 'valor'] as $field) {
                if (isset($tax[$field])) {
                    $tax[$field] = FiscalDecimal::proportion((string) $tax[$field], (string) $item->quantity, (string) $origin->quantity);
                }
            }
        }
        unset($tax);

        return $result;
    }

    private function validateTaxableIcms(array $icms): void
    {
        if (array_diff(array_keys($icms), ['situacao_tributaria', 'modalidade_base_calculo', 'valor_base_calculo', 'aliquota', 'valor'])
            || ! in_array($icms['modalidade_base_calculo'] ?? null, ['0', '1', '2', '3'], true)) {
            $this->fail('ICMS integral informado contém modalidade/grupos não suportados.');
        }
        foreach (['valor_base_calculo', 'aliquota', 'valor'] as $field) {
            $pattern = $field === 'aliquota' ? '/^[0-9]{1,3}(\.[0-9]{1,4})?$/D' : '/^[0-9]{1,13}(\.[0-9]{1,2})?$/D';
            if (! isset($icms[$field]) || ! preg_match($pattern, (string) $icms[$field])) {
                $this->fail('ICMS integral informado está incompleto: '.$field.'.');
            }
        }
        if (FiscalDecimal::percent((string) $icms['valor_base_calculo'], (string) $icms['aliquota']) !== FiscalDecimal::money((string) $icms['valor'])) {
            $this->fail('O valor manual do ICMS diverge da sua base e alíquota.');
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['transition' => $message]);
    }
}
