<?php

namespace App\Models;

use App\Enum\FiscalDocument\OperationNature;
use App\Enum\Tax\TaxRegime;
use App\Services\Fiscal\IbsCbsCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class FiscalRule extends Model
{
    protected $fillable = [
        'company_id',
        'fiscal_profile_id',
        'document_type',
        'service_id',
        'nfse_operation_code',
        'nfse_personal_use',
        'operation_nature',
        'tax_regime',
        'is_interestadual',
        'product_origin',
        'is_custom_manufacturing',
        'has_st',
        'ncm_prefix',
        'recipient_type',
        'is_final_consumer',
        'cfop',
        'cst_icms',
        'csosn',
        'cst_pis',
        'cst_cofins',
        'cst_ipi',
        'cst_ibs_cbs',
        'ibs_cbs_source',
        'rtc_base_policy',
        'classificacao_tributaria_ibs_cbs',
        'indicador_doacao_ibs_cbs',
        'aliquota_icms',
        'aliquota_pis',
        'aliquota_cofins',
        'aliquota_ipi',
        'aliquota_ibs_estadual',
        'aliquota_ibs_municipal',
        'aliquota_cbs',
        'priority',
        'is_active',
        'description',
        'valid_from',
        'valid_until',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'rtc_base_policy' => 'array',
        'nfse_personal_use' => 'boolean',
        'is_interestadual' => 'boolean',
        'is_custom_manufacturing' => 'boolean',
        'has_st' => 'boolean',
        'is_final_consumer' => 'boolean',
        'is_active' => 'boolean',
        'valid_from' => 'date',
        'valid_until' => 'date',
        'aliquota_icms' => 'decimal:4',
        'aliquota_pis' => 'decimal:4',
        'aliquota_cofins' => 'decimal:4',
        'aliquota_ipi' => 'decimal:4',
        'aliquota_ibs_estadual' => 'decimal:4',
        'aliquota_ibs_municipal' => 'decimal:4',
        'aliquota_cbs' => 'decimal:4',
        'operation_nature' => OperationNature::class,
        'tax_regime' => TaxRegime::class,
    ];

    protected static function booted(): void
    {
        static::saving(function (self $rule) {
            if ($rule->exists && $rule->isDirty('document_type')) {
                throw ValidationException::withMessages(['document_type' => 'Crie outra regra para mudar o modelo fiscal; não reinterpretar regras existentes.']);
            }
            if (($rule->document_type ?? 'nfe') === 'nfse') {
                if (! $rule->ibs_cbs_source || ! FiscalProfile::where('company_id', $rule->company_id)->whereKey($rule->fiscal_profile_id)->exists()) {
                    throw ValidationException::withMessages(['fiscal_profile_id' => 'A regra NFS-e exige perfil da mesma empresa e origem RTC explícita.']);
                }
                foreach (['operation_nature', 'cfop', 'product_origin', 'is_custom_manufacturing', 'has_st', 'ncm_prefix', 'recipient_type',
                    'is_final_consumer', 'cst_icms', 'csosn', 'cst_pis', 'cst_cofins', 'cst_ipi', 'aliquota_icms', 'aliquota_pis', 'aliquota_cofins', 'aliquota_ipi'] as $field) {
                    if ($rule->{$field} !== null) {
                        throw ValidationException::withMessages([$field => 'Campo de NF-e não se aplica à regra NFS-e.']);
                    }
                }
                $rule->is_interestadual = null;
                if ($rule->service_id && ! Service::withTrashed()->where('company_id', $rule->company_id)->whereKey($rule->service_id)->exists()) {
                    throw ValidationException::withMessages(['service_id' => 'Escolha um serviço da mesma empresa.']);
                }
                if ($rule->nfse_operation_code !== null && ! preg_match('/^[0-9]{6}$/D', $rule->nfse_operation_code)) {
                    throw ValidationException::withMessages(['nfse_operation_code' => 'Informe cIndOp com seis dígitos.']);
                }
            } elseif (! in_array($rule->document_type ?? 'nfe', ['nfe'], true) || $rule->service_id || $rule->nfse_operation_code !== null || $rule->nfse_personal_use !== null) {
                throw ValidationException::withMessages(['document_type' => 'Campos de serviço exigem regra NFS-e.']);
            }
            if ($rule->ibs_cbs_source !== null) {
                app(IbsCbsCatalog::class)->validate($rule);
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function fiscalProfile(): BelongsTo
    {
        return $this->belongsTo(FiscalProfile::class);
    }
}
