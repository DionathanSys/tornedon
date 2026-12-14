<?php

namespace App\Services\Financial\Banking\Providers;

use IntegraBancos\SdkPHP\Boleto;

class IntegraBancosBoleto extends Boleto
{
    public function __construct(array $config = [], $debug = false)
    {
        parent::__construct($config, $debug);
        $this->services = new IntegraBancosHttpServices($config['is_production'] ?? false);
    }
}
