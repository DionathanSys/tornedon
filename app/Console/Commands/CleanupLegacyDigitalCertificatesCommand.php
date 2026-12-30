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
use Illuminate\Support\Facades\DB;

class CleanupLegacyDigitalCertificatesCommand extends Command
{
    protected $signature = 'certificates:cleanup-legacy {--company=} {--dry-run}';

    protected $description = 'Remove origens e senhas somente após verificar a versão ativa no R2';

    public function handle(DigitalCertificateStore $store, LegacyCertificateImporter $importer): int
    {
        if (! config('digital-certificates.enabled')) {
            $this->error('Ative e valide operacionalmente a nova gestão antes da limpeza.');

            return self::FAILURE;
        }
        $failed = false;
        foreach (Company::whereNotNull('certificate')->where('certificate', '!=', '')
            ->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))->get() as $company) {
            try {
                $ok = Cache::lock('digital-certificate:'.$company->id, 1200)->get(function () use ($company, $store, $importer) {
                    $company = $company->fresh();
                    $record = CompanyDigitalCertificate::where('company_id', $company->id)->where('status', 'active')->find($company->active_digital_certificate_id);
                    if (! $record || $record->valid_until->isPast()) {
                        throw new CertificateException('Sem versão ativa válida; limpeza bloqueada.');
                    }
                    app(DigitalCertificateValidator::class)->validate($company, $store->load($company, $record), migration: true);
                    $migrated = CompanyDigitalCertificate::where('company_id', $company->id)->where('legacy_reference', $company->certificate)->latest('id')->first();
                    if (! $migrated) {
                        throw new CertificateException('A origem não possui registro de migração.');
                    }
                    $path = null;
                    $started = DB::table('digital_certificate_events')->where('certificate_id', $migrated->id)->where('event', 'legacy_cleanup_started')->exists();
                    try {
                        $path = $importer->path($company);
                        if (! $migrated->legacy_file_sha256 || ! hash_equals($migrated->legacy_file_sha256, hash_file('sha256', $path))) {
                            throw new CertificateException('O arquivo antigo foi alterado após a migração; limpeza bloqueada.');
                        }
                    } catch (CertificateException $e) {
                        $candidate = storage_path('app/private/'.$migrated->legacy_reference);
                        if (! $started || file_exists($candidate) || is_link($candidate)) {
                            throw $e;
                        }
                    }
                    if (! $this->option('dry-run')) {
                        $store->audit($migrated, 'legacy_cleanup_started');
                        if ($path !== null && ! unlink($path)) {
                            throw new CertificateException('Falha ao remover arquivo antigo.');
                        }
                        DB::transaction(function () use ($company, $record, $store) {
                            CompanyPreference::where('company_id', $company->id)->where('key', 'sefaz.a1_password')->delete();
                            $company->forceFill(['certificate' => null])->save();
                            $store->audit($record, 'legacy_cleaned');
                        });
                        Cache::forget('company_preference_'.$company->id.'_sefaz.a1_password');
                    }

                    return true;
                });
                if (! $ok) {
                    throw new CertificateException('Operação concorrente.');
                }
                $this->info('Empresa '.$company->id.': '.($this->option('dry-run') ? 'APTA PARA LIMPEZA' : 'LIMPA'));
            } catch (\Throwable $e) {
                $failed = true;
                $this->error('Empresa '.$company->id.': '.($e instanceof CertificateException ? $e->getMessage() : 'Falha interna na limpeza.'));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
