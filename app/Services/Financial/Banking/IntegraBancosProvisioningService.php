<?php

namespace App\Services\Financial\Banking;

use App\Models\BankAccountConnection;
use App\Models\IntegraBancosIssuer;
use App\Services\Financial\Banking\Providers\IntegraBancosApiClient;
use App\Services\Financial\Banking\Providers\IntegraBancosUncertainOperationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use IntegraBancos\SdkPHP\Crypto;

class IntegraBancosProvisioningService
{
    public function __construct(private readonly IntegraBancosApiClient $client) {}

    public function register(IntegraBancosIssuer $issuer): void
    {
        Cache::lock('integrabancos-issuer:'.$issuer->id, 150)->block(10, function () use ($issuer): void {
            $issuer->refresh();
            if (filled($issuer->credentials['x_api_key'] ?? null) || in_array($issuer->status, ['registering', 'uncertain'], true)) {
                throw ValidationException::withMessages(['integration' => 'Este emitente já está vinculado ou tem cadastro de resultado incerto. Confira no provedor e vincule a chave existente.']);
            }
            $payload = $this->registration($issuer);
            $issuer->update(['status' => 'registering']);
            try {
                $response = $this->client->request($issuer->integration, 'POST', 'emitente', $payload);
            } catch (ValidationException $exception) {
                $issuer->update(['status' => 'rejected']);
                throw $exception;
            } catch (\Throwable) {
                $issuer->update(['status' => 'uncertain']);
                throw ValidationException::withMessages(['integration' => 'Não foi possível confirmar o cadastro. Confira o emitente no provedor antes de tentar novamente.']);
            }
            if (! is_string($response['token'] ?? null) || blank($response['token'])) {
                $issuer->update(['status' => 'uncertain']);
                throw ValidationException::withMessages(['integration' => 'Cadastro sem token na resposta. Confira no provedor e vincule a chave existente.']);
            }
            $issuer->update(['credentials' => [...(array) $issuer->credentials, 'x_api_key' => $response['token']], 'status' => 'registered', 'registered_at' => now()]);
        });
    }

    public function update(IntegraBancosIssuer $issuer): void
    {
        $payload = $this->registration($issuer);
        unset($payload['cnpj'], $payload['cpf']);
        try {
            $this->client->request($issuer->integration, 'PUT', 'emitente', $payload, $issuer);
        } catch (ConnectionException|IntegraBancosUncertainOperationException) {
            throw ValidationException::withMessages(['integration' => 'Não foi possível confirmar a atualização do emitente. Confira os dados no provedor.']);
        }
    }

    public function registration(IntegraBancosIssuer $issuer): array
    {
        $data = (array) $issuer->registration;
        $rules = [];
        foreach (['nome', 'razao', 'rua', 'bairro', 'nome_municipio'] as $key) {
            $rules[$key] = ['required', 'string', 'min:2', 'max:60'];
        }
        $rules += [
            'numero' => ['required', 'string', 'max:60'], 'complemento' => ['nullable', 'string', 'min:2', 'max:60'],
            'telefone' => ['required', 'regex:/^[0-9]{6,14}$/'], 'email' => ['nullable', 'email', 'max:60'],
            'codigo_municipio' => ['required', 'regex:/^[0-9]{7}$/'], 'cep' => ['required', 'regex:/^[0-9]{8}$/'],
            'uf' => ['required', 'in:AC,AL,AM,AP,BA,CE,DF,ES,GO,MA,MG,MS,MT,PA,PB,PE,PI,PR,RJ,RN,RO,RR,RS,SC,SE,SP,TO'],
        ];
        $data = Validator::make($data, $rules)->validate();
        $document = preg_replace('/\D/', '', $issuer->company->document_number);
        if (! in_array(strlen($document), [11, 14], true)) {
            throw ValidationException::withMessages(['registration' => 'A empresa precisa ter CPF ou CNPJ válido para cadastrar o emitente.']);
        }
        $data[strlen($document) === 14 ? 'cnpj' : 'cpf'] = $document;

        return [...$data,
            'webhook_url' => route('webhook.integrabancos-issuer', $issuer),
            'webhook_metodo' => 'POST',
            'webhook_headers' => [['chave' => 'X-Webhook-Token', 'valor' => $issuer->credentials['webhook_token']]],
        ];
    }

