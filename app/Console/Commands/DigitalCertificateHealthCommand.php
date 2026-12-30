<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use App\Services\Fiscal\Certificates\DigitalCertificateEncryption;
use App\Services\Fiscal\Certificates\DigitalCertificateStore;
use App\Services\Fiscal\Certificates\DigitalCertificateValidator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DigitalCertificateHealthCommand extends Command
{
    protected $signature = 'certificates:health {--storage : Grava, lê e exclui somente um objeto aleatório de diagnóstico no R2}';

    protected $description = 'Verifica pré-requisitos e versões ativas sem exibir credenciais';

    public function handle(): int
    {
        $failed = false;
        $checks = [
            'PHP cURL BLOB' => defined('CURLOPT_SSLCERT_BLOB') && defined('CURLOPT_SSLKEY_BLOB'),
            'Sodium' => function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt'),
            'ICP-Brasil roots' => is_readable((string) config('digital-certificates.ca_bundle')),
            'R2 HTTPS' => str_starts_with((string) config('filesystems.disks.r2.endpoint'), 'https://'),
            'Uploads privados' => config('livewire.temporary_file_upload.disk') === 'private-uploads',
            'APP_DEBUG desabilitado' => ! config('app.debug'),
            'APP_ENV production' => app()->environment('production'),
        ];
        foreach ($checks as $name => $ok) {
            $this->line($name.': '.($ok ? 'OK' : 'FALHA'));
            $failed = $failed || ! $ok;
        }
        try {
            $crypto = app(DigitalCertificateEncryption::class);
            $envelope = $crypto->encrypt(['diagnostic' => true], 'diagnostic');
            $crypto->decrypt($envelope['payload'], $envelope['encrypted_data_key'], $envelope['key_version'], 'diagnostic');
            $this->info('Criptografia: OK');
        } catch (\Throwable) {
            $this->error('Criptografia: FALHA (confira a chave dedicada)');
            $failed = true;
        }
        if ($this->option('storage')) {
            $path = 'digital-certificates/diagnostics/'.Str::uuid().'.enc';
            try {
                $value = bin2hex(random_bytes(32));
                $disk = Storage::disk('r2');
                if (! $disk->put($path, $value, ['visibility' => 'private']) || $disk->get($path) !== $value || ! $disk->delete($path)) {
                    throw new \RuntimeException;
                }
                $this->info('R2 escrita/leitura/exclusão: OK');
            } catch (\Throwable) {
                $failed = true;
                $this->error('R2: FALHA. Confira credenciais e permissões.');
            } finally {
                try {
                    Storage::disk('r2')->delete($path);
                } catch (\Throwable) {
                    $this->warn('Limpeza do objeto de diagnóstico não confirmada.');
                }
            }
        }
        foreach (Company::whereNotNull('active_digital_certificate_id')->orWhereNotNull('certificate')->get() as $company) {
            try {
                $record = CompanyDigitalCertificate::where('company_id', $company->id)->where('status', 'active')->findOrFail($company->active_digital_certificate_id);
                $material = app(DigitalCertificateStore::class)->load($company, $record);
                app(DigitalCertificateValidator::class)->validate($company, $material, migration: true);
                if ($record->valid_until->isPast()) {
                    throw new \RuntimeException;
                }
                $this->info('Empresa '.$company->id.': R2 verificado; validade '.$record->valid_until->format('Y-m-d'));
            } catch (\Throwable) {
                $failed = true;
                $this->error('Empresa '.$company->id.': versão ativa ausente ou não validada.');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
