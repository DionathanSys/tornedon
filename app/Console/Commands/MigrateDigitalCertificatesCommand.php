<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use App\Models\CompanyPreference;
use App\Services\Fiscal\Certificates\CertificateException;
use App\Services\Fiscal\Certificates\DigitalCertificateStore;
use App\Services\Fiscal\Certificates\DigitalCertificateValidator;
use App\Services\Fiscal\Certificates\LegacyCertificateImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class MigrateDigitalCertificatesCommand extends Command
{
    protected $signature = 'certificates:migrate-to-r2 {--company=} {--dry-run} {--import-legacy : Compatibilidade isolada, somente para migração}';

    protected $description = 'Valida e migra A1 locais para R2 criptografado, sem modificar a IntegraNotas';

    public function handle(LegacyCertificateImporter $importer, DigitalCertificateValidator $validator, DigitalCertificateStore $store): int
    {
        $failed = false;
        $companies = Company::whereNotNull('certificate')->where('certificate', '!=', '')
            ->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))->get();
        foreach ($companies as $company) {
            try {
                $result = Cache::lock('digital-certificate:'.$company->id, 1200)->get(function () use ($company, $importer, $validator, $store) {
                    $company = $company->fresh();
                    $password = CompanyPreference::where('company_id', $company->id)->where('key', 'sefaz.a1_password')->first()?->value;
                    $password = is_array($password) ? ($password['value'] ?? '') : ($password ?? '');
                    if (! is_string($password) || $password === '') {
                        throw new CertificateException('Senha antiga ausente.');
                    }
                    $material = $importer->read($company, $password, (bool) $this->option('import-legacy'));
                    $metadata = $validator->validate($company, $material, migration: true);
                    if ($company->active_digital_certificate_id) {
                        $active = CompanyDigitalCertificate::where('company_id', $company->id)->findOrFail($company->active_digital_certificate_id);
                        $store->load($company, $active);
                        if (! hash_equals($active->fingerprint_sha256, $metadata['fingerprint_sha256'])) {
                            throw new CertificateException('A versão ativa difere da origem antiga. Conferência individual necessária.');
                        }

                        return 'JÁ MIGRADO E VERIFICADO';
                    }
                    if (CompanyDigitalCertificate::where('company_id', $company->id)->whereIn('status', ['pending', 'reconciliation_required'])->exists()) {
                        throw new CertificateException('Existe atualização pendente; confira antes de migrar.');
                    }
                    if ($this->option('dry-run')) {
                        return 'APTO; validade '.$metadata['valid_until'];
                    }
                    $record = $store->stage($company, $material, $metadata, [
                        'legacy_reference' => $company->certificate,
                        'legacy_file_sha256' => hash_file('sha256', $importer->path($company)),
                    ]);
                    $store->activate($company, $record, false);

                    return 'MIGRADO; origem e senha preservadas para limpeza posterior';
                });
                if ($result === false) {
                    throw new CertificateException('Operação concorrente; tente novamente.');
                }
                $this->info('Empresa '.$company->id.': '.$result);
            } catch (\Throwable $e) {
                $failed = true;
                $this->error('Empresa '.$company->id.': '.($e instanceof CertificateException ? $e->getMessage() : 'Falha interna; nenhuma credencial foi exibida.'));
            }
        }
        if ($companies->isEmpty()) {
            $this->warn('Nenhuma referência antiga encontrada para o filtro informado.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
