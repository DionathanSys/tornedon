<?php

namespace App\Services\Fiscal\Certificates;

use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use App\Models\CompanyPreference;
use Illuminate\Support\Facades\Cache;

class DigitalCertificateRotation
{
    public function configuration(Company $company): array
    {
        // Re-read the database, not the 24-hour preference cache.
        $preferences = CompanyPreference::where('company_id', $company->id)
            ->whereIn('key', ['integranotas.ambiente', 'integranotas.token_producao', 'integranotas.token_homologacao'])
            ->get()->pluck('value', 'key');
        $unwrap = fn ($value) => is_array($value) ? ($value['value'] ?? null) : $value;
        $environment = $unwrap($preferences->get('integranotas.ambiente'));
        if (! in_array((string) $environment, ['1', '2'], true)) {
            throw new CertificateException('Configure explicitamente o Ambiente Ativo na Integração NF-e.');
        }
        $token = $unwrap($preferences->get((int) $environment === 1 ? 'integranotas.token_producao' : 'integranotas.token_homologacao'));
        if (! is_string($token) || trim($token) === '') {
            throw new CertificateException('Configure o token do emitente para o ambiente ativo.');
        }

        return [(int) $environment, $token];
    }

    public function rotate(Company $company, #[\SensitiveParameter] string $pfx, #[\SensitiveParameter] string $password, int $expectedEnvironment): CompanyDigitalCertificate
    {
        $this->enabled();

        return Cache::lock('digital-certificate:'.$company->id, 1200)->get(function () use ($company, $pfx, $password, $expectedEnvironment) {
            $company = $company->fresh();
            if (CompanyDigitalCertificate::where('company_id', $company->id)->whereIn('status', ['pending', 'reconciliation_required'])->exists()) {
                throw new CertificateException('Existe uma atualização pendente. Retome-a antes de enviar outro certificado.');
            }
            [$environment, $token] = $this->configuration($company);
            if ($environment !== $expectedEnvironment) {
                throw new CertificateException('O ambiente foi alterado. Reabra a atualização para confirmar o destino.');
            }
            $validator = app(DigitalCertificateValidator::class);
            $material = $validator->read($pfx, $password);
            $metadata = $validator->validate($company, $material);
            $record = app(DigitalCertificateStore::class)->stage($company, $material, $metadata, [
                'created_by' => auth()->id(), 'integranotas_environment' => $environment,
                'token_hash' => hash('sha256', $token),
            ]);

            return $this->send($company, $record, $pfx, $password);
        }) ?: throw new CertificateException('Outra atualização está em andamento para esta empresa.');
    }

    public function resume(Company $company): CompanyDigitalCertificate
    {
        $this->enabled();

        return Cache::lock('digital-certificate:'.$company->id, 1200)->get(function () use ($company) {
            $company = $company->fresh();
            $record = CompanyDigitalCertificate::where('company_id', $company->id)
                ->whereIn('status', ['pending', 'reconciliation_required'])->first();
            if (! $record) {
                throw new CertificateException('Não existe atualização pendente.');
            }
            $material = app(DigitalCertificateStore::class)->load($company, $record);
            app(DigitalCertificateValidator::class)->validate($company, $material);
            $password = base64_encode(random_bytes(32));
            if (! @openssl_pkcs12_export($material['cert'], $pfx, $material['pkey'], $password, ['extracerts' => $material['extracerts'] ?? []])) {
                throw new CertificateException('Não foi possível preparar o A1 para retomada.');
            }

            return $this->send($company, $record, $pfx, $password);
        }) ?: throw new CertificateException('Outra atualização está em andamento para esta empresa.');
    }

    private function send(Company $company, CompanyDigitalCertificate $record, #[\SensitiveParameter] string $pfx, #[\SensitiveParameter] string $password): CompanyDigitalCertificate
    {
        $store = app(DigitalCertificateStore::class);
        [$environment, $token] = $this->configuration($company);
        if ($record->integranotas_environment !== $environment || ! hash_equals($record->token_hash, hash('sha256', $token))) {
            throw new CertificateException('Ambiente ou token mudou desde a preparação. Restaure a configuração original para retomar esta operação.');
        }
        // Persist BEFORE networking. Even a worker crash must leave a recoverable record.
        $record->update(['status' => 'reconciliation_required']);
        $store->audit($record, 'remote_send_started');
        $success = app(IntegranotasCertificateClient::class)->upload($environment, $token, $pfx, $password);
        if (! $success) {
            $record->update(['status' => 'failed']);
            $store->audit($record, 'remote_rejected');
            throw new CertificateException('A IntegraNotas rejeitou o certificado. A versão ativa anterior foi preservada.');
        }
        [$currentEnvironment, $currentToken] = $this->configuration($company);
        if ($environment !== $currentEnvironment || ! hash_equals($record->token_hash, hash('sha256', $currentToken))) {
            throw new CertificateException('A configuração fiscal mudou durante o envio. A versão pendente foi preservada para conferência e retomada.');
        }
        // On a DB failure the durable reconciliation record and ciphertext remain available.
        $store->activate($company, $record, true);

        return $record;
    }

    private function enabled(): void
    {
        if (! config('digital-certificates.enabled')) {
            throw new CertificateException('A gestão de certificados está em implantação. Conclua a migração e habilite DIGITAL_CERTIFICATES_ENABLED.');
        }
    }
}
