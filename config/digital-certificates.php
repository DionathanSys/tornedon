<?php

return [
    // Cutover is explicit: deploy the schema/importer, migrate, then enable operations.
    'enabled' => env('DIGITAL_CERTIFICATES_ENABLED', false),
    'key_version' => env('DIGITAL_CERTIFICATE_KEY_VERSION', 'v1'),
    'keys' => [
        'v1' => env('DIGITAL_CERTIFICATE_ENCRYPTION_KEY'),
        'v2' => env('DIGITAL_CERTIFICATE_ENCRYPTION_KEY_V2'),
    ],
    // PEM bundle containing ONLY trusted ICP-Brasil roots; provision outside the repository.
    'ca_bundle' => env('DIGITAL_CERTIFICATE_CA_BUNDLE'),
];
