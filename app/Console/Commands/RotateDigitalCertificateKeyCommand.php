<?php

namespace App\Console\Commands;

use App\Models\CompanyDigitalCertificate;
use App\Services\Fiscal\Certificates\DigitalCertificateEncryption;
use App\Services\Fiscal\Certificates\DigitalCertificateStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RotateDigitalCertificateKeyCommand extends Command
{
    protected $signature = 'certificates:rotate-key {--to= : Versão de destino configurada} {--dry-run}';

    protected $description = 'Rotaciona a proteção das chaves individuais sem expor/regravar o material privado no R2';

    public function handle(DigitalCertificateEncryption $crypto, DigitalCertificateStore $store): int
    {
        $to = (string) $this->option('to');
        if (! array_key_exists($to, config('digital-certificates.keys', []))) {
            $this->error('Informe uma versão de chave configurada com --to.');

            return self::FAILURE;
        }
        $failed = false;
        foreach (CompanyDigitalCertificate::where('encrypted_data_key', '!=', '')->where('key_version', '!=', $to)->get() as $candidate) {
            try {
                $result = Cache::lock('digital-certificate:'.$candidate->company_id, 1200)->get(function () use ($candidate, $crypto, $store, $to): bool {
                    DB::transaction(function () use ($candidate, $crypto, $store, $to): void {
                        $record = CompanyDigitalCertificate::lockForUpdate()->findOrFail($candidate->id);
                        if ($record->encrypted_data_key === '' || $record->key_version === $to) {
                            return;
                        }
                        $wrapped = $crypto->rewrap($record->encrypted_data_key, $record->key_version, $to, $record->company_id.':'.$record->uuid);
                        if (! $this->option('dry-run')) {
                            $record->update(['encrypted_data_key' => $wrapped, 'key_version' => $to]);
                            $store->audit($record, 'key_rewrapped');
                        }
                    });

                    return true;
                });
                if (! $result) {
                    throw new \RuntimeException;
                }
                $this->info('Certificado '.$candidate->id.': '.($this->option('dry-run') ? 'APTO' : 'ROTACIONADO'));
            } catch (\Throwable) {
                $failed = true;
                $this->error('Certificado '.$candidate->id.': rotação não concluída; preserve as chaves anteriores.');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
