<?php

namespace App\Services\Financial\Banking\Providers;

use App\Models\IntegraBancosIntegration;
use App\Models\IntegraBancosIssuer;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class IntegraBancosApiClient
{
    public function request(IntegraBancosIntegration $integration, string $method, string $path, array $payload = [], ?IntegraBancosIssuer $issuer = null): array
    {
        $tokens = app(IntegraBancosTokenManager::class);
        $token = $tokens->token($integration);
        $base = $integration->environment === 'production' ? 'https://api.integrabancos.com.br' : 'https://hom-api.integrabancos.com.br';
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $request = Http::acceptJson()->asJson()->withToken($token)->connectTimeout(10)->timeout(60);
            if ($issuer) {
                $key = $issuer->fresh()->credentials['x_api_key'] ?? null;
                if (blank($key)) {
                    throw ValidationException::withMessages(['integration' => 'Cadastre ou vincule o emitente no Management antes de enviar credenciais.']);
                }
                $request = $request->withHeaders(['x-api-key' => $key]);
            }
            $response = $request->send($method, $base.'/api/v1/'.$path, ['json' => $payload]);
            $body = $response->json();
            if (($response->status() === 401 || (string) ($body['codigo'] ?? '') === '23') && $attempt === 0) {
                $token = $tokens->token($integration, $token);

                continue;
            }
            if ($response->serverError() || ! is_array($body) || ! array_key_exists('sucesso', $body)
                || in_array((string) ($body['codigo'] ?? ''), ['3', '17'], true)) {
                throw new IntegraBancosUncertainOperationException('Não foi possível confirmar o resultado da operação na Integra Bancos.');
            }
            if (! $response->successful() || ! is_array($body) || ($body['sucesso'] ?? false) !== true) {
                // Provider messages can echo submitted secrets. Keep only the public result code.
                throw ValidationException::withMessages(['integration' => 'A Integra Bancos rejeitou a operação (HTTP '.$response->status().', código '.(is_numeric($body['codigo'] ?? null) ? (int) $body['codigo'] : 'indisponível').').']);
            }

            return $body;
        }

        throw new IntegraBancosAuthenticationException('Não foi possível autenticar na Integra Bancos.');
    }
}
