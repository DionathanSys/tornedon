<?php

namespace App\Services\Fiscal;

use App\Domain\DTO\Fiscal\FiscalContextDTO;
use App\Enum\Tax\IbsCbsRegime;
use App\Enum\Tax\IbsCbsSource;
use App\Models\FiscalDocumentItem;
use App\Models\FiscalProfile;
use App\Models\FiscalRegimePeriod;
use App\Models\FiscalRule;
use App\Services\Fiscal\Actions\ResolveCfopAction;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class FiscalRuleResolver
{
    public function __construct(
        private readonly ResolveCfopAction $resolveCfopAction
    ) {}

    /**
     * Resolve a regra fiscal mais adequada para o contexto atual.
     */
    public function resolve(FiscalContextDTO $context, FiscalProfile $profile): ?FiscalRule
    {
        return $this->select($context, $profile);
    }

    public function resolveRtc(FiscalContextDTO $context, FiscalProfile $profile, ?FiscalResolutionData $data = null): ?FiscalRule
    {
        if (! in_array($context->documentType, ['nfe', 'nfse'], true) || (int) $profile->company_id !== $context->companyId) {
            return null;
        }
        $period = $data ? $data->period : app(FiscalRegimeResolver::class)->resolve($profile->company, $context->issuedAt);
        if (! $period || $period->fiscal_profile_id !== $profile->id) {
            throw ValidationException::withMessages(['valid_from' => 'Configure a vigência de IBS/CBS na data do documento.']);
        }

        return $this->select($context, $profile, $period, $data);
    }

    /** Parâmetros para conferência, antes do cálculo de bases e valores da NF-e. */
    public function rtcParameters(FiscalContextDTO $context, FiscalProfile $profile, ?int $categoryId = null, ?FiscalDocumentItem $originItem = null, ?FiscalResolutionData $data = null): array
    {
        $rule = $this->resolveRtc($context, $profile, $data);
        if (! $rule) {
            throw ValidationException::withMessages(['ibs_cbs_source' => 'Nenhuma regra de IBS/CBS compatível com a operação e o regime vigente.']);
        }
        $source = IbsCbsSource::from($rule->ibs_cbs_source);
        $parameters = [
            'rule_id' => $rule->id,
            'source' => $source->value,
            'cfop' => $context->documentType === 'nfe' ? $this->resolveCfopAction->execute($rule->cfop, $context) : null,
            'base_policy' => $rule->rtc_base_policy,
            'donation_indicator' => $rule->indicador_doacao_ibs_cbs,
            'cst' => $rule->cst_ibs_cbs,
            'classification' => $rule->classificacao_tributaria_ibs_cbs,
            'indicators' => app(IbsCbsCatalog::class)->entries()[$rule->classificacao_tributaria_ibs_cbs],
        ];
        if ($context->documentType === 'nfse') {
            $parameters += ['operation_code' => $rule->nfse_operation_code, 'personal_use' => $rule->nfse_personal_use];
        }
        if ($source === IbsCbsSource::NONE) {
            return $parameters + ['rates' => []];
        }
        if ($source === IbsCbsSource::ORIGINAL) {
            if ($context->documentType === 'nfse') {
                throw ValidationException::withMessages(['origin' => 'Referências/ajustes NFS-e exigem contrato próprio; não reutilizar origem NF-e.']);
            }
            $original = data_get($originItem?->tax_data, 'imposto.ibs_cbs');
            $originalMemory = data_get($originItem?->fiscal_snapshot, 'metadata.rtc');
            if ((! is_array($original) && ! is_array($originalMemory)) || (int) $originItem?->fiscalDocument?->company_id !== $context->companyId) {
                throw ValidationException::withMessages(['origin' => 'Informe o grupo de IBS/CBS do item de origem da devolução.']);
            }

            return $parameters + ['origin_item_id' => $originItem->id, 'original' => $original ?? $originalMemory];
        }
        if ($source === IbsCbsSource::SPECIFIC) {
            return $parameters + ['rates' => [
                'ibs_state_rate' => $rule->aliquota_ibs_estadual,
                'ibs_city_rate' => $rule->aliquota_ibs_municipal,
                'cbs_rate' => $rule->aliquota_cbs,
            ]];
        }

        $rate = $data
            ? $data->rates->first(fn ($rate) => $rate->fiscal_revenue_category_id === $categoryId
                && $rate->valid_from->lte($context->issuedAt->copy()->startOfDay())
                && (! $rate->valid_until || $rate->valid_until->gte($context->issuedAt->copy()->startOfDay())))
            : ($categoryId ? app(FiscalEffectiveRateResolver::class)->resolve($profile->company, $categoryId, $context->issuedAt) : null);
        $category = $data ? $data->categories->get($categoryId) : $rate?->category;
        if (! $rate || ! $category?->is_active || $category->item_type !== ($context->documentType === 'nfse' ? 'service' : 'product')) {
            throw ValidationException::withMessages(['category' => 'Informe enquadramento ativo do tipo correto com alíquotas vigentes na data fiscal.']);
        }

        return $parameters + [
            'rate_id' => $rate->id,
            'category_id' => $categoryId,
            'rates' => array_filter($rate->only(['ibs_rate', 'ibs_state_rate', 'ibs_city_rate', 'cbs_rate']), fn ($value) => $value !== null),
        ];
    }

    private function select(FiscalContextDTO $context, FiscalProfile $profile, ?FiscalRegimePeriod $period = null, ?FiscalResolutionData $data = null): ?FiscalRule
    {
        if (($context->documentType === 'nfe' && $context->operationNature === null) || (int) $profile->company_id !== $context->companyId) {
            return null;
        }

        // 1. Carregar todas as regras ativas da empresa para a nature + regime
        $rules = $data ? $data->rules->filter(fn ($rule) => $rule->fiscal_profile_id === $profile->id
            && $rule->document_type === $context->documentType
            && $rule->operation_nature?->value === $context->operationNature
            && $rule->tax_regime === $period->tax_regime
            && in_array($rule->ibs_cbs_source, ['original', 'none', ...($period->ibs_cbs_regime === IbsCbsRegime::REGULAR ? ['regular', 'specific'] : ['category'])], true))
            : FiscalRule::where('company_id', $context->companyId)
                ->where('document_type', $context->documentType)
                ->when($period, fn ($query) => $query->where('fiscal_profile_id', $profile->id)
                    ->whereIn('ibs_cbs_source', [IbsCbsSource::ORIGINAL->value, IbsCbsSource::NONE->value,
                        ...($period->ibs_cbs_regime === IbsCbsRegime::REGULAR
                            ? [IbsCbsSource::REGULAR->value, IbsCbsSource::SPECIFIC->value]
                            : [IbsCbsSource::CATEGORY->value]),
                    ]), fn ($query) => $query->whereNull('ibs_cbs_source'))
                ->where('is_active', true)
                ->where('operation_nature', $context->operationNature)
                ->where('tax_regime', ($period?->tax_regime ?? $profile->tax_regime)->value)
                ->get();

        if ($rules->isEmpty()) {
            return null;
        }

        $now = $period ? $context->issuedAt->toDateString() : now()->toDateString();

        // 2. Filtrar regras candidatas
        $candidates = $rules->filter(function (FiscalRule $rule) use ($context, $now, $period) {

            if ($period && $context->ibsCbsClassification !== null && $rule->classificacao_tributaria_ibs_cbs !== $context->ibsCbsClassification) {
                return false;
            }
            if ($rule->service_id !== null && $rule->service_id !== $context->serviceId) {
                return false;
            }

            Log::info('FiscalRuleResolver: Candidata', [
                'rule_id' => $rule->id,
                'context' => $context,
            ]);

            // Validade temporal
            if ($rule->valid_from !== null && $rule->valid_from->toDateString() > $now) {
                return false;
            }
            if ($rule->valid_until !== null && $rule->valid_until->toDateString() < $now) {
                return false;
            }

            // Filtro rígido: se a regra define um valor e ele não bate, descarta
            if ($rule->product_origin !== null && $rule->product_origin !== $context->productOrigin) {
                return false;
            }

            if ($rule->is_custom_manufacturing !== null) {
                if ($rule->is_custom_manufacturing !== $context->isCustomManufacturing) {
                    return false;
                }
            }

            if ($rule->has_st !== null) {
                if ($rule->has_st !== $context->productHasSt) {
                    return false;
                }
            }

            if ($rule->ncm_prefix !== null) {
                if ($context->productNcm === null || ! str_starts_with($context->productNcm, $rule->ncm_prefix)) {
                    return false;
                }
            }

            if ($rule->recipient_type !== null && $rule->recipient_type !== $context->recipientTaxpayerType) {
                return false;
            }

            if ($rule->is_final_consumer !== null && $rule->is_final_consumer !== $context->recipientFinalConsumer) {
                return false;
            }

            if ($rule->is_interestadual !== null && $rule->is_interestadual !== $context->isInterestadual()) {
                return false;
            }

            return true;
        });

        if ($candidates->isEmpty()) {
            return null;
        }

        Log::info('FiscalRuleResolver: Candidata', [
            'candidates' => $candidates,
        ]);

        // 3. Pontuar cada regra
        $scored = $candidates->map(function (FiscalRule $rule) {
            $score = 0;
            if ($rule->service_id !== null) {
                $score += 32;
            }
            if ($rule->ncm_prefix !== null) {
                $score += 8 + strlen($rule->ncm_prefix);
            }
            if ($rule->has_st !== null) {
                $score += 4;
            }
            if ($rule->product_origin !== null) {
                $score += 2;
            }
            if ($rule->is_custom_manufacturing !== null) {
                $score += 2;
            }
            if ($rule->recipient_type !== null) {
                $score += 2;
            }
            if ($rule->is_final_consumer !== null) {
                $score += 1;
            }
            if ($rule->is_interestadual !== null) {
                $score += 1;
            }

            return ['rule' => $rule, 'score' => $score];
        });

        // 4. Regra com maior score vence (desempate por priority DESC, id DESC)
        $winner = $scored->sort(function ($a, $b) {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            if ($a['rule']->priority !== $b['rule']->priority) {
                return $b['rule']->priority <=> $a['rule']->priority;
            }

            return $b['rule']->id <=> $a['rule']->id;
        })->first();

        $rule = $winner['rule'];

        if ($period) {
            $ties = $scored->filter(fn ($entry) => $entry['score'] === $winner['score'] && $entry['rule']->priority === $rule->priority);
            if ($ties->count() > 1) {
                throw ValidationException::withMessages(['priority' => 'Conflito entre regras IBS/CBS: '.$ties->pluck('rule.id')->sort()->implode(', ').'. Ajuste as prioridades.']);
            }
            app(IbsCbsCatalog::class)->validate($rule, $now);
        }

        Log::debug('FiscalRuleResolver: Regra encontrada', [
            'rule_id' => $rule->id,
            'score' => $winner['score'],
        ]);

        return $rule;
    }
}
