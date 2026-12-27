<?php

namespace App\Services\Fiscal;

use App\Domain\DTO\Fiscal\FiscalContextDTO;
use App\Enum\Tax\IbsCbsRegime;
use App\Enum\Tax\TaxRegime;
use App\Models\FiscalDocumentItem;
use Illuminate\Validation\ValidationException;

/** Same category/rule/period resolvers as NF-e; no separate rate source or service-rule fallback. */
final class NfseRtcParameters
{
    public function resolve(FiscalDocumentItem $item, FiscalResolutionData $data): array
    {
        $document = $data->document;
        $service = $data->services->get($item->service_id);
        $profile = $data->profile;
        $period = $data->period;
        if (! $service || ! $service->is_active || ! $profile || ! $period || $period->fiscal_profile_id !== $profile->id) {
            $this->fail('Cadastro de serviço, perfil e regime IBS/CBS vigentes da mesma empresa são obrigatórios.');
        }
        $contextDocument = clone $document;
        $contextDocument->issued_at = $document->service_provided_at ?? $document->issued_at;
        $item->setRelation('service', $service);
        $assignment = app(FiscalRevenueCategoryResolver::class)->resolve($document->company, $service, null, $contextDocument->issued_at, $data);
        $context = FiscalContextDTO::fromNfseItem($contextDocument, $item, $data->recipientAddress);
        $parameters = app(FiscalRuleResolver::class)->rtcParameters($context, $profile, $assignment['category']->id, null, $data);
        $policy = $parameters['base_policy'] ?? [];
        if (! trim((string) ($policy['basis'] ?? '')) || ($policy['nfse']['adjustments'] ?? null) !== 'none'
            || ($policy['nfse']['bases'] ?? null) !== 'nt009_2027' || ($policy['contributions'] ?? null) !== 'omit_2027'
            || ! in_array($policy['nfse']['travel'] ?? null, ['none', 'service'], true)) {
            $this->fail('Confirme fundamento, bases NT 009, ausência de ajustes, transição PIS/Cofins e tratamento de deslocamento na regra NFS-e.');
        }
        $code = $service->ibs_cbs_operation_code ?? $parameters['operation_code'];
        $personal = $service->ibs_cbs_personal_use ?? $parameters['personal_use'];
        if (! preg_match('/^[0-9]{6}$/D', (string) $code) || $personal === null) {
            $this->fail('Informe cIndOp e uso/consumo pessoal no serviço ou na regra NFS-e; consumidor final não substitui indFinal.');
        }
        $entry = $parameters['indicators'];
        $none = $parameters['source'] === 'none';
        if (! $none && $parameters['classification'] !== '000001') {
            $this->fail('Tratamento NFS-e especial sem parâmetros/cálculo verificados.');
        }
        if (! in_array($entry['tpRBSN'], [0, 1, 2], true)) {
            $this->fail('Segregação de receita externa/mista ou classificação incompatível exige tratamento próprio NFS-e.');
        }
        $category = $assignment['category'];
        $activity = $category->simples_activity_code;
        if ($period->tax_regime === TaxRegime::SIMPLES_NACIONAL) {
            if (! preg_match('/^(0?[7-9]|1[0-4]|90)$/D', (string) $activity)) {
                $this->fail('Informe cAtvSN do domínio NFS-e da NT 009: 7 a 14 ou 90, sem reinterpretar códigos antigos.');
            }
            $activity = str_pad($activity, 2, '0', STR_PAD_LEFT);
        } else {
            $activity = null;
        }
        $effective = $data->rates->first(fn ($rate) => $rate->fiscal_revenue_category_id === $category->id
            && $rate->valid_from->toDateString() <= $context->issuedAt->toDateString()
            && (! $rate->valid_until || $rate->valid_until->toDateString() >= $context->issuedAt->toDateString()));
        $serviceIss = $service->tax_rate;
        $categoryIss = $effective?->iss_rate;
        if ($serviceIss !== null && $categoryIss !== null && bccomp((string) $serviceIss, (string) $categoryIss, 4) !== 0) {
            $this->fail('Alíquota ISS do serviço diverge do percentual vigente do enquadramento; corrija a origem com o contador.');
        }
        $iss = $serviceIss ?? $categoryIss ?? $profile->getRawOriginal('iss_rate_default');
        if ($iss === null || $service->iss_exigibility?->value !== '1' || ($service->iss_withheld ?? $profile->iss_withheld_default) === null) {
            $this->fail('Informe ISS exigível, alíquota explícita e retenção. Outras exigibilidades exigem contrato próprio nesta entrega.');
        }
        // Validates the explicit percentage without treating missing values as zero.
        FiscalDecimal::percent('0.00', (string) $iss);
        $signature = ['rtc_regime' => $period->ibs_cbs_regime->value, 'activity_code' => $activity,
            'cst' => $parameters['cst'], 'classification' => $parameters['classification'], 'operation_code' => $code,
            'personal_use' => $personal, 'treatment' => $none ? 'not_applicable' : 'integral',
            'iss_rate' => bcadd((string) $iss, '0', 4), 'iss_exigibility' => '1',
            'iss_withheld' => $service->iss_withheld ?? $profile->iss_withheld_default,
            'nfse_policy' => ['nfse' => $policy['nfse'], 'contributions' => $policy['contributions']]];
        $required = $period->ibs_cbs_regime === IbsCbsRegime::SIMPLES_DAS ? ['ibs_rate', 'cbs_rate'] : ['ibs_state_rate', 'ibs_city_rate', 'cbs_rate'];
        foreach (['ibs_rate', 'ibs_state_rate', 'ibs_city_rate', 'cbs_rate'] as $field) {
            $rate = ! $none && in_array($field, $required, true) ? ($parameters['rates'][$field] ?? null) : null;
            if (! $none && in_array($field, $required, true) && $rate === null) {
                $this->fail('Informe percentual vigente '.$field.'. Ausência não equivale a zero.');
            }
            if ($rate !== null) {
                FiscalDecimal::percent('0.00', (string) $rate);
            }
            $signature[$field] = $rate !== null ? bcadd((string) $rate, '0', 4) : null;
        }
        $signature['category_iss_rate'] = $categoryIss;

        return ['parameters' => $parameters, 'signature' => $signature, 'category' => $category,
            'origin' => ['category_id' => $category->id, 'category_source' => $assignment['source'],
                'rate_id' => $parameters['rate_id'] ?? null, 'regime_period_id' => $period->id, 'rule_id' => $parameters['rule_id']],
            'context' => $context->toArray()];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['rtc' => $message]);
    }
}
