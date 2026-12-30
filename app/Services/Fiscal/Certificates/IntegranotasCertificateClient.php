<?php

namespace App\Services\Fiscal\Certificates;

use App\Services\Fiscal\IntegranotasRateLimiter;
use Illuminate\Support\Facades\Http;

class IntegranotasCertificateClient
{
    public function metadata(int $environment, #[\SensitiveParameter] string $token): array
    {
        $url = match ($environment) {
            1 => 'https://api.integranotas.com.br/v1/certificado',
            2 => 'https://hom-api.integranotas.com.br/v1/certificado',
            default => throw new CertificateException('Ambiente IntegraNotas inválido.'),
        };
        try {
            return app(IntegranotasRateLimiter::class)->run($token, 'default', null, function () use ($url, $token, $environment): array {
                $response = Http::withOptions(['verify' => true, 'allow_redirects' => false, 'debug' => false])
                    ->connectTimeout(15)->timeout(30)->acceptJson()->withHeaders(['Authorization' => $token])->get($url);
                $validity = $response->json('validade');
                if ($response->status() !== 200 || $response->json('sucesso') !== true || (int) $response->json('codigo') !== 200 ||
                    ! is_string($validity) || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $validity)) {
                    throw new CertificateException('Certificado remoto não confirmado. Confira o token e o painel da IntegraNotas.');
                }

                // The documented endpoint supplies validity, NOT a fingerprint or private material.
                return ['environment' => $environment, 'valid_until' => $validity];
            });
        } catch (\Throwable) {
            throw new CertificateException('Não foi possível confirmar os metadados do certificado na IntegraNotas.');
        }
    }

    public function upload(int $environment, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $pfx, #[\SensitiveParameter] string $password): bool
    {
        $url = match ($environment) {
            1 => 'https://api.integranotas.com.br/v1/certificado',
            2 => 'https://hom-api.integranotas.com.br/v1/certificado',
            default => throw new CertificateException('Ambiente IntegraNotas inválido.'),
        };
        // Never throw a Laravel RequestException: it can include request/response bodies.
        try {
            return app(IntegranotasRateLimiter::class)->run($token, 'default', null, function () use ($url, $token, $pfx, $password): bool {
                $response = Http::withOptions(['verify' => true, 'allow_redirects' => false, 'debug' => false])
                    ->connectTimeout(15)->timeout(60)->acceptJson()
                    ->withHeaders(['Authorization' => $token])
                    ->post($url, ['certificado' => base64_encode($pfx), 'senha' => $password]);

                if ($response->status() !== 200 || ! is_bool($response->json('sucesso'))) {
                    throw new CertificateException('Resultado da IntegraNotas incerto. Utilize a retomada da atualização.');
                }
                if ($response->json('sucesso') === false) {
                    return false;
                }
                if ((int) $response->json('codigo') !== 200) {
                    throw new CertificateException('Resposta da IntegraNotas não confirmada. Utilize a retomada da atualização.');
                }

                return true;
            });
        } catch (\Throwable) {
            throw new CertificateException('Não foi possível confirmar a atualização na IntegraNotas. A versão pendente foi preservada para retomada.');
        }
    }
}
