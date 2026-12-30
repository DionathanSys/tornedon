<?php

namespace App\Console\Commands;

use App\Jobs\SyncSefazDistributionCompanyJob;
use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use App\Models\CompanyPreference;
use App\Services\Fiscal\Sefaz\SefazDfeSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class DispatchSefazDfeSyncCommand extends Command
{
    protected $signature = 'sefaz:dfe-sync-dispatch';

    protected $description = 'Despacha a sincronização assíncrona de DF-e recebidos por empresa.';

    public function handle(): int
    {
        $companies = Company::query()
            ->where('is_active', true)
            ->whereNotNull('document_number')
            ->whereNotNull('active_digital_certificate_id')
            ->get();

        $dispatched = 0;

        foreach ($companies as $company) {
            Log::info('Company: '.$company->name, [
                'isEligible' => $this->isEligible($company),
                'lastStatusCode' => CompanyPreference::get(SefazDfeSyncService::LAST_STATUS_CODE_KEY, $company->id),
                'lastRunAt' => CompanyPreference::get(SefazDfeSyncService::LAST_RUN_AT_KEY, $company->id),
            ]);
            if (! $this->isEligible($company)) {
                continue;
            }

            SyncSefazDistributionCompanyJob::dispatch($company->id);
            $dispatched++;
        }

        $this->info("Jobs de sincronização DF-e despachados: {$dispatched}");

        return self::SUCCESS;
    }

    private function isEligible(Company $company): bool
    {
        if (! config('digital-certificates.enabled') || ! CompanyDigitalCertificate::where('company_id', $company->id)
            ->whereKey($company->active_digital_certificate_id)->where('status', 'active')
            ->where('valid_from', '<=', now())->where('valid_until', '>', now())->exists()) {
            return false;
        }

        $lastRunAt = CompanyPreference::get(SefazDfeSyncService::LAST_RUN_AT_KEY, $company->id);
        if (is_array($lastRunAt)) {
            $lastRunAt = $lastRunAt['value'] ?? null;
        }

        if (! is_string($lastRunAt) || trim($lastRunAt) === '') {
            return true;
        }

        try {
            return CarbonImmutable::parse($lastRunAt)->lte(now()->subMinutes($this->resolveCooldownMinutes($company)));
        } catch (\Throwable) {
            return true;
        }
    }

    private function resolveCooldownMinutes(Company $company): int
    {
        $lastStatusCode = CompanyPreference::get(SefazDfeSyncService::LAST_STATUS_CODE_KEY, $company->id);
        if (is_array($lastStatusCode)) {
            $lastStatusCode = $lastStatusCode['value'] ?? null;
        }

        return in_array((string) $lastStatusCode, ['137', '656'], true) ? 70 : 1;
    }
}
