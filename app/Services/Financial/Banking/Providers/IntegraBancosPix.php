<?php

namespace App\Services\Financial\Banking\Providers;

use IntegraBancos\SdkPHP\Pix;

class IntegraBancosPix extends Pix
{
    public function __construct(array $config = [], $debug = false)
    {
        parent::__construct($config, $debug);
        $this->services = new IntegraBancosHttpServices($config['is_production'] ?? false);
    }
}
