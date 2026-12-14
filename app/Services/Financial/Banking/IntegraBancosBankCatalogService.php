<?php

namespace App\Services\Financial\Banking;

use App\Models\Bank;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class IntegraBancosBankCatalogService
{
    public const DOCUMENTATION_URL = 'https://app.integrabancos.com.br/api/docs';

    public function synchronize(): array
    {
        return Cache::lock('integrabancos-bank-catalog', 90)->block(5, function (): array {
            try {
                $response = Http::acceptJson()->withUserAgent('Mozilla/5.0 Tornedon IntegraBancos Catalog')
                    ->connectTimeout(10)->timeout(30)->get(self::DOCUMENTATION_URL);
            } catch (ConnectionException) {
                throw ValidationException::withMessages(['catalog' => 'Não foi possível consultar a documentação. O catálogo local foi preservado.']);
            }
            $banks = $response->json('banks');
            if (! $response->successful() || ! is_array($banks) || $banks === []) {
                throw ValidationException::withMessages(['catalog' => 'Documentação indisponível ou inválida. O catálogo local foi preservado.']);
            }
            $contracts = [];
            foreach ($banks as $entry) {
                $id = data_get($entry, 'data.id');
                if (! is_numeric($id) || ! preg_match('/^[0-9]{1,3}$/', (string) $id)
                    || ! is_string(data_get($entry, 'data.name')) || ! is_array($entry['schemas'] ?? null)) {
                    throw ValidationException::withMessages(['catalog' => 'A documentação contém um banco inválido. Nenhuma alteração foi aplicada.']);
                }
                $code = (string) (int) $id;
                if (isset($contracts[$code])) {
                    throw ValidationException::withMessages(['catalog' => 'Código bancário repetido na documentação. Nenhuma alteração foi aplicada.']);
                }
                $auth = [];
                $capabilities = [];
                foreach (['boleto' => 'cobranca', 'pix' => 'pix'] as $modality => $group) {
                    $schemas = $entry['schemas'][$group] ?? [];
                    if (! is_array($schemas)) {
                        throw ValidationException::withMessages(['catalog' => 'Contrato bancário inválido. Nenhuma alteração foi aplicada.']);
                    }
                    $schema = $schemas['auth'] ?? [];
                    if (! is_array($schema)) {
                        throw ValidationException::withMessages(['catalog' => 'Schema de autenticação inválido. Nenhuma alteração foi aplicada.']);
                    }
                    $properties = data_get($schema, 'properties.autenticacao.properties', []);
                    if (! is_array($properties) || collect($properties)->contains(fn ($property, $name) => ! is_array($property) || ! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', (string) $name))) {
                        throw ValidationException::withMessages(['catalog' => 'Campos de autenticação inválidos. Nenhuma alteração foi aplicada.']);
                    }
                    if ($properties !== []) {
                        $auth[$modality] = $schema;
                    }
                    if ($schemas !== []) {
                        $capabilities[$modality] = array_keys($schemas);
                    }
                }
                $contracts[$code] = [
                    'name' => $entry['data']['name'], 'provider_code' => $code,
                    'available' => (int) ($entry['data']['status'] ?? 0) === 1,
                    'auth_schemas' => $auth, 'provider_capabilities' => $capabilities,
                ];
            }

            return DB::transaction(function () use ($contracts): array {
                $existing = Bank::query()->lockForUpdate()->get()->groupBy(fn (Bank $bank) => ctype_digit((string) $bank->code) ? (string) (int) $bank->code : 'local:'.$bank->id);
                $result = ['created' => 0, 'updated' => 0, 'changed' => [], 'availability_changed' => []];
                foreach ($contracts as $code => $contract) {
                    $matches = $existing->get((string) $code, collect());
                    if ($matches->count() > 1) {
                        throw ValidationException::withMessages(['catalog' => 'Há bancos locais com códigos equivalentes a '.$code.'. Revise os registros antes de sincronizar. Nenhuma alteração foi aplicada.']);
                    }
                    $bank = $matches->first() ?? new Bank(['code' => (string) $code, 'name' => $contract['name'], 'is_active' => true]);
                    $old = data_get($bank->metadata, 'integrabancos', []);
                    if (array_key_exists('available', $old) && $old['available'] !== $contract['available']) {
                        $result['availability_changed'][] = (string) $code;
                    }
                    $changes = [];
                    $before = Arr::dot($old['auth_schemas'] ?? []);
                    $after = Arr::dot($contract['auth_schemas']);
                    foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $path) {
                        if (($before[$path] ?? null) !== ($after[$path] ?? null)) {
                            $changes[] = $path;
                        }
                    }
                    if ($changes !== []) {
                        $result['changed'][] = (string) $code;
                    }
                    $metadata = (array) $bank->metadata;
                    $metadata['integrabancos'] = [
                        ...$old, ...Arr::except($contract, ['name']),
                        'enabled' => (bool) ($old['enabled'] ?? false),
                        'synced_at' => now()->toIso8601String(), 'source' => self::DOCUMENTATION_URL,
                        'changed_fields' => $changes,
                    ];
                    $result[$bank->exists ? 'updated' : 'created']++;
                    $bank->fill(['metadata' => $metadata])->save();
                }

                return $result;
            });
        });
    }
}
