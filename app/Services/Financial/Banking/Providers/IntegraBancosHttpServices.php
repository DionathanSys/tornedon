<?php

namespace App\Services\Financial\Banking\Providers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use IntegraBancos\SdkPHP\Services;

/** Keep SDK payload building while validating TLS in both environments. */
class IntegraBancosHttpServices extends Services
{
    public function request($method, $endpoint, $body = [], $headers = [])
    {
        $parsed = [];
        foreach ($headers as $header) {
            [$name, $value] = explode(':', $header, 2);
            $parsed[$name] = trim($value);
        }
        try {
            $response = Http::withHeaders($parsed)->connectTimeout(10)->timeout($this->timeout)
                ->send($method, $this->base_uri.$this->version.$endpoint, $body !== [] ? ['json' => $body] : []);
        } catch (ConnectionException) {
            throw new \RuntimeException('Falha de comunicação com a Integra Bancos; resultado da operação não confirmado.');
        }
        $data = $response->json();
        if (! is_array($data)) {
            throw new \RuntimeException('Resposta inválida da Integra Bancos (HTTP '.$response->status().').');
        }
        $data['_http_status'] = $response->status();

        return (object) $data;
    }
}
