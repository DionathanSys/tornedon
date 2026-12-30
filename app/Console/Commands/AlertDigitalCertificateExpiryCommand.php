<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use App\Services\Access\CompanyAuthorization;
use App\Services\Fiscal\Certificates\DigitalCertificateStore;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AlertDigitalCertificateExpiryCommand extends Command
{
    protected $signature = 'certificates:alert-expiry';

    protected $description = 'Notifica responsáveis uma vez por faixa de vencimento do certificado';

    public function handle(CompanyAuthorization $access): int
    {
        if (! config('digital-certificates.enabled')) {
            return self::SUCCESS;
        }
        foreach (Company::where('is_active', true)->whereNotNull('active_digital_certificate_id')->get() as $company) {
            Cache::lock('digital-certificate:'.$company->id, 1200)->get(function () use ($company, $access): void {
                $record = CompanyDigitalCertificate::where('company_id', $company->id)->where('status', 'active')->find($company->active_digital_certificate_id);
                if (! $record) {
                    return;
                }
                $days = (int) ceil((strtotime($record->valid_until->toIso8601String()) - time()) / 86400);
                $threshold = null;
                foreach ([0, 7, 15, 30, 60] as $limit) {
                    if ($days <= $limit) {
                        $threshold = $limit;
                        break;
                    }
                }
                if ($threshold === null || DB::table('digital_certificate_events')->where('certificate_id', $record->id)->where('event', 'expiry_'.$threshold)->exists()) {
                    return;
                }
                $recipients = $company->users()->wherePivot('is_active', true)->get()->filter(fn ($user) => $user->isActive() && (
                    ($access->membership($user, $company)?->access_mode === 'legacy' && $access->membership($user, $company)?->role === 'owner') ||
                    $access->allows($user, $company, 'digital_certificate.update')
                ));
                if ($recipients->isEmpty()) {
                    return;
                }
                Notification::make()->title('Certificado digital — empresa #'.$company->id)
                    ->body($days <= 0 ? 'Certificado vencido. Atualize em Identidade da Empresa.' : 'Renove o certificado: validade até '.$record->valid_until->format('d/m/Y').'.')
                    ->warning()->sendToDatabase($recipients);
                app(DigitalCertificateStore::class)->audit($record, 'expiry_'.$threshold);
            });
        }

        return self::SUCCESS;
    }
}
