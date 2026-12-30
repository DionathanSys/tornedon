<?php

namespace App\Services\Fiscal\Sefaz;

use RuntimeException;

class SefazMtlsTransport
{
    public function send(string $endpoint, string $xml, string $certificate, #[\SensitiveParameter] string $key, string $contentType, ?string $soapAction = null): string
    {
        if (! defined('CURLOPT_SSLCERT_BLOB') || ! defined('CURLOPT_SSLKEY_BLOB')) {
            throw new RuntimeException('O servidor precisa de suporte cURL a certificados TLS em memória.');
        }
        $curl = curl_init($endpoint);
        if ($curl === false) {
            throw new RuntimeException('Não foi possível iniciar a comunicação com a SEFAZ.');
        }
        try {
            $headers = ['Content-Type: '.$contentType, 'Content-Length: '.strlen($xml)];
            if ($soapAction !== null) {
                $headers[] = 'SOAPAction: "'.$soapAction.'"';
            }
            curl_setopt_array($curl, [
                CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $xml,
                CURLOPT_SSLCERT_BLOB => $certificate, CURLOPT_SSLCERTTYPE => 'PEM',
                CURLOPT_SSLKEY_BLOB => $key, CURLOPT_SSLKEYTYPE => 'PEM',
                CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            ]);
            $response = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($response === false) {
                throw new RuntimeException('Falha técnica na conexão TLS com a SEFAZ (código '.curl_errno($curl).').');
            }
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException('A SEFAZ respondeu com HTTP '.$status.'.');
            }

            return $response;
        } finally {
            curl_close($curl);
        }
    }
}
