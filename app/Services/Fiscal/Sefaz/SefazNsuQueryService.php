<?php

namespace App\Services\Fiscal\Sefaz;

use App\Jobs\QuerySefazNsuJob;
use App\Models\Company;
use App\Models\SefazDistributionDocument;
use App\Models\SefazDistributionNsu;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SefazNsuQueryService
{
    public function request(Company $company, string $nsu, User $actor): SefazDistributionNsu
    {
        abort_unless($actor->canAccessTenant($company), 403);
        Gate::forUser($actor)->authorize('update', new SefazDistributionDocument(['company_id' => $company->id]));
        if (preg_match('/^[0-9]{1,15}$/D', $nsu) !== 1 || (int) $nsu === 0) {
            throw ValidationException::withMessages(['nsu' => 'Informe um NSU de 1 a 15 dígitos, maior que zero.']);
        }

        return DB::transaction(function () use ($company, $nsu, $actor) {
            Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $record = SefazDistributionNsu::query()->firstOrCreate([
                'company_id' => $company->id, 'nsu' => str_pad($nsu, 15, '0', STR_PAD_LEFT),
            ]);
            if (in_array($record->query_status, ['queued', 'running'], true)
                && $record->query_requested_at?->gt(now()->subHour())) {
                return $record;
            }
            $record->update(['query_status' => 'queued', 'query_requested_at' => now(), 'requested_by' => $actor->id, 'last_error' => null]);
            QuerySefazNsuJob::dispatch($record->id)->afterCommit();

            return $record;
        });
    }
}