    public function fields(BankAccountConnection $connection, string $modality): array
    {
        if (! in_array($modality, ['boleto', 'pix'], true)) {
            throw ValidationException::withMessages(['modality' => 'Modalidade inválida.']);
        }

        return array_keys(app(IntegraBancosAuthSchema::class)->fields($connection->bank, $modality));
    }

    public function submitCredentials(BankAccountConnection $connection, string $modality, array $data): void
    {
        Cache::lock('integrabancos-bank-credentials:'.$connection->id, 150)->block(10, function () use ($connection, $modality, $data): void {
            $this->sendCredentials($connection, $modality, $data);
        });
    }

    private function sendCredentials(BankAccountConnection $connection, string $modality, array $data): void
    {
        $connection->refresh();
        $definitions = app(IntegraBancosAuthSchema::class)->fields($connection->bank, $modality);
        $issuer = $connection->issuer;
        if (! $issuer || (int) $issuer->company_id !== (int) $connection->company_id || $issuer->integration->environment !== $connection->environment) {
            throw ValidationException::withMessages(['integration' => 'Vincule um emitente da mesma empresa e ambiente no Management.']);
        }
        $auth = [];
        foreach ($definitions as $field => $definition) {
            $value = $data[$field] ?? null;
            if ($definition['file'] && $value instanceof UploadedFile) {
                if ($value->getSize() > 5 * 1024 * 1024) {
                    throw ValidationException::withMessages([$field => 'Arquivo maior que 5 MB.']);
                }
                $value = base64_encode($value->get());
            }
            if ($value !== null && $value !== '') {
                $auth[$field] = $value;
            }
        }
        $rules = array_map(fn ($definition) => $definition['rules'], $definitions);
        Validator::make($auth, $rules)->validate();
        foreach ($auth as $field => $value) {
            if ($definitions[$field]['file']) {
                if (base64_decode($auth[$field], true) === false) {
                    throw ValidationException::withMessages([$field => 'Informe o arquivo de certificado/chave em Base64.']);
                }
            }
            $auth[$field] = match ($definitions[$field]['type']) {
                'boolean' => (bool) $value, 'integer' => (int) $value, 'number' => (float) $value, default => $value,
            };
        }
        $key = $issuer->integration->credentials['secret_key'] ?? '';
        if (strlen($key) !== 32) {
            throw ValidationException::withMessages(['integration' => 'Configure a chave de criptografia de 32 bytes da softhouse no Management.']);
        }
        $payload = Crypto::encrypt(json_encode(['codigo_banco' => $connection->bank->code, 'autenticacao' => $auth], JSON_THROW_ON_ERROR), $key);
        $this->credentialStatus($connection, $modality, 'sending');
        try {
            $this->client->request($issuer->integration, 'POST', ($modality === 'boleto' ? 'cobranca' : 'pix').'/credenciais', ['payload' => $payload], $issuer);
        } catch (ValidationException $exception) {
            $this->credentialStatus($connection, $modality, 'rejected');
            throw $exception;
        } catch (ConnectionException) {
            $this->credentialStatus($connection, $modality, 'uncertain');
            throw ValidationException::withMessages(['integration' => 'Não foi possível confirmar o envio das credenciais.']);
        } catch (\Throwable) {
            $this->credentialStatus($connection, $modality, 'uncertain');
            throw ValidationException::withMessages(['integration' => 'Não foi possível concluir a autenticação ou confirmar o envio das credenciais.']);
        }
        // Do not persist banking passwords, certificates or provider response bodies.
        $this->credentialStatus($connection, $modality, 'accepted');
    }

    private function credentialStatus(BankAccountConnection $connection, string $modality, string $status): void
    {
        $connection->refresh();
        $settings = (array) $connection->settings;
        $settings['banking_auth'][$modality] = ['status' => $status, 'submitted_at' => now()->toIso8601String()];
        $connection->update(['settings' => $settings]);
    }
}
