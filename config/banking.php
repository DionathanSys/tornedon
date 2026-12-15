<?php

use App\Services\Financial\Banking\Providers\IntegraBancosProvider;

return [
    'bank_slip_entitlement' => 'bank_slip_issuance',
    'default_auto_issuance' => false,
    'cancel_on_invoice_cancellation' => false,
    'recovery' => [
        'enabled' => env('BANK_SLIP_RECOVERY_ENABLED', true),
        'batch_size' => 100,
        'dispatch_lease_seconds' => 900,
        'lock_release_seconds' => 60,
        'queries_per_connection_per_minute' => 10,
    ],
    'providers' => [
        'integrabancos' => [
            'class' => IntegraBancosProvider::class,
            'base_url' => env('INTEGRABANCOS_BASE_URL'),
        ],
    ],
];
