<?php

namespace App\Services\Fiscal;

use App\Domain\DTO\Fiscal\FiscalContextDTO;
use App\Domain\DTO\Fiscal\FiscalDecisionDTO;
use App\Enum\Tax\FiscalActivity;
use App\Enum\Tax\IbsCbsRegime;
use App\Models\FiscalDocumentItem;
use App\Models\FiscalProfile;
use App\Models\ProductTax;
use App\Services\Fiscal\Actions\ResolveCfopAction;
use App\Services\Fiscal\TaxRegimeStrategies\TaxRegimeStrategyFactory;
use Illuminate\Validation\ValidationException;

class FiscalDecisionService
{
    /** RTC determination uses the same decision DTO, with exact decimal calculation memory. */
    public function resolveRtcItem(FiscalDocumentItem $item, FiscalResolutionData $data): FiscalDecisionDTO
    {
        $document = $data->document;
        $profile = $data->profile;
        $period = $data->period;
        if (! $profile || ! $period || $period->fiscal_profile_id !== $profile->id) {
            throw ValidationException::withMessages(['regime' => 'Configure o perfil e o regime IBS/CBS vigentes na data do documento.']);
        }
        $item->setRelation('fiscalDocument', $document);
        $item->setRelation('product', $data->products->get($item->product_id));
        $original = $item->originItems->first();
        $originalMemory = data_get($original?->fiscal_snapshot, 'metadata.rtc');
        if ($document->isPurchaseReturn() && ! is_array($originalMemory)) {
            throw ValidationException::withMessages(['origin' => 'Vincule uma origem autorizada com memória RTC. Origem importada sem memória exige conferência contratual.']);
        }
        if ($document->isPurchaseReturn() && is_array($originalMemory)) {
            // A return is determined by the authorized source, even if its category was archived later.
            $assignment = [
                'category_id' => $originalMemory['category_id'], 'source' => 'original',
                'activity' => FiscalActivity::from($originalMemory['activity']),
                'classification' => $originalMemory['parameters']['classification'],
                'requisition_item_id' => $originalMemory['requisition_item_id'] ?? null,
            ];
        } else {
            $assignment = app(FiscalRevenueCategoryResolver::class)->resolveFiscalItem($item, $data);
            $assignment['category_id'] = $assignment['category']->id;
        }
        $context = FiscalContextDTO::fromFiscalDocumentItem($document, $item, in_array($assignment['activity'], [FiscalActivity::MANUFACTURING, FiscalActivity::CUSTOM_MANUFACTURING], true), $assignment['classification'], $data->recipientAddress);
        $resolver = app(FiscalRuleResolver::class);
        $rule = $resolver->resolveRtc($context, $profile, $data);
        if (! $rule) {
            throw ValidationException::withMessages(['rule' => 'Nenhuma regra IBS/CBS compatível com a operação, empresa e regime vigente.']);
        }
        if ($assignment['classification'] !== null && $assignment['classification'] !== $rule->classificacao_tributaria_ibs_cbs) {
            throw ValidationException::withMessages(['classification' => 'A classificação específica do item diverge da regra fiscal. Configure uma regra compatível.']);
        }
        $parameters = $resolver->rtcParameters($context, $profile, $assignment['category_id'], $original, $data);
        $memory = [
            'version' => 2,
            'inputs' => NfeRtcDocumentService::itemInputs($item),
            'document_identity' => NfeRtcDocumentService::documentIdentity($document),
            'company_id' => $context->companyId,
            'document_id' => $document->id,
            'item_id' => $item->id,
            'item_number' => $item->item_number,
            'quantity' => (string) $item->quantity,
            'document_type' => $context->documentType,
            'issued_at' => $context->issuedAt->toDateString(),
            'profile_id' => $profile->id,
            'regime_period_id' => $period->id,
            'tax_regime' => $period->tax_regime->value,
            'regime' => $period->ibs_cbs_regime->value,
            'category_id' => $assignment['category_id'],
            'category_source' => $assignment['source'],
            'classification_source' => $assignment['source'] === 'original' ? 'original' : ($assignment['classification'] !== null ? 'item' : 'rule'),
            'activity' => $assignment['activity']->value,
            'requisition_item_id' => $assignment['requisition_item_id'],
            'production_order_id' => $assignment['source'] === 'original' ? ($originalMemory['production_order_id'] ?? null)
                : $data->origins->get($item->requisition_item_id)?->requisition?->production_order_id,
            'context' => $context->toArray(),
            'parameters' => $parameters,
            'rounding' => 'half_up_per_item_2_decimals',
            'status' => 'calculated',
        ];
        $transition = $parameters['source'] === 'original'
            ? app(NfeTransitionTaxes::class)->fromOriginal($item)
            : app(NfeTransitionTaxes::class)->resolve($item, $data, $parameters);
        $memory['transition'] = $transition;
        if ($parameters['source'] === 'original') {
            $memory = app(FiscalReturnCalculation::class)->calculate($item, $memory);
        } elseif ($parameters['source'] === 'none') {
            $memory['status'] = 'not_applicable';
            $memory['ibs_total'] = null;
            $memory['taxes'] = app(FiscalTaxCalculator::class)->calculate([], [], []);
        } else {
            // Only integral taxation has a verified arithmetic treatment at this stage.
            // Catalog flags never supply a reduction or deferral percentage.
            if ($parameters['classification'] !== '000001') {
                throw ValidationException::withMessages(['classification' => 'Tratamento especial sem cálculo verificado: configure os parâmetros e o contrato antes de emitir.']);
            }
            $regime = $period->ibs_cbs_regime;
            $groups = $regime === IbsCbsRegime::SIMPLES_DAS ? ['ibs', 'cbs'] : ['ibs_state', 'ibs_city', 'cbs'];
            $baseGroups = match ($regime) {
                IbsCbsRegime::SIMPLES_DAS => ['sn'],
                IbsCbsRegime::REGULAR => ['regular'],
                IbsCbsRegime::IBS_REGULAR_CBS_DAS => ['sn', 'regular'],
            };
            $baseItem = clone $item;
            if ($transition !== null) {
                $baseItem->tax_data = $transition['tax_data'];
            }
            $memory['base_calculation'] = app(FiscalBaseDeterminer::class)->determine($baseItem, $parameters['base_policy'] ?? [], $baseGroups);
            $bases = $memory['base_calculation']['bases'];
            $bases['cbs'] = $bases[$regime === IbsCbsRegime::REGULAR ? 'regular' : 'sn'];
            if ($regime === IbsCbsRegime::SIMPLES_DAS) {
                $bases['ibs'] = $bases['sn'];
            } else {
                $bases['ibs_state'] = $bases['ibs_city'] = $bases['regular'];
            }
            $memory['taxes'] = app(FiscalTaxCalculator::class)->calculate($bases, $parameters['rates'], $groups);
            $memory['ibs_total'] = $regime === IbsCbsRegime::SIMPLES_DAS ? $memory['taxes']['ibs']['amount']
                : bcadd($memory['taxes']['ibs_state']['amount'], $memory['taxes']['ibs_city']['amount'], 2);
        }

        return FiscalDecisionDTO::fromArray([
            'cfop' => $parameters['cfop'],
            'cst_ibs_cbs' => $memory['parameters']['cst'],
            'classificacao_tributaria_ibs_cbs' => $memory['parameters']['classification'],
            'source' => 'rtc',
            'metadata' => ['rtc' => $memory],
        ]);
    }

