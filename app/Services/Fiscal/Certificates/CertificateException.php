<?php

namespace App\Services\Fiscal\Certificates;

use RuntimeException;

// Messages are safe for UI/logs. Never attach transport/OpenSSL exceptions containing secrets.
class CertificateException extends RuntimeException {}
