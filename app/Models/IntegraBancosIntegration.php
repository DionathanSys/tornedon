<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class IntegraBancosIntegration extends Model
{
    protected $fillable = ['environment', 'credentials'];

    protected $hidden = ['credentials'];

    protected $casts = ['credentials' => 'encrypted:array'];

    protected static function booted(): void
    {
        static::saving(function (self $integration): void {
            if ($integration->exists && $integration->isDirty('environment')) {
                throw ValidationException::withMessages(['environment' => 'Cadastre outra integração para outro ambiente.']);
            }
            if (! $integration->exists || ! $integration->isDirty('credentials')) {
                return;
            }
            $old = (array) $integration->getOriginal('credentials');
            $new = (array) $integration->credentials;
            foreach (['client_id', 'client_secret', 'username', 'password'] as $field) {
                if (($old[$field] ?? null) !== ($new[$field] ?? null)) {
                    unset($new['access_token'], $new['refresh_token'], $new['access_token_expires_at']);
                    $integration->credentials = $new;
                    break;
                }
            }
        });
    }

    public function issuers(): HasMany
    {
        return $this->hasMany(IntegraBancosIssuer::class);
    }
}
