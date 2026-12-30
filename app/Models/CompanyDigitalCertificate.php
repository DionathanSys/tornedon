<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyDigitalCertificate extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['storage_key', 'encrypted_data_key', 'token_hash', 'legacy_reference', 'legacy_file_sha256'];

    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_datetime',
            'valid_until' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime',
            'integranotas_synced_at' => 'immutable_datetime',
            'integranotas_environment' => 'integer',
        ];
    }
}