    /**
     * Resolve a decisão fiscal para um contexto.
     *
     * Separação de responsabilidades:
     * - CFOP      → FiscalProfile (obrigatório por natureza da operação)
     * - Alíquotas → ProductTax (por produto) ou estratégia do regime (fallback)
     */
    public function resolve(FiscalContextDTO $context): FiscalDecisionDTO
    {
        if ($context->issuedAt->toDateString() >= '2027-01-01') {
            throw ValidationException::withMessages(['rtc' => 'A determinação fiscal de 2027 exige o item e suas origens. Utilize ResolveFiscalContextAction.']);
        }
        $profile = FiscalProfile::where('company_id', $context->companyId)
            ->where('is_active', true)
            ->first();

        if (! $profile) {
            return $this->emptyDecision();
        }

        // Tenta resolver pela nova tabela fiscal_rules
        $rule = app(FiscalRuleResolver::class)->resolve($context, $profile);

        if ($rule) {
            // Usa a regra estruturada
            $cfop = app(ResolveCfopAction::class)->execute($rule->cfop, $context);

            // Verifica product tax para override de CST e alíquotas
            $productDecision = $this->tryProductTax($context, $profile);

            if ($productDecision !== null) {
                // Se tem product tax, usa as alíquotas/CST dele, mas mantém o CFOP da regra
                return $productDecision->withCfop(
                    cfop: $cfop,
                    cstIbsCbs: $rule->cst_ibs_cbs,
                    classificacaoTributariaIbsCbs: $rule->classificacao_tributaria_ibs_cbs,
                    indicadorDoacaoIbsCbs: $rule->indicador_doacao_ibs_cbs,
                    aliquotaIbsEstadual: $rule->aliquota_ibs_estadual !== null ? (float) $rule->aliquota_ibs_estadual : null,
                    aliquotaIbsMunicipal: $rule->aliquota_ibs_municipal !== null ? (float) $rule->aliquota_ibs_municipal : null,
                    aliquotaCbs: $rule->aliquota_cbs !== null ? (float) $rule->aliquota_cbs : null,
                );
            }

            // Resolve defaults do regime tributário como base
            $strategy = TaxRegimeStrategyFactory::make($profile->tax_regime);
            $regimeDefaults = $strategy->resolveDefaults($context, $profile);

            // Mescla: regra fiscal sobrepõe apenas campos preenchidos, o resto vem do regime
            return new FiscalDecisionDTO(
                cfop: $cfop,
                cstIcms: $rule->cst_icms ?? $regimeDefaults->cstIcms,
                csosn: $rule->csosn ?? $regimeDefaults->csosn,
                modBcIcms: $regimeDefaults->modBcIcms,
                aliquotaIcms: $rule->aliquota_icms !== null ? (float) $rule->aliquota_icms : $regimeDefaults->aliquotaIcms,
                reducaoBaseIcms: $regimeDefaults->reducaoBaseIcms,
                modBcSt: $regimeDefaults->modBcSt,
                aliquotaMvaSt: $regimeDefaults->aliquotaMvaSt,
                aliquotaSt: $regimeDefaults->aliquotaSt,
                reducaoBaseSt: $regimeDefaults->reducaoBaseSt,
                cstPis: $rule->cst_pis ?? $regimeDefaults->cstPis,
                aliquotaPis: $rule->aliquota_pis !== null ? (float) $rule->aliquota_pis : $regimeDefaults->aliquotaPis,
                cstCofins: $rule->cst_cofins ?? $regimeDefaults->cstCofins,
                aliquotaCofins: $rule->aliquota_cofins !== null ? (float) $rule->aliquota_cofins : $regimeDefaults->aliquotaCofins,
                cstIpi: $rule->cst_ipi ?? $regimeDefaults->cstIpi,
                aliquotaIpi: $rule->aliquota_ipi !== null ? (float) $rule->aliquota_ipi : $regimeDefaults->aliquotaIpi,
                enquadramentoIpi: $regimeDefaults->enquadramentoIpi,
                cstIbsCbs: $rule->cst_ibs_cbs,
                classificacaoTributariaIbsCbs: $rule->classificacao_tributaria_ibs_cbs,
                indicadorDoacaoIbsCbs: $rule->indicador_doacao_ibs_cbs,
                aliquotaIbsEstadual: $rule->aliquota_ibs_estadual !== null ? (float) $rule->aliquota_ibs_estadual : null,
                aliquotaIbsMunicipal: $rule->aliquota_ibs_municipal !== null ? (float) $rule->aliquota_ibs_municipal : null,
                aliquotaCbs: $rule->aliquota_cbs !== null ? (float) $rule->aliquota_cbs : null,
                source: 'fiscal_rule',
            );
        }

        // Fallback: Lógica legada (cfop_rules json)
        // 1. CFOP — obrigatório via FiscalProfile (lança exceção se não configurado)
        $cfop = $this->resolveCfopFromFiscalProfile($context, $profile);

        // 2. Auto-swap do primeiro dígito (5↔6, 1↔2) com base na UF
        $cfop = app(ResolveCfopAction::class)->execute($cfop, $context);

        // 3. Alíquotas — ProductTax ou fallback de regime
        $productDecision = $this->tryProductTax($context, $profile);

        if ($productDecision !== null) {
            return $productDecision->withCfop($cfop);
        }

        $strategy = TaxRegimeStrategyFactory::make($profile->tax_regime);

        return $strategy->resolveDefaults($context, $profile)->withCfop($cfop);
    }

