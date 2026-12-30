<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use App\Services\Fiscal\Certificates\DigitalCertificateStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class PruneDigitalCertificatesCommand extends Command
{
    protected $signature = 'certificates:prune {--days=30} {--dry-run}';

    protected $description = 'Remove material criptográfico substituído/rejeitado após retenção; preserva metadados de auditoria';

    public function handle(DigitalCertificateStore $store): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT);
        if ($days === false || $days < 1) {
            $this->error('Retenção mínima: um dia.');

            return self::FAILURE;
        }
        $failed = false;
        foreach (CompanyDigitalCertificate::whereIn('status', ['replaced', 'failed'])->where('updated_at', '<', now()->subDays($days))->get() as $candidate) {
            try {
                $result = Cache::lock('digital-certificate:'.$candidate->company_id, 1200)->get(function () use ($candidate, $store): bool {
                    $record = $candidate->fresh();
                    $company = Company::findOrFail($record->company_id);
                    if (! in_array($record->status, ['replaced', 'failed'], true) || (int) $company->active_digital_certificate_id === (int) $record->id ||
                        $record->storage_key !== 'digital-certificates/'.$company->id.'/'.$record->uuid.'.enc') {
                        throw new \RuntimeException;
                    }
                    if (! $this->option('dry-run')) {
                        if (! Storage::disk('r2')->delete($record->storage_key)) {
                            throw new \RuntimeException;
                        }
                        $record->update(['encrypted_data_key' => '', 'status' => 'pruned']);
                        $store->audit($record, 'material_pruned');
                    }
                    $this->info('Certificado '.$record->id.': '.($this->option('dry-run') ? 'APTO' : 'MATERIAL REMOVIDO'));

                    return true;
                });
                if (! $result) {
                    throw new \RuntimeException;
                }
            } catch (\Throwable) {
                $failed = true;
                $this->error('Certificado '.$candidate->id.': limpeza não confirmada.');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
