<?php

namespace App\Services\Fiscal\Sefaz;

use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use App\Services\Fiscal\Certificates\CertificateException;
use App\Services\Fiscal\Certificates\DigitalCertificateStore;
use App\Services\Fiscal\Certificates\DigitalCertificateValidator;

class CompanySefazCertificateService
{
    public function loadForCompany(Company $company): array
    {
        if (! config('digital-certificates.enabled')) {
            throw new CertificateException('Consulta SEFAZ temporariamente suspensa: conclua a migração dos certificados para o R2.');
        }
        $company = $company->fresh();
        $record = CompanyDigitalCertificate::where('company_id', $company->id)->where('status', 'active')
            ->find($company->active_digital_certificate_id);
        if (! $record) {
            throw new CertificateException('Cadastre ou migre o certificado digital em Configurações → Identidade da Empresa.');
        }
        $material = app(DigitalCertificateStore::class)->load($company, $record);
        app(DigitalCertificateValidator::class)->validate($company, $material, migration: true);

        return [
            'certificate_pem' => $material['cert'],
            'chain_pem' => implode("\n", $material['extracerts'] ?? []),
            'private_key_pem' => $material['pkey'],
            'certificate_document' => $record->holder_document,
        ];
    }
}