    /**
     * Resolve a decisão fiscal para um item NFS-e (ISS).
     *
     * Prioridade da alíquota ISS:
     *   1. Alíquota do cadastro do Serviço (context.serviceTaxRate)
     *   2. Alíquota padrão do Perfil Fiscal (iss_rate_default)
     */
    public function resolveNfse(FiscalContextDTO $context): FiscalDecisionDTO
    {
        if ($context->issuedAt->toDateString() >= '2027-01-01') {
            throw ValidationException::withMessages(['rtc' => 'Regras de serviço e contrato de cálculo RTC da NFS-e pendentes de verificação.']);
        }
        $profile = $this->getActiveProfile($context->companyId);

        $issAliquota = $context->serviceTaxRate
            ?? $profile?->iss_rate_default
            ?? 0;

        $issRetido = $context->serviceIssWithheld ?? $profile?->iss_withheld_default ?? false;

        $issExigibilidade = $context->issExigibility ?? '1'; // 1 = Exigível

        return new FiscalDecisionDTO(
            cfop: null,
            cstIcms: null,
            csosn: null,
            modBcIcms: null,
            aliquotaIcms: null,
            reducaoBaseIcms: null,
            modBcSt: null,
            aliquotaMvaSt: null,
            aliquotaSt: null,
            reducaoBaseSt: null,
            cstPis: null,
            aliquotaPis: null,
            cstCofins: null,
            aliquotaCofins: null,
            cstIpi: null,
            aliquotaIpi: null,
            enquadramentoIpi: null,
            issAliquota: $issAliquota,
            issRetido: $issRetido,
            issExigibilidade: $issExigibilidade,
            source: 'nfse_service',
        );
    }

