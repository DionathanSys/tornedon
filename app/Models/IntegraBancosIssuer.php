<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IntegraBancosIssuer extends Model
{
    protected $fillable = ['company_id', 'integra_bancos_integration_id', 'registration', 'credentials', 'status', 'registered_at'];

    protected $hidden = ['credentials'];

    protected $casts = ['registration' => 'array', 'credentials' => 'encrypted:array', 'registered_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $issuer): void {
            $credentials = (array) $issuer->credentials;
            $credentials['webhook_token'] ??= Str::random(64);
            $issuer->credentials = $credentials;
        });
        static::updating(function (self $issuer): void {
            if ($issuer->isDirty(['company_id', 'integra_bancos_integration_id'])) {
                throw ValidationException::withMessages(['company_id' => 'Empresa e integração do emitente não podem ser alteradas.']);
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(IntegraBancosIntegration::class, 'integra_bancos_integration_id');
    }

    public function connections(): HasMany
    {
        return $this->hasMany(BankAccountConnection::class, 'integra_bancos_issuer_id');
    }
}
