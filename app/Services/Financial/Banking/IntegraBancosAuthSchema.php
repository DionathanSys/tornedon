<?php

namespace App\Services\Financial\Banking;

use App\Models\Bank;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IntegraBancosAuthSchema
{
    public function fields(Bank $bank, string $modality): array
    {
        if (! in_array($modality, ['boleto', 'pix'], true) || ! $bank->supportsIntegraBancosCredentials($modality)) {
            throw ValidationException::withMessages(['bank_id' => 'Habilite o banco e sincronize seu contrato de autenticação no Management.']);
        }
        $schema = $bank->integraBancosAuthSchema($modality)['properties']['autenticacao'];
        $fields = [];
        foreach ($schema['properties'] as $name => $property) {
            if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) || ! is_array($property)) {
                throw ValidationException::withMessages(['bank_id' => 'O contrato contém um campo de autenticação inválido. Sincronize novamente o banco.']);
            }
            $types = (array) ($property['type'] ?? 'string');
            $type = collect($types)->first(fn ($type) => $type !== 'null');
            if (! in_array($type, ['string', 'boolean', 'integer', 'number'], true)) {
                throw ValidationException::withMessages(['bank_id' => 'O campo '.$name.' possui um tipo complexo ainda não suportado pelo formulário de autenticação.']);
            }
            $text = Str::lower(implode(' ', array_filter([$name, $property['description'] ?? '', ...($property['rules'] ?? [])])));
            $file = $type === 'string' && ($property['x-file'] ?? (str_contains($text, 'base64') || in_array($property['format'] ?? '', ['binary', 'byte'], true)));
            $required = ($property['required'] ?? false) === true || in_array($name, (array) ($schema['required'] ?? []), true);
            $rules = [$required ? 'required' : 'nullable', match ($type) {
                'boolean' => 'boolean', 'integer' => 'integer', 'number' => 'numeric', default => 'string',
            }];
            if (isset($property['maxLength']) && ! $file) {
                $rules[] = 'max:'.(int) $property['maxLength'];
            }
            if (isset($property['minLength']) && ! $file) {
                $rules[] = 'min:'.(int) $property['minLength'];
            }
            if (isset($property['pattern']) && $type === 'string') {
                $rules[] = 'regex:~'.str_replace('~', '\\~', $property['pattern']).'~u';
            }
            if (isset($property['enum'])) {
                $rules[] = Rule::in($property['enum']);
            }
            $fields[$name] = [
                'label' => $property['title'] ?? Str::headline($name),
                'description' => implode(' ', array_filter([$property['description'] ?? '', ...($property['rules'] ?? [])])),
                'type' => $type, 'file' => $file, 'required' => $required, 'rules' => $rules,
                'enum' => $property['enum'] ?? null,
            ];
        }

        return $fields;
    }

    public function editorFields(array $schema): array
    {
        $auth = $schema['properties']['autenticacao'] ?? [];
        $fields = [];
        foreach ($auth['properties'] ?? [] as $name => $property) {
            $description = implode(' ', array_filter([$property['description'] ?? '', ...($property['rules'] ?? [])]));
            $fields[] = [
                'name' => $name, 'label' => $property['title'] ?? Str::headline($name), 'description' => $description,
                'type' => collect((array) ($property['type'] ?? 'string'))->first(fn ($type) => $type !== 'null'),
                'required' => ($property['required'] ?? false) === true || in_array($name, (array) ($auth['required'] ?? []), true),
                'file' => $property['x-file'] ?? (str_contains(Str::lower($description), 'base64') || in_array($property['format'] ?? '', ['byte', 'binary'], true)),
                'max_length' => $property['maxLength'] ?? null, 'pattern' => $property['pattern'] ?? null,
                'min_length' => $property['minLength'] ?? null,
                'options' => isset($property['enum']) ? json_encode($property['enum'], JSON_UNESCAPED_UNICODE) : null,
            ];
        }

        return $fields;
    }

    public function fromEditor(array $fields): array
    {
        Validator::make(['fields' => array_values($fields)], [
            'fields.*.name' => ['required', 'string', 'regex:/^[a-zA-Z_][a-zA-Z0-9_]*$/', 'distinct'],
            'fields.*.label' => ['required', 'string', 'max:255'], 'fields.*.description' => ['nullable', 'string', 'max:4000'],
            'fields.*.type' => ['required', 'in:string,boolean,integer,number'],
            'fields.*.required' => ['required', 'boolean'], 'fields.*.file' => ['required', 'boolean'],
            'fields.*.max_length' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'fields.*.min_length' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'fields.*.pattern' => ['nullable', 'string'], 'fields.*.options' => ['nullable', 'json'],
        ])->validate();
        $properties = [];
        foreach ($fields as $field) {
            $property = ['type' => $field['type'], 'required' => (bool) $field['required'], 'title' => $field['label'], 'description' => $field['description'] ?? '', 'x-file' => (bool) $field['file']];
            if ($field['file']) {
                if ($field['type'] !== 'string') {
                    throw ValidationException::withMessages(['fields' => 'Arquivos devem utilizar o tipo texto.']);
                }
                $property['format'] = 'byte';
            }
            if (filled($field['max_length'] ?? null)) {
                $property['maxLength'] = (int) $field['max_length'];
            }
            if (filled($field['min_length'] ?? null)) {
                $property['minLength'] = (int) $field['min_length'];
            }
            if (filled($field['pattern'] ?? null)) {
                if (@preg_match('~'.str_replace('~', '\\~', $field['pattern']).'~u', '') === false) {
                    throw ValidationException::withMessages(['fields' => 'Expressão regular inválida no campo '.$field['name'].'.']);
                }
                $property['pattern'] = $field['pattern'];
            }
            if (filled($field['options'] ?? null)) {
                $options = json_decode($field['options'], true);
                if (! is_array($options) || ! array_is_list($options) || array_filter($options, fn ($option) => ! is_scalar($option))) {
                    throw ValidationException::withMessages(['fields' => 'As opções devem ser uma lista JSON de valores simples.']);
                }
                $property['enum'] = $options;
            }
            $properties[$field['name']] = $property;
        }

        return ['type' => 'object', 'properties' => ['autenticacao' => ['type' => 'object', 'properties' => $properties]]];
    }
}
