<?php

namespace App\Services\Financial\Banking\Providers;

use Illuminate\Support\Facades\Http;

class IntegraBancosOAuthClient
{
    public function request(array $credentials, ?string $refreshToken, bool $production): array
    {
        $required = $refreshToken ? [] : [
            'client_id' => 'Client ID',
            'client_secret' => 'Client Secret',
        ];

        if (empty($refreshToken)) {
            $required += [
                'username' => 'Usuário OAuth',
                'password' => 'Senha OAuth',
            ];
        }

        $missing = [];

        foreach ($required as $key => $label) {
            if (empty($credentials[$key]) || trim((string) $credentials[$key]) === '') {
                $missing[] = $label;
            }
        }

        if ($missing !== []) {
            throw new \InvalidArgumentException('Preencha os campos OAuth da conexão bancária: '.implode(', ', $missing).'.');
        }

        $payload = $refreshToken
            ? ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]
            : ['grant_type' => 'password', ...array_intersect_key($credentials, array_flip(['client_id', 'client_secret', 'username', 'password']))];
        $base = $production ? 'https://api.integrabancos.com.br' : 'https://hom-api.integrabancos.com.br';
        $response = Http::acceptJson()->asJson()->connectTimeout(10)->timeout(60)
            ->post($base.'/api/v1/oauth/token', $payload);
        $result = $response->json();
        if (! is_array($result)) {
            throw new IntegraBancosAuthenticationException('Resposta OAuth inválida (HTTP '.$response->status().').');
        }

        return $result;
    }
}
