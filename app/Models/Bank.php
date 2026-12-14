<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bank extends Model
{
    protected $fillable = [
        'code',
        'name',
        'is_active',
        'metadata',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'metadata' => 'array',
    ];

    public function connections(): HasMany
    {
        return $this->hasMany(BankAccountConnection::class);
    }

    public function supportsIntegraBancosCredentials(?string $modality = null): bool
    {
        $contract = data_get($this->metadata, 'integrabancos', []);
        if (! ctype_digit((string) $this->code) || ! $this->is_active || ! ($contract['enabled'] ?? false) || ! ($contract['available'] ?? false)
            || (int) ($contract['provider_code'] ?? -1) !== (int) $this->code) {
            return false;
        }
        if ($modality === null) {
            return $this->supportsIntegraBancosCredentials('boleto') || $this->supportsIntegraBancosCredentials('pix');
        }

        return ! empty($this->integraBancosAuthSchema($modality)['properties']['autenticacao']['properties']);
    }

    public function integraBancosAuthSchema(string $modality): array
    {
        return (array) data_get($this->metadata, 'integrabancos.auth_overrides.'.$modality,
            data_get($this->metadata, 'integrabancos.auth_schemas.'.$modality, []));
    }

    protected function displayName(): Attribute
    {
        return Attribute::make(
            get: fn (): string => trim("{$this->code} - {$this->name}", ' -'),
        );
    }
}
