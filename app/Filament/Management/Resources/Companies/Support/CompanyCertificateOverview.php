<?php

namespace App\Filament\Management\Resources\Companies\Support;

use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use Illuminate\Database\Eloquent\Builder;

class CompanyCertificateOverview
{
    public const EXPIRING_DAYS = 60;

    public static function labels(): array
    {
        return [
            'missing' => 'Sem certificado ativo',
            'expired' => 'Vencido',
            'future' => 'Ainda não válido',
            'expiring' => 'Vence em até 60 dias',
            'valid' => 'Válido',
        ];
    }

    public static function status(Company $company): string
    {
        $certificate = $company->activeDigitalCertificate;
        if (! $certificate) {
            return 'missing';
        }
        if ($certificate->valid_until->lte(now())) {
            return 'expired';
        }
        if ($certificate->valid_from->gt(now())) {
            return 'future';
        }

        return $certificate->valid_until->lte(now()->addDays(self::EXPIRING_DAYS)) ? 'expiring' : 'valid';
    }

    public static function color(string $status): string
    {
        return match ($status) {
            'valid' => 'success',
            'expired' => 'danger',
            'expiring', 'future' => 'warning',
            default => 'gray',
        };
    }

    public static function lifecycleLabel(?CompanyDigitalCertificate $certificate): string
    {
        return match ($certificate?->status) {
            'pending' => 'Envio pendente',
            'reconciliation_required' => 'Resultado remoto incerto',
            'active' => 'Ativo',
            'replaced' => 'Substituído',
            'failed' => 'Rejeitado',
            'pruned' => 'Material removido',
            default => 'Sem registro',
        };
    }

    public static function pendingLabel(Company $company): string
    {
        return $company->pendingDigitalCertificate ? self::lifecycleLabel($company->pendingDigitalCertificate) : 'Sem pendências';
    }

    public static function synchronization(Company $company): string
    {
        $certificate = $company->activeDigitalCertificate;
        if (! $certificate?->integranotas_synced_at) {
            return 'Sem registro de envio confirmado. A migração para o R2 não envia o certificado à IntegraNotas.';
        }
        $environment = match ($certificate->integranotas_environment) {
            1 => 'Produção',
            2 => 'Homologação',
            default => 'Ambiente não identificado',
        };

        return $environment.' — envio confirmado em '.$certificate->integranotas_synced_at->format('d/m/Y H:i').'.';
    }

    public static function applyFilter(Builder $query, ?string $status): Builder
    {
        if ($status === 'pending') {
            return $query->whereHas('pendingDigitalCertificate');
        }
        if ($status === 'missing') {
            return $query->whereDoesntHave('activeDigitalCertificate');
        }
        if (! array_key_exists((string) $status, self::labels())) {
            return $query;
        }

        return $query->whereHas('activeDigitalCertificate', function (Builder $certificate) use ($status): void {
            match ($status) {
                'expired' => $certificate->where('valid_until', '<=', now()),
                'future' => $certificate->where('valid_until', '>', now())->where('valid_from', '>', now()),
                'expiring' => $certificate->where('valid_from', '<=', now())
                    ->where('valid_until', '>', now())->where('valid_until', '<=', now()->addDays(self::EXPIRING_DAYS)),
                'valid' => $certificate->where('valid_from', '<=', now())
                    ->where('valid_until', '>', now()->addDays(self::EXPIRING_DAYS)),
            };
        });
    }
}