    /**
     * Retorna o perfil fiscal ativo da empresa.
     */
    public function getActiveProfile(int $companyId): ?FiscalProfile
    {
        return FiscalProfile::where('company_id', $companyId)
            ->where('is_active', true)
            ->first();
    }

    private function resolveCfopFromFiscalProfile(FiscalContextDTO $context, FiscalProfile $profile): string
    {
        if ($context->operationNature === null) {
            throw new \RuntimeException('Natureza da operação não informada para resolver CFOP.');
        }

        $cfop = $profile->resolveCfopForOperationNature(
            $context->operationNature,
            $context->productNcm,
            $context->isCustomManufacturing
        );

        if ($cfop === null) {
            throw new \RuntimeException(
                "Nenhum CFOP configurado para a operação \"{$context->operationNature}\" no Perfil Fiscal. "
                .'Configure em Configurações → Perfil Fiscal → Regras de CFOP por Operação.'
            );
        }

        return $cfop;
    }

    /**
     * Tenta resolver alíquotas a partir do ProductTax do produto.
     * Retorna null se o produto não tem configuração fiscal suficiente.
     */
    private function tryProductTax(FiscalContextDTO $context, FiscalProfile $profile): ?FiscalDecisionDTO
    {
        if ($context->productId === null) {
            return null;
        }

        $productTax = ProductTax::where('product_id', $context->productId)->first();

        if (! $productTax) {
            return null;
        }

        $icms = $productTax->icms ?? [];
        $pis = $productTax->pis ?? [];
        $cofins = $productTax->cofins ?? [];
        $ipi = $productTax->ipi ?? [];

        $hasIcms = ! empty($icms['situacao_tributaria'] ?? $icms['aliquota'] ?? null);
        $hasPis = ! empty($pis['situacao_tributaria'] ?? $pis['aliquota'] ?? null);

        if (! $hasIcms && ! $hasPis) {
            return null;
        }

        // CFOP será sobreposto por withCfop() no resolve()
        return new FiscalDecisionDTO(
            cfop: null,
            cstIcms: $icms['situacao_tributaria'] ?? null,
            csosn: $icms['csosn'] ?? null,
            modBcIcms: $icms['modalidade_base_calculo'] ?? $profile->icms_modalidade_base_calculo,
            aliquotaIcms: isset($icms['aliquota']) ? (float) $icms['aliquota'] : ($profile->icms_aliquota_interna ?? 0),
            reducaoBaseIcms: isset($icms['reducao_base']) ? (float) $icms['reducao_base'] : $profile->icms_reducao_base,
            modBcSt: null,
            aliquotaMvaSt: null,
            aliquotaSt: null,
            reducaoBaseSt: null,
            cstPis: $pis['situacao_tributaria'] ?? $profile->pis_cst_default,
            aliquotaPis: isset($pis['aliquota']) ? (float) $pis['aliquota'] : $profile->pis_aliquota_default,
            cstCofins: $cofins['situacao_tributaria'] ?? $profile->cofins_cst_default,
            aliquotaCofins: isset($cofins['aliquota']) ? (float) $cofins['aliquota'] : $profile->cofins_aliquota_default,
            cstIpi: $ipi['situacao_tributaria'] ?? $profile->ipi_cst_default,
            aliquotaIpi: isset($ipi['aliquota']) ? (float) $ipi['aliquota'] : $profile->ipi_aliquota_default,
            enquadramentoIpi: $ipi['enquadramento'] ?? $profile->ipi_enquadramento,
            source: 'product_tax',
        );
    }

    private function emptyDecision(): FiscalDecisionDTO
    {
        return new FiscalDecisionDTO(
            cfop: null,
            cstIcms: null,
            csosn: null,
            modBcIcms: null,
            aliquotaIcms: null,
            reducaoBaseIcms: null,
            modBcSt: null,
            aliquotaMvaSt: null,
            aliquotaSt: null,
            reducaoBaseSt: null,
            cstPis: null,
            aliquotaPis: null,
            cstCofins: null,
            aliquotaCofins: null,
            cstIpi: null,
            aliquotaIpi: null,
            enquadramentoIpi: null,
            source: 'regime_default',
        );
    }
}
