<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class BankAccountConnection extends Model
{
    protected $attributes = ['environment' => 'production', 'status' => 'active'];

    protected $hidden = ['credentials'];

    protected $fillable = [
        'company_id',
        'integra_bancos_issuer_id',
        'financial_account_id',
        'bank_id',
        'billing_provider_id',
        'environment',
        'credentials',
        'settings',
        'status',
        'last_success_at',
        'last_error_at',
        'last_error',
    ];

    protected $casts = [
        'credentials' => 'encrypted:array',
        'settings' => 'array',
        'last_success_at' => 'datetime',
        'last_error_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $connection): void {
            if ($connection->exists && $connection->getOriginal('integra_bancos_issuer_id') && $connection->isDirty('integra_bancos_issuer_id')) {
                throw ValidationException::withMessages(['integra_bancos_issuer_id' => 'O emitente de uma conexão vinculada não pode ser substituído.']);
            }
            if ($connection->isDirty(['company_id', 'bank_id', 'environment']) && self::query()->where('company_id', $connection->company_id)
                ->where('bank_id', $connection->bank_id)->where('environment', $connection->environment)
                ->when($connection->exists, fn ($query) => $query->whereKeyNot($connection->id))->exists()) {
                throw ValidationException::withMessages(['bank_id' => 'Este banco já está cadastrado para a empresa e ambiente.']);
            }
            if ($connection->integra_bancos_issuer_id) {
                $issuer = IntegraBancosIssuer::with('integration')->findOrFail($connection->integra_bancos_issuer_id);
                if ((int) $issuer->company_id !== (int) $connection->company_id || $issuer->integration->environment !== $connection->environment) {
                    throw ValidationException::withMessages(['integra_bancos_issuer_id' => 'O emitente deve pertencer à mesma empresa e ambiente da conexão.']);
                }
            }
            if ($connection->isDirty(['company_id', 'financial_account_id']) && ! FinancialAccount::query()->whereKey($connection->financial_account_id)->where('company_id', $connection->company_id)->exists()) {
                throw ValidationException::withMessages(['financial_account_id' => 'A conta financeira deve pertencer à empresa da conexão.']);
            }
            if (! $connection->exists || ! $connection->isDirty(['company_id', 'bank_id', 'environment', 'billing_provider_id'])) {
                return;
            }
            $used = fn ($query) => $query->whereNotNull('request_sent_at')->orWhereNotIn('status', ['pending_registration', 'registration_failed']);
            if ($connection->bankSlips()->where($used)->exists() || $connection->pixCharges()->where($used)->exists()) {
                throw ValidationException::withMessages([
                    'connection' => ['Empresa, banco, ambiente e provedor de uma conexão utilizada não podem ser alterados. Cadastre uma nova conexão.'],
                ]);
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(IntegraBancosIssuer::class, 'integra_bancos_issuer_id');
    }

    public function providerCredentials(): array
    {
        if (! $this->integra_bancos_issuer_id) {
            return (array) $this->credentials;
        }

        $issuer = $this->issuer()->with('integration')->firstOrFail();

        return [
            'x_api_key' => $issuer->credentials['x_api_key'] ?? null,
            'secret_key' => $issuer->integration->credentials['secret_key'] ?? null,
            'webhook_token' => $issuer->credentials['webhook_token'] ?? null,
        ];
    }

    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class);
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class);
    }

    public function billingProvider(): BelongsTo
    {
        return $this->belongsTo(BillingProvider::class);
    }

    public function bankSlips(): HasMany
    {
        return $this->hasMany(BankSlip::class);
    }

    public function pixCharges(): HasMany
    {
        return $this->hasMany(PixCharge::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }
}
